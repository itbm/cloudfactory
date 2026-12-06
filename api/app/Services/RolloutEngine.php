<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\RolloutState;
use App\Enums\WebsiteStatus;
use App\Exceptions\StateChangeNotAllowed;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\Release;
use App\Models\Rollout;
use App\Models\Website;
use App\Services\Deploys\ImageBuilds;
use Illuminate\Support\Facades\DB;

/**
 * FR-1103 to FR-1107: update an image in stages (canary, 10%, 50%, then all websites).
 * A website that fails its health check goes back to the previous image. A stage starts
 * only when all websites of the previous stage are complete.
 */
class RolloutEngine
{
    public function __construct(private JobDispatcher $dispatcher) {}

    public function start(Image $image): Rollout
    {
        // Batch 1, finding 5: a stopped website gets the new image too. The agent writes its unit
        // and does not start it. A website that the panel could not make has no container to
        // update: it gets the new tag when the panel makes it again.
        // A website that runs an image that a deploy built from a Dockerfile does not run this
        // image. It gets the new tag when it runs its own image again (ImageBuilds).
        $ids = Website::where('image_id', $image->id)
            ->where('status', '!=', WebsiteStatus::Failed->value)
            ->whereNull('built_image')
            ->orderBy('created_at')
            ->pluck('id')
            ->all();

        $rollout = Rollout::create([
            'image_id' => $image->id,
            'from_tag' => $image->tag,
            'to_tag' => $image->available_tag,
            'state' => RolloutState::Running,
            'stage' => 0,
            'website_ids' => $ids,
            'updated_ids' => [],
            'rolled_back' => [],
        ]);
        $this->startStage($rollout);

        return $rollout;
    }

    /**
     * Audit finding F06: each action of an administrator reads the rollout with a row lock and
     * checks its state (App\Enums\RolloutState). Thus a second click, a second try of the CLI or
     * a second administrator cannot do an action two times, and an action cannot run between
     * the steps of a job result (jobFinished).
     *
     * @param  callable(Rollout): void  $change
     *
     * @throws StateChangeNotAllowed
     */
    private function locked(Rollout $rollout, callable $change): void
    {
        DB::transaction(fn () => $change(Rollout::lockForUpdate()->findOrFail($rollout->id)));
        $rollout->refresh();
    }

    /** @throws StateChangeNotAllowed when the rollout does not run */
    public function pause(Rollout $rollout): void
    {
        $this->locked($rollout, fn (Rollout $locked) => $locked->changeTo(RolloutState::Paused));
    }

    /** @throws StateChangeNotAllowed when the rollout is not paused */
    public function resume(Rollout $rollout): void
    {
        $this->locked($rollout, function (Rollout $locked) {
            $locked->changeTo(RolloutState::Running);
            if (! $this->stageBusy($locked)) {
                $this->advance($locked);
            }
        });
    }

    /**
     * FR-1107: put all updated websites back on the previous image.
     *
     * @throws StateChangeNotAllowed when the rollout is complete or rolled back
     */
    public function rollBack(Rollout $rollout): void
    {
        $this->locked($rollout, function (Rollout $locked) {
            $locked->changeTo(RolloutState::RolledBack);

            // Jobs that the agent has not started do not run. The website stays on the previous
            // tag. A job that ended at this moment keeps its result: jobFinished then puts its
            // website back.
            $stopped = AgentJob::where('rollout_id', $locked->id)->where('state', JobState::Queued->value)->get()
                ->filter(fn (AgentJob $job) => $job->moveTo(JobState::Failed, ['error' => 'Stopped by the roll back.', 'finished_at' => now()]));
            Website::whereIn('id', $stopped->pluck('website_id'))->update(['image_tag' => $locked->from_tag]);

            foreach (Website::whereIn('id', $locked->updated_ids)->get() as $website) {
                $this->revertWebsite($locked, $website);
            }
        });
    }

    private function revertWebsite(Rollout $rollout, Website $website): void
    {
        $title = "Roll back {$rollout->image->name} to {$rollout->from_tag}";
        // The job would wait behind the deploy or the go back of the website, with the image of
        // before that job. The panel sends it when that job is complete (ImageBuilds).
        if (ImageBuilds::busy($website) && ImageBuilds::sendAfterJob($website, $title, $rollout->from_tag)) {
            $website->update(['image_tag' => $rollout->from_tag]);

            return;
        }
        // That job can be complete now.
        $website->refresh();
        $website->update(['image_tag' => $rollout->from_tag]);
        // A website that runs a built image gets the old tag when it runs its own image again.
        if ($website->built_image !== null) {
            return;
        }
        $this->dispatcher->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website), $title, $website, $rollout->from_tag);
    }

    /**
     * Audit finding R2: two jobs of one stage can end at the same time. Each result reads the
     * rollout with a lock, so that no result is lost and the next stage starts one time only.
     */
    public function jobFinished(Rollout $rollout, AgentJob $job): void
    {
        DB::transaction(function () use ($rollout, $job) {
            $locked = Rollout::lockForUpdate()->find($rollout->id);
            if ($locked) {
                $this->recordResult($locked, $job);
            }
        });
    }

    private function recordResult(Rollout $rollout, AgentJob $job): void
    {
        // A job that was running during a roll back can still succeed. Put that website back too.
        if ($rollout->state === RolloutState::RolledBack) {
            if ($job->state === JobState::Succeeded && ($website = Website::find($job->website_id))) {
                $this->revertWebsite($rollout, $website);
            }

            return;
        }
        if ($job->state === JobState::Succeeded) {
            $rollout->updated_ids = array_values(array_unique([...$rollout->updated_ids, $job->website_id]));
        } else {
            $rollout->rolled_back = [...$rollout->rolled_back, ['websiteId' => $job->website_id, 'reason' => $job->error ?? 'The health check failed.']];
        }
        $rollout->save();

        if ($rollout->state === RolloutState::Running && ! $this->stageBusy($rollout)) {
            $this->advance($rollout);
        }
    }

    private function stageBusy(Rollout $rollout): bool
    {
        return AgentJob::where('rollout_id', $rollout->id)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])
            ->exists();
    }

    private function advance(Rollout $rollout): void
    {
        // A canary that fails stops the rollout. An administrator then decides.
        if ($rollout->stage === 0 && count($rollout->rolled_back) > 0) {
            $rollout->update(['state' => RolloutState::Paused]);

            return;
        }
        if ($rollout->stage >= count(Rollout::STAGES) - 1) {
            $rollout->update(['state' => RolloutState::Done]);
            $before = ContainerImages::version($rollout->image);
            $rollout->image->update([
                'tag' => $rollout->to_tag,
                // A new tag with no known digest does not keep the digest of the old tag.
                'digest' => $rollout->image->available_digest ?? ($rollout->to_tag === $rollout->image->tag ? $rollout->image->digest : null),
                'available_tag' => null,
                'available_digest' => null,
            ]);
            Website::whereIn('id', $rollout->updated_ids)->update(['image_tag' => null, 'image_pin' => null]);
            // A website that the rollout did not update keeps the old tag and the old digest
            // (image_pin), so that the panel shows what its container runs, and its next job
            // does not run the new version with no health check. A website that the panel could
            // not make has no container, so it follows the image. A website that runs a built
            // image follows the image too, unless a deploy or a go back that is in progress runs
            // the old version.
            $old = Website::where('image_id', $rollout->image_id)->whereNull('image_tag')->whereNotIn('id', $rollout->updated_ids)
                ->where('status', '!=', WebsiteStatus::Failed->value)
                ->get()
                ->filter(fn (Website $w) => $w->built_image === null || ImageBuilds::busy($w));
            Website::whereIn('id', $old->modelKeys())->update(['image_tag' => $rollout->from_tag]);
            $old->whereNull('image_pin')->each(fn (Website $w) => $w->update(['image_pin' => $before]));

            return;
        }
        $rollout->update(['stage' => $rollout->stage + 1]);
        $this->startStage($rollout);
    }

    private function startStage(Rollout $rollout): void
    {
        // Batch 1, finding 5: websites made during the rollout are part of the later stages.
        $new = Website::where('image_id', $rollout->image_id)->whereNotIn('id', $rollout->website_ids)
            ->where('status', '!=', WebsiteStatus::Failed->value)->whereNull('built_image')
            ->where(fn ($q) => $q->whereNull('image_tag')->orWhere('image_tag', $rollout->from_tag))
            ->orderBy('created_at')->pluck('id')->all();
        if ($new) {
            $rollout->update(['website_ids' => [...$rollout->website_ids, ...$new]]);
        }
        $done = count($rollout->updated_ids) + count($rollout->rolled_back);
        $target = $rollout->stageTarget($rollout->stage);
        $handled = [...$rollout->updated_ids, ...array_column($rollout->rolled_back, 'websiteId')];
        // A website that moves to a different server gets the new image in a later stage. At
        // the end of the rollout, a website that still moves keeps the old tag. A website that
        // runs a built image, or whose deploy or go back runs one now, is the same: the job of
        // the update would put back the image of before that job (ImageBuilds).
        $waiting = Website::whereIn('id', $rollout->website_ids)
            ->where(fn ($q) => $q->where('status', WebsiteStatus::Moving->value)->orWhereNotNull('built_image')
                ->orWhereHas('releases', fn ($r) => $r->where('state', Release::BUILDING))
                ->orWhereIn('id', AgentJob::select('website_id')->where('action', AgentAction::ActivateRelease->value)->whereNull('finished_at')))
            ->get()
            ->filter(fn (Website $w) => $w->status === WebsiteStatus::Moving || ImageBuilds::busy($w) || $w->built_image !== null)
            ->modelKeys();
        $next = array_slice(array_values(array_diff($rollout->website_ids, $handled, $waiting)), 0, max(0, $target - $done));

        if ($next === []) {
            $this->advance($rollout);

            return;
        }

        $image = $rollout->image;
        foreach (Website::whereIn('id', $next)->get() as $website) {
            $payload = JobDispatcher::websitePayload($website);
            $payload['website']['image'] = $image->reference.':'.$rollout->to_tag;
            $payload['website']['imageDigest'] = $image->available_digest;
            $payload['previousImageId'] = $image->id;
            $payload['previousTag'] = $website->currentTag();
            $payload['healthCheck'] = JobDispatcher::HEALTH_CHECK;
            $website->update(['image_tag' => $rollout->to_tag]);
            $this->dispatcher->dispatch($website->server, AgentAction::SetRuntime, $payload, "Update {$image->name} to {$rollout->to_tag}", $website, $rollout->to_tag, $rollout->id);
        }
    }
}

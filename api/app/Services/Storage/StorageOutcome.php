<?php

namespace App\Services\Storage;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\StorageBucket;
use App\Models\StorageInstance;

/**
 * The result of a storage job for the records of the panel (JobOutcome). The caller holds the
 * transaction of the job.
 */
class StorageOutcome
{
    /** The prefix of the reference of the jobs of a storage instance. */
    public const REF = 'storage-instance:';

    public static function jobFinished(AgentJob $job, bool $succeeded): void
    {
        $p = $job->payload ?? [];
        match ($job->action) {
            AgentAction::DeleteStorageBucket => self::bucketRemoved($job, $succeeded, $p),
            AgentAction::DeleteStorageInstance => self::instanceRemoved($job, $succeeded, $p),
            AgentAction::SetStorageBucket => self::bucketSet($job, $succeeded, $p),
            AgentAction::SetStorageInstance => self::instanceSet($job, $succeeded, $p),
            AgentAction::SetStorageKeys => self::keysSet($job, $succeeded, $p),
            AgentAction::SetStorageServer => self::serverFinished($job, $succeeded),
            default => null,
        };
    }

    /**
     * Storage operates with the host name of the job. A job that fails keeps the name with the
     * status "failed", and the administrator saves a name again. The panel does not go back to
     * the old name: only a server with no storage instances gets a new name, and while the job
     * runs, a different server can get the old name.
     */
    private static function serverFinished(AgentJob $job, bool $succeeded): void
    {
        $job->server->update(['storage_status' => $succeeded ? 'running' : 'failed']);
    }

    /** @param  array<string, mixed>  $p */
    private static function instanceSet(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        if (! $instance || $instance->status === StorageInstance::REMOVING) {
            return;
        }
        if ($succeeded) {
            $instance->update(['status' => StorageInstance::RUNNING]);

            return;
        }
        // A new storage instance is possibly not on the server. A change of the limits that
        // failed keeps the old limits: for example, the agent does not make a disk smaller
        // than the data on it.
        if ($p['create'] ?? false) {
            $instance->update(['status' => StorageInstance::FAILED]);
        } elseif (is_array($p['previous']['limits'] ?? null)) {
            $instance->update(['limits' => $p['previous']['limits']]);
        }
    }

    /** @param  array<string, mixed>  $p */
    private static function instanceRemoved(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        if (! $instance || $instance->status !== StorageInstance::REMOVING) {
            return;
        }
        $succeeded
            ? $instance->delete()
            : $instance->update(['status' => is_string($p['previousStatus'] ?? null) ? $p['previousStatus'] : StorageInstance::FAILED]);
    }

    /** @param  array<string, mixed>  $p */
    private static function bucketSet(AgentJob $job, bool $succeeded, array $p): void
    {
        $bucket = self::bucketOf($job, $p);
        if (! $bucket || $bucket->status === StorageBucket::REMOVING) {
            return;
        }
        $bucket->update(['status' => $succeeded ? StorageBucket::READY : StorageBucket::FAILED]);
    }

    /**
     * A bucket that the agent removed: the panel removes the record and the grants of the keys
     * for it. The job also wrote the keys with no grants for the bucket.
     *
     * A removal that fails gives the bucket its status again. The job possibly wrote the keys
     * with no grants for the bucket, so the panel writes the keys again with a new version.
     *
     * @param  array<string, mixed>  $p
     */
    private static function bucketRemoved(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        $bucket = self::bucketOf($job, $p);
        if ($succeeded && is_int($p['keysVersion'] ?? null) && $instance) {
            StorageKeys::written($instance, $p['keysVersion'], true);
        }
        if (! $bucket || $bucket->status !== StorageBucket::REMOVING) {
            return;
        }
        if ($succeeded) {
            $bucket->delete();

            return;
        }
        $bucket->update(['status' => is_string($p['previousStatus'] ?? null) ? $p['previousStatus'] : StorageBucket::FAILED]);
        if ($instance->status !== StorageInstance::REMOVING) {
            StorageKeys::writeAgain($instance, "Give the keys the grants of bucket {$bucket->name} again");
        }
    }

    /** @param  array<string, mixed>  $p */
    private static function keysSet(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        if ($instance && is_int($p['keysVersion'] ?? null)) {
            StorageKeys::written($instance, $p['keysVersion'], $succeeded);
        }
    }

    /** @param  array<string, mixed>  $p */
    private static function bucketOf(AgentJob $job, array $p): ?StorageBucket
    {
        $instance = self::instanceOf($job);

        return $instance && is_string($p['storageBucket'] ?? null) ? $instance->buckets()->find($p['storageBucket']) : null;
    }

    private static function instanceOf(AgentJob $job): ?StorageInstance
    {
        $id = str_starts_with((string) $job->ref, self::REF) ? substr((string) $job->ref, strlen(self::REF)) : '';

        return $id === '' ? null : StorageInstance::where('server_id', $job->server_id)->find($id);
    }
}

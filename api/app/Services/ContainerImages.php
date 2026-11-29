<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Image;
use App\Models\User;
use App\Models\Website;
use App\Plans\PlanFeatures;
use Illuminate\Validation\ValidationException;

/**
 * The container images of the customers (docs/container-images.md).
 *
 * A customer adds an image from a registry. The panel asks the registry for the digest of the
 * tag (Registry\ContainerRegistry), and the agent pulls that digest only, as the Unix user of
 * the website. Only the websites of that customer can use the image. The plan switch
 * "container_images" (Plans\Features\ContainerImages) permits it.
 *
 * The image is an image of the family "custom", so the website runs it as each custom image:
 * in the gVisor sandbox, with the port and the start command of the image.
 */
final class ContainerImages
{
    /** The plan switch that permits the images of the customers. */
    public const FEATURE = 'container_images';

    /** The largest number of images of one customer. */
    public const MAX_PER_CUSTOMER = 50;

    /**
     * Refuses an image of a customer for a website of a different customer. A user who is not
     * an administrator can use the image only when the plan of the customer permits it.
     */
    public static function refuseUse(Image $image, Customer $customer, User $user, string $field): void
    {
        if (! $image->ofCustomer()) {
            return;
        }
        if ($image->customer_id !== $customer->id) {
            throw ValidationException::withMessages([$field => 'Select an image of the customer of the website.']);
        }
        if (! $user->isAdministrator()) {
            PlanFeatures::require($customer->plan, self::FEATURE, 'The plan of the customer does not include own container images.');
        }
    }

    /**
     * The website part of a job for an image of a customer: the agent pulls the image as the
     * website user, with the signature policy of the images of the customers.
     *
     * @return array<string, mixed>
     */
    public static function forJob(Website $website): array
    {
        return $website->image->ofCustomer() ? ['containerImage' => (object) []] : [];
    }

    /**
     * Adds the sign-in to the registry when the panel sends the job. The sign-in is not in the
     * job, and the agent does not keep it.
     *
     * @param  array<string, mixed>  $site  the website part of the job
     * @return array<string, mixed>
     */
    public static function withLogin(?Website $website, array $site): array
    {
        if (! array_key_exists('containerImage', $site)) {
            return $site;
        }
        $image = $website?->image;
        // An empty object: the JSON of the job has an empty array in its place.
        $site['containerImage'] = (object) ($image?->ofCustomer() && $image->registry_username !== null
            ? ['username' => $image->registry_username, 'password' => (string) $image->registry_password]
            : []);

        return $site;
    }

    /**
     * Sends the new version of an image to each website that uses it. A website that the panel
     * could not make gets the new version when the panel makes it again. A website that moves
     * to a different server keeps the old digest: it gets the new digest with the next update.
     *
     * When the job of a website fails, the website keeps its old digest.
     *
     * @return list<AgentJob>
     */
    public static function roll(Image $image, ?string $oldDigest, JobDispatcher $jobs): array
    {
        $out = [];
        foreach ($image->websites()->with(['server', 'domains'])->get() as $website) {
            $current = $website->image_digest ?? $oldDigest;
            if ($website->status === WebsiteStatus::Failed) {
                $website->update(['image_digest' => null]);

                continue;
            }
            if ($website->status === WebsiteStatus::Moving) {
                $website->update(['image_digest' => $current]);

                continue;
            }
            $website->update(['image_digest' => $image->digest]);
            $website->setRelation('image', $image);
            $payload = JobDispatcher::websitePayload($website) + ['revert' => ['image_digest' => $current]];
            $out[] = $jobs->dispatch($website->server, AgentAction::SetRuntime, $payload, "Update {$image->name}", $website);
        }

        return $out;
    }
}

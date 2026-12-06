<?php

namespace App\Services\Deploys;

use App\Models\GitSource;
use App\Models\Release;
use App\Models\Website;
use App\Plans\PlanFeatures;
use Illuminate\Validation\ValidationException;

/**
 * The builds of an image from a Dockerfile in the Git repository of a website
 * (docs/container-images.md#builds-from-a-dockerfile).
 *
 * A deploy builds the image of its release on the server of the website, in the gVisor sandbox
 * of the website. The agent keeps the image in the storage of the website user with the name
 * "localhost/cf-build:<release ID>", and the website runs it. The image of a release stays
 * while the release stays, so a website can go back to a release with its image.
 *
 * The website keeps its own image (image_id) for its runtime. It runs that image again after a
 * deploy with build commands, or after a change of its image. Only a website that runs a
 * container image (the runtime "custom") can build its image, and the plan must include own
 * container images.
 */
final class ImageBuilds
{
    /** The name of the images that the agent builds. */
    public const REPOSITORY = 'localhost/cf-build';

    /** The HTTP port of a built image when the settings have none. */
    public const DEFAULT_PORT = 8080;

    /** The name of the image that a deploy builds for a release. */
    public static function reference(string $releaseId): string
    {
        return self::REPOSITORY.':'.$releaseId;
    }

    /** True when the website runs a container image, so that it can build its image. */
    public static function canBuild(Website $website): bool
    {
        return $website->image->family === 'custom';
    }

    /** True when the website can build its image, and its plan includes own container images. */
    public static function allowed(Website $website): bool
    {
        return self::canBuild($website) && PlanFeatures::allows($website, 'container_images');
    }

    /**
     * True when a deploy or a go back of the website is in progress, and the website builds its
     * image or runs a built image. A different job of the website then waits behind that job in
     * the queue, and it has the image of before that job. Thus the panel does not change the
     * runtime of the website until the job is complete.
     */
    public static function busy(Website $website): bool
    {
        return ($website->built_image !== null || ($website->gitSource?->buildsImage() ?? false)) && Deploys::busy($website);
    }

    /** Refuses a build for a website that cannot build its image, or whose plan does not include it. */
    public static function refuse(Website $website): void
    {
        if (! self::canBuild($website)) {
            throw ValidationException::withMessages(['buildMode' => 'Only a website that runs a container image can build its image from a Dockerfile. Select a container image for the website first.']);
        }
        PlanFeatures::requireFor($website, 'container_images');
    }

    /**
     * The website part of a job, with the built image of a release: no digest, no registry, and
     * the HTTP port of the build. The image has its own start command. A worker keeps its
     * command.
     *
     * @param  array<string, mixed>  $site
     * @return array<string, mixed>
     */
    public static function apply(Website $website, array $site, string $releaseId, int $containerPort): array
    {
        unset($site['containerImage']);

        return array_merge($site, [
            'image' => self::reference($releaseId),
            'imageDigest' => '',
            'runtime' => 'custom',
            'containerPort' => $containerPort,
            'command' => $website->hasStartCommand() && $website->command !== null ? $site['command'] : [],
        ]);
    }

    /**
     * The website part of a job, with the image that the website runs now: its built image, or
     * its own image.
     *
     * @param  array<string, mixed>  $site
     * @return array<string, mixed>
     */
    public static function current(Website $website, array $site): array
    {
        $built = $website->built_image;
        if (! is_array($built) || ! is_string($built['release'] ?? null)) {
            return $site;
        }

        return self::apply($website, $site, $built['release'], (int) ($built['containerPort'] ?? self::DEFAULT_PORT));
    }

    /**
     * The built image that a website runs with a release, as the value of "built_image" of the
     * website, or null for a release with no built image.
     *
     * @return array{release: string, containerPort: int}|null
     */
    public static function ofRelease(Release $release): ?array
    {
        $image = $release->built_image;

        return is_array($image) && is_string($image['id'] ?? null)
            ? ['release' => $release->id, 'containerPort' => (int) ($image['containerPort'] ?? self::DEFAULT_PORT)]
            : null;
    }

    /**
     * The image build of a deploy: the Dockerfile and the build directory in the release.
     *
     * @return array{dockerfile: string, context: string}
     */
    public static function forDeploy(GitSource $source): array
    {
        return ['dockerfile' => $source->dockerfile, 'context' => $source->build_context];
    }
}

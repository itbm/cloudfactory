<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Image;
use App\Models\Server;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\ImageUpdateChecker;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\Plugins\Outbound;
use App\Services\Registry\CosignVerifier;
use App\Services\Registry\RegistryClient;
use App\Services\RolloutEngine;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The container images of the customers (docs/container-images.md). */
class ContainerImageTest extends TestCase
{
    private const DIGEST_1 = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private const DIGEST_2 = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';

    /** The digest of the tag in the fake registry. */
    private string $digest = self::DIGEST_1;

    /** The addresses of the hosts in the fake DNS. */
    private array $addresses = ['ghcr.io' => ['140.82.112.33']];

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $addresses = &$this->addresses;
        $this->app->instance(Outbound::class, new class($addresses) extends Outbound
        {
            public function __construct(private array &$addresses) {}

            public function addresses(string $host): array
            {
                return $this->addresses[$host] ?? [];
            }
        });
        // A private registry: the token needs the sign-in of octocat.
        Http::fake(function (Request $request) {
            $this->sent[] = $request;
            $url = $request->url();
            if (str_starts_with($url, 'https://ghcr.io/token')) {
                return $request->hasHeader('Authorization', 'Basic '.base64_encode('octocat:ghp_secret-token'))
                    ? Http::response(['token' => 'pull-token'])
                    : Http::response(['errors' => [['code' => 'UNAUTHORIZED']]], 401);
            }
            if (str_starts_with($url, 'https://ghcr.io/v2/')) {
                return $request->hasHeader('Authorization', 'Bearer pull-token')
                    ? Http::response('', 200, ['Docker-Content-Digest' => $this->digest])
                    : Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="https://ghcr.io/token",service="ghcr.io"']);
            }

            return Http::response(['jobId' => 'x']);
        });
    }

    private function customerWithImages(bool $allowed = true): Customer
    {
        return $this->customer($this->plan(['features' => ['container_images' => $allowed]]));
    }

    private function webServer(): Server
    {
        return $this->server(['certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('a', 64)]);
    }

    private function addImage(array $fields = []): TestResponse
    {
        return $this->postJson('/api/v1/container-images', $fields + [
            'name' => 'Shop', 'reference' => 'ghcr.io/acme/shop', 'tag' => '1.4', 'containerPort' => 3000,
            'registryUsername' => 'octocat', 'registryPassword' => 'ghp_secret-token',
        ]);
    }

    public function test_a_customer_runs_a_website_from_an_image_of_its_own(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));

        $image = $this->addImage()->assertCreated()
            ->assertJsonPath('digest', self::DIGEST_1)->assertJsonPath('registryUsername', 'octocat')
            ->assertJsonPath('containerPort', 3000)->assertJsonPath('customerId', $customer->id)
            ->assertJsonMissingPath('registryPassword')->json();
        // The panel keeps the password encrypted.
        $raw = DB::table('images')->where('id', $image['id'])->value('registry_password');
        $this->assertStringNotContainsString('ghp_secret-token', $raw);
        $this->assertSame('ghp_secret-token', Image::find($image['id'])->registry_password);
        $this->assertStringNotContainsString('ghp_secret-token', $this->getJson('/api/v1/container-images')->assertOk()->assertJsonPath('canAdd', true)->getContent());

        $id = $this->postJson('/api/v1/websites', ['name' => 'shop.acme.example', 'imageId' => $image['id']])->assertAccepted()
            ->assertJsonPath('website.runtime.family', 'custom')->assertJsonPath('website.runtime.ownImage', true)
            ->assertJsonPath('website.runtime.digest', self::DIGEST_1)->json('job.id');
        $job = AgentJob::with('server')->findOrFail($id);
        $site = $job->payload['website'];
        $this->assertSame(['ghcr.io/acme/shop:1.4', self::DIGEST_1, 'custom', 3000], [$site['image'], $site['imageDigest'], $site['runtime'], $site['containerPort']]);
        $this->assertArrayHasKey('containerImage', $site);
        // The sign-in is not in the job. The panel adds it when it sends the job.
        $this->assertStringNotContainsString('ghp_secret-token', json_encode($job->payload));
        $this->assertSame($server->id, $job->server_id);
        app(AgentClient::class)->send($job);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/CreateWebsite')
            && $r->data()['website']['containerImage']->username === 'octocat'
            && $r->data()['website']['containerImage']->password === 'ghp_secret-token');
    }

    public function test_a_public_image_has_an_empty_object_for_the_agent(): void
    {
        $customer = $this->customerWithImages();
        $this->webServer();
        $this->actingWith($this->user());
        // A public image: the registry gives an anonymous token.
        $image = $this->addImage(['customerId' => $customer->id])->assertCreated()->json();
        Image::whereKey($image['id'])->update(['registry_username' => null, 'registry_password' => null]);

        $id = $this->postJson('/api/v1/websites', ['name' => 'shop.acme.example', 'imageId' => $image['id'], 'customerId' => $customer->id])->assertAccepted()->json('job.id');
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($id));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/CreateWebsite')
            && str_contains($r->body(), '"containerImage":{}'));
    }

    public function test_the_plan_permits_the_images_of_the_customers(): void
    {
        $customer = $this->customerWithImages(false);
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->getJson('/api/v1/container-images')->assertOk()->assertJsonPath('canAdd', false);
        $this->addImage()->assertJsonValidationErrors(['plan' => 'The plan of the customer does not include own container images.']);
        $this->assertSame([], $this->sent);

        // An administrator can add an image for the customer, but the owner cannot use it.
        $this->webServer();
        $this->actingWith($this->user());
        $id = $this->addImage(['customerId' => $customer->id])->assertCreated()->json('id');
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->postJson('/api/v1/websites', ['name' => 'shop.acme.example', 'imageId' => $id])->assertJsonValidationErrors('plan');
    }

    public function test_only_the_websites_of_the_customer_use_its_image(): void
    {
        $acme = $this->customerWithImages();
        $other = $this->customerWithImages();
        $this->webServer();
        $this->actingWith($this->user(Role::Owner, $acme));
        $id = $this->addImage()->assertCreated()->json('id');

        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson('/api/v1/container-images')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/container-images/{$id}")->assertNotFound();
        $this->patchJson("/api/v1/container-images/{$id}", ['name' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/container-images/{$id}")->assertNotFound();
        $this->postJson('/api/v1/websites', ['name' => 'other.example', 'imageId' => $id])->assertJsonValidationErrors('imageId');
        $official = $this->image();
        $website = $this->website($other, Server::first(), $this->image(['name' => 'Mine', 'family' => 'custom', 'custom' => true, 'reference' => 'ghcr.io/other/app', 'tag' => '1']), 'b.example');
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $id])->assertJsonValidationErrors('imageId');

        // An administrator cannot use it for a different customer either.
        $this->actingWith($this->user());
        $this->postJson('/api/v1/websites', ['name' => 'other.example', 'imageId' => $id, 'customerId' => $other->id])
            ->assertJsonValidationErrors(['imageId' => 'Select an image of the customer of the website.']);
        // The image is not an image of the panel.
        $this->assertNotContains($id, array_column($this->getJson('/api/v1/images')->assertOk()->json('data'), 'id'));
        $this->assertNotContains($id, array_column($this->getJson('/api/v1/runtime-images')->assertOk()->json('data'), 'id'));
        $this->assertContains($official->id, array_column($this->getJson('/api/v1/runtime-images')->json('data'), 'id'));
    }

    public function test_the_panel_connects_only_to_a_public_address_of_the_registry(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));
        $this->addresses['registry.internal.example'] = ['10.0.0.5'];
        $this->addresses['mixed.example'] = ['140.82.112.33', '::1'];

        $this->addImage(['reference' => 'registry.internal.example/acme/shop'])
            ->assertJsonValidationErrors(['reference' => 'The registry registry.internal.example does not have a public address. Use a registry on the internet.']);
        $this->addImage(['reference' => 'mixed.example/acme/shop'])->assertJsonValidationErrors('reference');
        $this->addImage(['reference' => 'localhost/acme/shop'])->assertJsonValidationErrors('reference');
        $this->addImage(['reference' => 'unknown.example/acme/shop'])->assertJsonValidationErrors('reference');
        $this->assertSame([], $this->sent);
    }

    public function test_a_wrong_sign_in_is_an_error_on_the_password(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));

        $this->addImage(['registryPassword' => 'wrong'])
            ->assertJsonValidationErrors(['registryPassword' => 'The registry refused the sign-in. Check the user name and the password or the token.']);
        $this->addImage(['registryUsername' => null, 'registryPassword' => null])->assertJsonValidationErrors('registryPassword');
        $this->addImage(['registryUsername' => 'a:b'])->assertJsonValidationErrors('registryUsername');
        $this->addImage(['registryUsername' => 'octocat', 'registryPassword' => "a\nb"])->assertJsonValidationErrors('registryPassword');
    }

    public function test_a_new_digest_goes_to_each_website_and_a_failure_keeps_the_old_digest(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $id = $this->addImage()->json('id');
        $image = Image::findOrFail($id);
        $one = $this->website($customer, $server, $image, 'one.example');
        $two = $this->website($customer, $server, $image, 'two.example');
        $failed = $this->website($customer, $server, $image, 'failed.example', ['status' => 'failed']);

        // A new name only: no registry, no job.
        $this->sent = [];
        $this->patchJson("/api/v1/container-images/{$id}", ['name' => 'Shop app'])->assertOk()->assertJsonPath('jobs', []);
        $this->assertSame([], $this->sent);
        // The same tag with no new digest: no job.
        $this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertOk()->assertJsonPath('jobs', []);

        // The tag has a new digest. Each website that the panel made gets it.
        $this->digest = self::DIGEST_2;
        $jobs = $this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertAccepted()
            ->assertJsonPath('image.digest', self::DIGEST_2)->assertJsonCount(2, 'jobs')->json('jobs');
        $this->assertSame([self::DIGEST_2, self::DIGEST_2, null], [$one->fresh()->image_digest, $two->fresh()->image_digest, $failed->fresh()->image_digest]);
        $job = AgentJob::findOrFail($jobs[0]['id']);
        $this->assertSame(AgentAction::SetRuntime, $job->action);
        $this->assertSame(self::DIGEST_2, $job->payload['website']['imageDigest']);
        $this->assertStringNotContainsString('ghp_secret-token', json_encode($job->payload));

        // The job of one website fails: it keeps the old digest, and the panel shows it.
        $website = Website::findOrFail($job->website_id);
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, JobState::Failed, 'the health check failed');
        $this->assertSame(self::DIGEST_1, $website->fresh()->image_digest);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.runtime.digest', self::DIGEST_1);
        $this->assertSame(self::DIGEST_1, JobDispatcher::websitePayload($website->fresh())['website']['imageDigest']);
        // A new website gets the new digest.
        $this->assertSame(self::DIGEST_2, $image->fresh()->digest);

        // A new port goes to the websites too.
        AgentJob::query()->update(['state' => 'succeeded']);
        $this->patchJson("/api/v1/container-images/{$id}", ['containerPort' => 8080])->assertAccepted()->assertJsonCount(2, 'jobs');
    }

    public function test_the_sign_in_changes_and_stays_secret(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));
        $id = $this->addImage()->json('id');

        // A new password with the same user name. The panel checks it with the registry.
        $this->patchJson("/api/v1/container-images/{$id}", ['registryPassword' => 'wrong'])->assertJsonValidationErrors('registryPassword');
        $this->assertSame('ghp_secret-token', Image::find($id)->registry_password);
        // A new user name needs its password.
        $this->patchJson("/api/v1/container-images/{$id}", ['registryUsername' => 'robot'])->assertJsonValidationErrors('registryPassword');
        // No user name removes the sign-in. The private registry then refuses the image.
        $this->patchJson("/api/v1/container-images/{$id}", ['registryUsername' => null])
            ->assertJsonValidationErrors(['registryPassword' => 'The registry needs a sign-in for this image. Enter the user name and the password or the token.']);
        $this->assertSame('octocat', Image::find($id)->registry_username);
    }

    public function test_an_image_that_a_website_uses_cannot_be_removed(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $id = $this->addImage()->json('id');
        $website = $this->website($customer, $server, Image::findOrFail($id), 'one.example');

        $this->deleteJson("/api/v1/container-images/{$id}")->assertStatus(409);
        $other = $this->image(['name' => 'Other', 'family' => 'custom', 'custom' => true, 'reference' => 'ghcr.io/acme/other', 'tag' => '1']);
        $website->update(['image_id' => $other->id, 'previous_image_id' => $id]);
        $this->deleteJson("/api/v1/container-images/{$id}")->assertNoContent();
        $this->assertNull($website->fresh()->previous_image_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed container image', 'target' => 'Shop']);
    }

    public function test_the_panel_does_not_look_for_new_versions_of_an_image_of_a_customer(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));
        $image = Image::findOrFail($this->addImage()->json('id'));
        $checker = new ImageUpdateChecker(new RegistryClient, CosignVerifier::fromConfig(), app(RolloutEngine::class));

        $this->assertSame('no update: the customer updates the image', $checker->check($image));
    }
}

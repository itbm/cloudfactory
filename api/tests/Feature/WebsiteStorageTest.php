<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Server;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\JobOutcome;
use App\Services\Storage\StorageWebsites;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The storage of a website (docs/storage.md#website-storage): a bucket and a key that the
 * website gets in its environment variables while the key is active.
 */
class WebsiteStorageTest extends TestCase
{
    private const GB = 1024 ** 3;

    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private Server $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = $this->server(['name' => 's3-1', 'roles' => ['storage'], 'storage_hostname' => 's3.host.example', 'storage_status' => 'running', 'agent_features' => ['storage']]);
    }

    private function site(?Customer $customer = null, string $name = 'shop.acme.example', string $family = 'frankenphp'): Website
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $customer ??= $this->customer($this->plan(['features' => ['storage_buckets' => 3, 'storage_bytes' => 10 * self::GB]]));
        $server = Server::where('name', 'web-1')->first() ?? $this->server(['name' => 'web-1', 'certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $image = $this->image($family === 'frankenphp' ? [] : ['name' => 'Static', 'family' => $family, 'php_version' => null, 'reference' => "ghcr.io/cloudfactory/{$family}"]);

        return $this->website($customer, $server, $image, $name);
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded): void
    {
        app(JobOutcome::class)->finish(AgentJob::findOrFail($jobId), $state, $state === JobState::Failed ? 'failed' : null, []);
    }

    /** The jobs of an answer, as "action: title". */
    private static function jobs(array $jobs): array
    {
        return array_map(fn (array $j) => "{$j['action']}: {$j['title']}", $jobs);
    }

    public function test_storage_makes_a_bucket_and_a_key_that_the_website_gets_in_its_variables(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/storage";
        $this->getJson($url)->assertOk()->assertExactJson(['storage' => ['bucket' => null, 'key' => null, 'endpoint' => null, 'region' => 'us-east-1', 'variables' => []]]);

        // The first bucket of the customer also makes its storage instance and writes its keys.
        $response = $this->postJson($url)->assertAccepted()
            ->assertJsonPath('storage.bucket.websiteId', $website->id)
            ->assertJsonPath('storage.bucket.status', 'creating')
            ->assertJsonPath('storage.key.name', 'Website shop.acme.example')
            ->assertJsonPath('storage.key.websiteId', $website->id)
            ->assertJsonPath('storage.key.status', 'pending')
            ->assertJsonPath('storage.endpoint', 'https://s3.host.example')
            ->assertJsonPath('storage.variables', StorageWebsites::VARIABLES);
        $bucket = StorageBucket::findOrFail($response->json('storage.bucket.id'));
        $this->assertMatchesRegularExpression('/^shop-acme-example-[a-z0-9]{4}$/', $bucket->name);
        $this->assertSame([
            'SetStorageInstance: Create storage instance of Acme Ltd',
            "SetStorageBucket: Create bucket {$bucket->name}",
            'SetStorageKeys: Write the keys of the storage instance of Acme Ltd',
            'SetStorageKeys: Create key Website shop.acme.example',
        ], self::jobs($response->json('jobs')));
        $key = StorageKey::where('website_id', $website->id)->sole();
        $this->assertSame([$bucket->id => 'write'], $key->buckets->mapWithKeys(fn ($b) => [$b->id => $b->pivot->access])->all());
        // The storage jobs are jobs of the storage instance, not of the website.
        $this->assertNull(AgentJob::findOrFail($response->json('jobs.3.id'))->website_id);
        $this->postJson($url)->assertJsonValidationErrors(['website' => 'is on']);

        // A pending key gives no variables: SeaweedFS does not know it yet.
        $this->assertSame([], StorageWebsites::variablesFor($website));
        // When the agent wrote the key, the website starts again with the variables.
        $this->finish($response->json('jobs.3.id'));
        $runtime = AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id])->sole();
        $this->assertSame('Apply storage variables', $runtime->title);
        $variables = StorageWebsites::variablesFor($website);
        $this->assertSame(StorageWebsites::VARIABLES, array_keys($variables));
        $this->assertSame(['AWS_BUCKET' => $bucket->name, 'AWS_DEFAULT_REGION' => 'us-east-1', 'AWS_ENDPOINT' => 'https://s3.host.example', 'AWS_ENDPOINT_URL_S3' => 'https://s3.host.example',
            'AWS_REGION' => 'us-east-1', 'AWS_USE_PATH_STYLE_ENDPOINT' => 'true', 'S3_BUCKET' => $bucket->name], array_diff_key($variables, ['AWS_ACCESS_KEY_ID' => 1, 'AWS_SECRET_ACCESS_KEY' => 1]));
        $this->assertSame([$key->access_key, $key->secret_key], [$variables['AWS_ACCESS_KEY_ID'], $variables['AWS_SECRET_ACCESS_KEY']]);

        // The values are not in the job, in the website or in the API. The panel adds them when
        // it sends the job, after the variables of the user.
        $website->update(['environment' => ['APP_ENV' => 'production']]);
        $this->assertStringNotContainsString($key->secret_key, json_encode($runtime->payload));
        $this->assertStringNotContainsString($key->secret_key, (string) DB::table('websites')->where('id', $website->id)->value('environment'));
        $this->assertStringNotContainsString($key->secret_key, $this->getJson($url)->getContent());
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.environment', ['APP_ENV']);
        Http::fake([self::AGENT.'*' => Http::response(['jobId' => $runtime->id])]);
        (new SendJobToAgent($runtime->id))->handle(app(AgentClient::class));
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/SetRuntime') && (array) $r['website']['environment'] === ['APP_ENV' => 'production', ...$variables]);

        // While the storage is on, the names of the storage variables are not available, and the
        // storage variables count in the limit.
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['AWS_BUCKET' => 'other']])->assertJsonValidationErrors('variables.AWS_BUCKET');
        $many = [];
        for ($i = 0; $i < 41; $i++) {
            $many["V{$i}"] = 'x';
        }
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => $many])->assertJsonValidationErrors(['variables' => 'with the 9 variables of the storage']);
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['APP_DEBUG' => 'false']])->assertAccepted();

        // The bucket and the key of the website stay until the storage of the website is off.
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertJsonValidationErrors(['storageBucket' => 'A website uses this bucket.']);
        $this->deleteJson("/api/v1/storage-keys/{$key->id}")->assertJsonValidationErrors(['storageKey' => 'A website uses this key.']);
        $this->patchJson("/api/v1/storage-keys/{$key->id}", ['grants' => [['bucketId' => $bucket->id, 'access' => 'read']]])->assertJsonValidationErrors(['grants' => 'key of a website']);
        $this->patchJson("/api/v1/storage-keys/{$key->id}", ['name' => 'Shop', 'grants' => [['bucketId' => $bucket->id, 'access' => 'write']]])->assertOk()->assertJsonPath('job', null);
        $this->getJson('/api/v1/storage-buckets')->assertJsonPath('data.0.websiteId', $website->id);
        $this->getJson("/api/v1/storage-keys/{$key->id}")->assertJsonPath('websiteId', $website->id);
    }

    public function test_turning_off_the_storage_removes_the_key_and_keeps_the_bucket(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/storage";
        $this->deleteJson($url)->assertJsonValidationErrors(['website' => 'is off']);
        $on = $this->postJson($url, ['name' => 'shop-files'])->assertAccepted()->assertJsonPath('storage.bucket.name', 'shop-files');
        foreach ($on->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $key = StorageKey::where('website_id', $website->id)->sole();
        $this->assertSame('active', $key->status);

        $off = $this->deleteJson($url)->assertAccepted();
        $this->assertSame(['SetStorageKeys: Remove key Website shop.acme.example', 'SetRuntime: Remove storage variables'], self::jobs($off->json('jobs')));
        $this->assertSame($website->id, $off->json('jobs.1.websiteId'));
        $this->assertSame([null, 'removing'], [$key->fresh()->website_id, $key->fresh()->status]);
        $bucket = StorageBucket::where('name', 'shop-files')->sole();
        $this->assertNull($bucket->website_id);
        $this->assertSame([], StorageWebsites::variablesFor($website));
        $this->getJson($url)->assertOk()->assertJsonPath('storage.bucket', null)->assertJsonPath('storage.key', null)->assertJsonPath('storage.variables', []);
        // The removal of the key does not send SetRuntime again.
        $this->finish($off->json('jobs.0.id'));
        $this->assertNull(StorageKey::find($key->id));
        $this->assertSame(1, AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id, 'title' => 'Apply storage variables'])->count());

        // The bucket is free for the website again: a new key, and no new bucket.
        $again = $this->postJson($url, ['bucketId' => $bucket->id])->assertAccepted()->assertJsonPath('storage.bucket.id', $bucket->id);
        $this->assertSame(['SetStorageKeys: Create key Website shop.acme.example'], self::jobs($again->json('jobs')));
        $this->assertSame(1, StorageBucket::count());
    }

    public function test_storage_refuses_static_websites_variables_with_the_storage_names_and_used_buckets(): void
    {
        $website = $this->site();
        $customer = $website->customer;
        $this->actingWith($this->user(Role::Owner, $customer));
        $static = $this->site($customer, 'static.acme.example', 'static');
        $this->postJson("/api/v1/websites/{$static->id}/storage")->assertJsonValidationErrors(['website' => 'A static website gets no environment variables']);

        $website->update(['environment' => ['AWS_REGION' => 'eu-west-1', 'S3_BUCKET' => 'x']]);
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertJsonValidationErrors(['website' => 'sets AWS_REGION, S3_BUCKET']);
        $many = [];
        for ($i = 0; $i < 42; $i++) {
            $many["V{$i}"] = 'x';
        }
        $website->update(['environment' => $many]);
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertJsonValidationErrors(['website' => 'with the 9 variables of the storage']);
        $website->update(['environment' => null]);

        // Only a bucket of the customer that no website uses.
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['bucketId' => 'nope'])->assertJsonValidationErrors('bucketId');
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['bucketId' => 'nope', 'name' => 'shop-files'])->assertJsonValidationErrors('bucketId');
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['name' => 'Shop Files'])->assertJsonValidationErrors('name');
        $other = $this->site($customer, 'blog.acme.example');
        $taken = $this->postJson("/api/v1/websites/{$other->id}/storage", ['name' => 'blog-files'])->assertAccepted();
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['bucketId' => $taken->json('storage.bucket.id')])->assertJsonValidationErrors('bucketId');
        $foreign = $this->site($this->customer($this->plan(['features' => ['storage_buckets' => 3, 'storage_bytes' => 10 * self::GB]]), ['name' => 'Other', 'email' => 'o@example.com']), 'other.example');
        $this->actingWith($this->user(Role::Owner, $foreign->customer));
        $this->postJson("/api/v1/websites/{$foreign->id}/storage", ['bucketId' => $taken->json('storage.bucket.id')])->assertJsonValidationErrors('bucketId');
        // A different customer cannot see the website.
        $this->getJson("/api/v1/websites/{$website->id}/storage")->assertNotFound();

        // The plan limits apply as on the Storage page.
        $this->actingWith($this->user(Role::Owner, $customer));
        $customer->plan->update(['features' => ['storage_buckets' => 1, 'storage_bytes' => 10 * self::GB]]);
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertJsonValidationErrors(['name' => 'allows 1 bucket']);
        // A token with the websites scope turns on the storage. The storage scope is not enough.
        $this->actingWith($this->user(Role::Owner, $customer), ['storage:write']);
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertForbidden();
    }

    public function test_the_websites_lose_the_variables_when_their_storage_instance_goes(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        foreach ($this->postJson("/api/v1/websites/{$website->id}/storage", ['name' => 'shop-files'])->assertAccepted()->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $instance = StorageInstance::sole();

        $this->actingWith($this->user());
        $this->finish($this->deleteJson("/api/v1/storage-instances/{$instance->id}")->assertAccepted()->json('job.id'));
        $this->assertNull(StorageInstance::find($instance->id));
        $this->assertSame(1, AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id, 'title' => 'Remove storage variables'])->count());
        $this->assertSame([], StorageWebsites::variablesFor($website->fresh()));
    }

    public function test_a_removed_website_loses_its_key_and_its_bucket_stays(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $on = $this->postJson("/api/v1/websites/{$website->id}/storage", ['name' => 'shop-files'])->assertAccepted();
        foreach ($on->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $key = StorageKey::where('website_id', $website->id)->sole();

        $this->deleteJson("/api/v1/websites/{$website->id}")->assertAccepted();
        $this->assertSame([null, 'removing'], [$key->fresh()->website_id, $key->fresh()->status]);
        $this->assertNull(StorageBucket::where('name', 'shop-files')->sole()->website_id);
        $this->assertSame('Remove key Website shop.acme.example', AgentJob::where('action', AgentAction::SetStorageKeys->value)->latest('id')->first()->title);

        // In a storage instance that failed, the key stays as a key of the customer.
        $second = $this->site($website->customer, 'blog.acme.example');
        $more = $this->postJson("/api/v1/websites/{$second->id}/storage", ['bucketId' => StorageBucket::where('name', 'shop-files')->sole()->id])->assertAccepted();
        $this->finish($more->json('jobs.0.id'));
        StorageInstance::query()->update(['status' => 'failed']);
        $this->deleteJson("/api/v1/websites/{$second->id}")->assertAccepted();
        $kept = StorageKey::where('name', 'Website blog.acme.example')->sole();
        $this->assertSame([null, 'active'], [$kept->website_id, $kept->status]);
    }
}

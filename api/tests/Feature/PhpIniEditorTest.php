<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Validation\InputRules;
use Tests\TestCase;

/** The php.ini editor of a website: the settings of the table phpIni of schema/input-rules.json. */
class PhpIniEditorTest extends TestCase
{
    public function test_each_user_can_list_the_settings(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer()));

        $this->getJson('/api/v1/php-ini-settings')->assertOk()
            ->assertJsonCount(count(InputRules::PHP_INI), 'data')
            ->assertJsonPath('data.0.key', 'allow_url_fopen')
            ->assertJsonFragment(['key' => 'memory_limit', 'type' => 'size', 'min' => 16 * 1024 ** 2, 'memoryBound' => true]);
    }

    public function test_a_token_needs_the_scope_websites(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer()), ['dns']);

        $this->getJson('/api/v1/php-ini-settings')->assertForbidden();
    }

    /** The answer has an error for each line that is not valid, so the web panel can show each. */
    public function test_the_answer_has_an_error_for_each_value(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpIni' => [
            'memory_limit' => '8G', 'max_execution_time' => '60', 'display_errors' => 'yes', 'auto_prepend_file' => '/tmp/x.php',
        ]])->assertJsonValidationErrors([
            'phpIni.memory_limit' => 'The value is more than the memory limit of the website (2G).',
            'phpIni.display_errors' => 'Enter On or Off.',
            'phpIni.auto_prepend_file' => 'You cannot set auto_prepend_file.',
        ])->assertJsonMissingValidationErrors('phpIni.max_execution_time');
        $this->assertSame([], $website->fresh()->php_ini);
    }

    public function test_the_job_sends_the_new_values_to_the_agent(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $response = $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpIni' => [
            'error_reporting' => 'E_ALL & ~E_DEPRECATED', 'opcache.validate_timestamps' => 'Off', 'session.gc_maxlifetime' => 7200, 'post_max_size' => '128M',
        ]])->assertAccepted()->assertJsonPath('job.action', 'SetRuntime');
        $this->assertSame('7200', $response->json('website.runtime.phpIni')['session.gc_maxlifetime']);
        $this->assertSame(['error_reporting' => 'E_ALL & ~E_DEPRECATED', 'opcache.validate_timestamps' => 'Off', 'session.gc_maxlifetime' => '7200', 'post_max_size' => '128M'], $website->fresh()->php_ini);
    }
}

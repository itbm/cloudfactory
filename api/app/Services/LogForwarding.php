<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\LogForwarder;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Validation\InputRules;

/**
 * The log forwarding of the websites (docs/log-forwarding.md). After each change, the panel
 * sends all forwarders of the website to the agent of its server (SetLogForwarding). The agent
 * keeps them in a file and sends the new entries of the logs to each forwarder that is on.
 */
class LogForwarding
{
    /** The time limit of a read of the state of the forwarders, in seconds. */
    public const STATE_TIMEOUT = 5;

    /** The time limit of a test entry, in seconds. The agent itself waits 15 seconds. */
    public const TEST_TIMEOUT = 20;

    public function __construct(private JobDispatcher $jobs, private AgentClient $agent) {}

    /** @return list<LogForwarder> */
    public static function of(Website $website): array
    {
        return LogForwarder::where('website_id', $website->id)->orderBy('created_at')->orderBy('id')->get()->all();
    }

    /**
     * The number of forwarders that the website can have: the smallest limit of its plans
     * (PlanFeatures::plansOf). A website with no plan has the limit of the agent.
     */
    public static function limit(Website $website): int
    {
        $limits = array_map(fn ($plan) => $plan->limit('log_forwarders'), PlanFeatures::plansOf($website));

        return min([InputRules::MAX_LOG_FORWARDERS, ...$limits]);
    }

    /** Sends all forwarders of the website to the agent of its server. */
    public function dispatch(Website $website, string $title): AgentJob
    {
        return $this->jobs->dispatch($website->server, AgentAction::SetLogForwarding, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'websiteName' => $website->name,
            'forwarders' => array_map(self::forAgent(...), self::of($website)),
        ], $title, $website);
    }

    /** The new server of a website that moved gets its forwarders. */
    public function websiteMoved(Website $website): void
    {
        if (LogForwarder::where('website_id', $website->id)->exists()) {
            $this->dispatch($website, "Forward the logs of {$website->name}");
        }
    }

    /**
     * The state of each forwarder that is on, by ID, from the agent. Null when the agent does
     * not answer in time: the list of the forwarders loads with no state.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function states(Website $website): ?array
    {
        if ($website->server === null) {
            return null;
        }
        try {
            $result = $this->agent->call($website->server, 'GetLogForwarding', ['websiteId' => $website->id], self::STATE_TIMEOUT);
        } catch (AgentCallException) {
            return null;
        }
        $out = [];
        foreach ((array) ($result['forwarders'] ?? []) as $s) {
            // The agent gives each 64-bit number as text.
            $out[(string) ($s['id'] ?? '')] = [
                'sent' => (int) ($s['sent'] ?? 0),
                'dropped' => (int) ($s['dropped'] ?? 0),
                'lastError' => ($s['lastError'] ?? '') !== '' ? (string) $s['lastError'] : null,
                'lastSentAt' => ($s['lastSentAt'] ?? '') !== '' ? (string) $s['lastSentAt'] : null,
            ];
        }

        return $out;
    }

    /**
     * Asks the agent to send one test entry to the forwarder now. Gives the error of the
     * destination, or null when the destination accepted the entry.
     *
     * @throws AgentCallException
     */
    public function test(Website $website, LogForwarder $forwarder): ?string
    {
        $result = $this->agent->call($website->server, 'TestLogForwarder', [
            'websiteId' => $website->id,
            'websiteName' => $website->name,
            'forwarder' => self::forAgent($forwarder),
        ], self::TEST_TIMEOUT);
        $error = (string) ($result['error'] ?? '');

        return $error === '' ? null : $error;
    }

    /**
     * A forwarder for the agent, with its credentials. Only the payload of the job has them,
     * and the panel keeps the payload encrypted.
     *
     * @return array<string, mixed>
     */
    public static function forAgent(LogForwarder $f): array
    {
        return [
            'id' => $f->id,
            'kind' => $f->kind,
            'url' => $f->url,
            'sources' => array_values($f->sources ?? []),
            'enabled' => $f->enabled,
            'credentials' => (object) array_filter((array) ($f->credentials ?? []), fn ($v) => is_string($v) && $v !== ''),
        ];
    }
}

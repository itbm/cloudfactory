<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailSenderRule;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The policy of a mail domain: the catch-all address and the sender rules.
 *
 * - The catch-all address gets the mail for each address of the domain that does not exist. It
 *   is an active mailbox or an active alias of the same domain. A forwarder cannot be the
 *   catch-all address: it would send spam to other mail servers.
 * - A sender rule blocks or allows the mail of a sender. Other mail servers can send a false
 *   sender address, so an allow rule is only for a sender that the customer trusts.
 *
 * Each job has all of the policy of the domain, so the job can run again. The panel changes
 * its records before the job, and puts them back when the job fails (failed()).
 */
class MailPolicy
{
    public function __construct(private JobDispatcher $jobs) {}

    /**
     * Sends all of the policy of the domain to the mail server. "revert" tells failed() how to
     * put back the state from before the change.
     *
     * @param  array<string, mixed>  $revert
     */
    public function send(MailDomain $domain, array $revert, string $title): AgentJob
    {
        return $this->jobs->dispatch($domain->server, AgentAction::SetMailDomainPolicy, self::payload($domain) + ['revert' => $revert], $title, customerId: $domain->customer_id);
    }

    /**
     * The policy of the domain for the agent. The rules of a mailbox that the panel removes are
     * not in it: the agent removes them with the mailbox.
     *
     * @return array<string, mixed>
     */
    public static function payload(MailDomain $domain): array
    {
        $rules = self::sorted(MailSenderRule::with('mailbox')->where('mail_domain_id', $domain->id)->get())
            ->reject(fn (MailSenderRule $r) => $r->mailbox?->status === MailDomain::REMOVING)
            ->map(fn (MailSenderRule $r) => ['localPart' => $r->mailbox?->local_part ?? '', 'sender' => $r->sender, 'allow' => $r->action === MailSenderRule::ALLOW]);

        return [
            'domain' => $domain->name,
            'mailDomainId' => $domain->id,
            'catchAll' => (string) $domain->catch_all,
            'senderRules' => $rules->values()->all(),
        ];
    }

    /**
     * The rules of the domain first, then the rules of each mailbox by its address. The rules of
     * one address are in the order of the sender.
     *
     * @param  Collection<int, MailSenderRule>  $rules
     * @return Collection<int, MailSenderRule>
     */
    public static function sorted(Collection $rules): Collection
    {
        return $rules->sort(fn (MailSenderRule $a, MailSenderRule $b) => strcmp($a->mailbox?->local_part ?? '', $b->mailbox?->local_part ?? '') ?: strcmp($a->sender, $b->sender))->values();
    }

    /**
     * Refuses a catch-all address that is not an active mailbox or an active alias of the
     * domain.
     *
     * @throws ValidationException
     */
    public static function checkCatchAll(MailDomain $domain, string $localPart): void
    {
        $error = self::catchAllError($domain, $localPart);
        if ($error !== null) {
            throw ValidationException::withMessages(['localPart' => $error]);
        }
    }

    /** Why the address cannot be the catch-all address, or null when it can. */
    private static function catchAllError(MailDomain $domain, string $localPart): ?string
    {
        $alias = MailAlias::where('mail_domain_id', $domain->id)->where('local_part', $localPart)->first();
        if ($alias?->kind === MailAlias::FORWARDER) {
            return 'A forwarder cannot be the catch-all address. Choose a mailbox or an alias of this domain.';
        }
        $active = $alias?->status === MailDomain::ACTIVE
            || Mailbox::where('mail_domain_id', $domain->id)->where('local_part', $localPart)->where('status', MailDomain::ACTIVE)->exists();

        return $active ? null : 'Choose a mailbox or an alias of this domain.';
    }

    /**
     * Refuses the removal of a mailbox or an alias that is the catch-all address of its domain.
     * The user chooses a different catch-all address, or turns it off, first.
     *
     * @param  list<string>  $localParts
     *
     * @throws ValidationException
     */
    public static function refuseCatchAll(MailDomain $domain, array $localParts, string $key = 'mailboxId'): void
    {
        if ($domain->catch_all !== null && in_array($domain->catch_all, $localParts, true)) {
            throw ValidationException::withMessages([$key => "{$domain->catch_all}@{$domain->name} is the catch-all address of the domain. Change the catch-all address first."]);
        }
    }

    /**
     * The job failed: the panel puts back the state from before the change.
     *
     * - "catchAll": the old address, when the domain has the new address still. An old address
     *   that was removed in the meantime is not put back.
     * - "added": the new rules go.
     * - "removed": the rules come back with the same IDs, when their domain and their mailbox
     *   exist still and no rule has the same sender.
     *
     * @param  array<string, mixed>  $p
     */
    public static function failed(array $p): void
    {
        $domain = MailDomain::find($p['mailDomainId'] ?? '');
        $revert = is_array($p['revert'] ?? null) ? $p['revert'] : [];
        if (! $domain) {
            return;
        }
        $catchAll = $revert['catchAll'] ?? null;
        if (is_array($catchAll) && $domain->catch_all === ($catchAll['to'] ?? null)) {
            $from = is_string($catchAll['from'] ?? null) ? $catchAll['from'] : null;
            $domain->update(['catch_all' => $from !== null && self::catchAllError($domain, $from) === null ? $from : null]);
        }
        $added = array_filter((array) ($revert['added'] ?? []), 'is_string');
        if ($added !== []) {
            MailSenderRule::where('mail_domain_id', $domain->id)->whereIn('id', $added)->delete();
        }
        foreach ((array) ($revert['removed'] ?? []) as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ($row['mail_domain_id'] ?? null) !== $domain->id) {
                continue;
            }
            $mailbox = $row['mailbox_id'] ?? null;
            if ($mailbox !== null && ! Mailbox::where('mail_domain_id', $domain->id)->whereKey($mailbox)->exists()) {
                continue;
            }
            if (MailSenderRule::whereKey($row['id'])->exists() || MailSenderRule::where('mail_domain_id', $domain->id)->where('mailbox_id', $mailbox)->where('sender', $row['sender'] ?? '')->exists()) {
                continue;
            }
            (new MailSenderRule)->forceFill([
                'id' => $row['id'], 'customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'mailbox_id' => $mailbox,
                'sender' => (string) ($row['sender'] ?? ''), 'action' => ($row['action'] ?? null) === MailSenderRule::ALLOW ? MailSenderRule::ALLOW : MailSenderRule::BLOCK,
                'created_at' => $row['created_at'] ?? now(),
            ])->save();
        }
    }
}

<?php

namespace App\Services\Dns;

use App\Models\Customer;
use App\Models\DnsRecord;
use App\Models\DnsTemplate;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\Server;
use App\Models\Website;
use App\Services\Branding;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DNS zone templates (docs/dns.md#zone-templates): the records that the panel adds to each new
 * zone, for example the MX and SPF records of the mail service of a brand.
 *
 * - The administrator sets the default template of the panel. A reseller sets its own template.
 * - A zone gets the template of the brand of its customer, as Branding finds the brand: a
 *   reseller and its customers see the brand of the reseller. When that reseller has no
 *   template, the zone gets the template of the nearest reseller above it, else the default
 *   template.
 * - The name and the value of a record can have variables: {domain}, {ipv4}, {ipv6} and
 *   {mailHost}. A record with a variable that has no value for the zone does not go to the zone.
 * - The records are ordinary records of the customer. The panel checks each one as a record
 *   that a user adds (Records::check), and skips a record that the zone cannot take.
 */
class Templates
{
    /** The most records of a template. */
    public const MAX_RECORDS = 50;

    /** The variables, with the values that the check of a template uses in their place. */
    public const SAMPLES = ['domain' => 'example.com', 'ipv4' => '192.0.2.1', 'ipv6' => '2001:db8::1', 'mailHost' => 'mail.example.net'];

    /** The code of a skipped record that has a variable with no value. */
    public const NO_VALUE = 'variable';

    /** A variable in a name or a value, for example {domain}. */
    private const VARIABLE = '/\{([A-Za-z0-9_]+)\}/';

    /** The template that the brand saved: null is the default template of the panel, else a reseller. */
    public static function of(?Customer $reseller): ?DnsTemplate
    {
        return DnsTemplate::when($reseller, fn ($q) => $q->where('reseller_id', $reseller->id), fn ($q) => $q->whereNull('reseller_id'))->first();
    }

    /**
     * The resellers whose templates a customer can get, nearest first: the reseller of the brand
     * of the customer (Branding::resellerOf, the customer itself for a reseller), then the
     * resellers above that reseller. Empty for a customer of the panel itself.
     *
     * @return list<Customer>
     */
    public static function brands(?Customer $customer): array
    {
        $first = Branding::resellerOf($customer);

        return $first === null ? [] : [$first, ...$first->ancestors()->all()];
    }

    /**
     * The template of the zones of a customer: the template of the nearest reseller in
     * brands(), else the default template. Null when none applies. Null for the customer gives
     * the default template.
     */
    public static function applying(?Customer $customer): ?DnsTemplate
    {
        return self::first(self::brands($customer));
    }

    /**
     * The template that the customers of a brand get when the brand has no template: the
     * template of the resellers above the reseller, else the default template. Null for the
     * default template itself.
     */
    public static function fallback(?Customer $reseller): ?DnsTemplate
    {
        return $reseller === null ? null : self::first($reseller->ancestors()->all());
    }

    /** @param  list<Customer>  $resellers  Nearest first. */
    private static function first(array $resellers): ?DnsTemplate
    {
        $ids = array_map(fn (Customer $c) => $c->id, $resellers);
        $templates = DnsTemplate::whereIn('reseller_id', $ids)->orWhereNull('reseller_id')->get();
        foreach ($ids as $id) {
            if ($template = $templates->firstWhere('reseller_id', $id)) {
                return $template;
            }
        }

        return $templates->first(fn (DnsTemplate $t) => $t->reseller_id === null);
    }

    /**
     * The value of {mailHost} for the zones of a customer: the mail host name of the nearest
     * brand in brands() that has one (Branding), else the host name of the mail server of the
     * customer, else of the first server of the panel with a mail server that runs. Null for the
     * customer gives the value for a customer of the panel with no mail domain.
     */
    public static function mailHost(?Customer $customer): ?string
    {
        foreach (self::brands($customer) as $reseller) {
            if (is_string($reseller->branding['mailHost'] ?? null)) {
                return $reseller->branding['mailHost'];
            }
        }
        $running = fn (?Server $s) => $s !== null && $s->hasMail() && $s->mail_status === 'running';
        // A customer has all its mail domains on one server (Mail::host).
        $own = $customer ? Server::find($customer->mailDomains()->value('server_id')) : null;
        if ($running($own)) {
            return $own->mail_hostname;
        }

        return Server::whereNotNull('mail_hostname')->where('mail_status', 'running')->orderBy('name')->get()->first($running)?->mail_hostname;
    }

    /**
     * Checks the records of a template, and gives them in the form that the panel keeps. Each
     * record, with the sample values in place of its variables (SAMPLES), must be a record that
     * a zone with no provider takes (Records::normalize). The records must agree with each
     * other: a name with a CNAME record has no other record, no record is there twice, and a DS
     * record has the NS records of its name. The panel keeps the NS records of the zone itself.
     * The name and the value stay as the user wrote them, with the variables.
     *
     * @param  list<array<string, mixed>>  $input
     * @return list<array{name: string, type: string, ttl: int, value: string, priority: ?int, proxied: ?bool}>
     *
     * @throws ValidationException
     */
    public static function check(array $input): array
    {
        if (count($input) > self::MAX_RECORDS) {
            self::fail('records', 'A DNS template can have '.self::MAX_RECORDS.' records.');
        }
        $zone = new DnsZone(['name' => self::SAMPLES['domain']]);
        $records = [];
        $samples = [];
        foreach (array_values($input) as $i => $r) {
            $type = strtoupper(trim((string) ($r['type'] ?? '')));
            $name = trim((string) ($r['name'] ?? ''));
            $name = $name === '' ? '@' : $name;
            $value = trim((string) ($r['value'] ?? ''));
            foreach (['name' => $name, 'value' => $value] as $field => $text) {
                $unknown = array_diff(self::used($text), array_keys(self::SAMPLES));
                if ($unknown !== []) {
                    self::fail("records.{$i}.{$field}", 'The panel has no variable {'.reset($unknown).'}. Use {domain}, {ipv4}, {ipv6} or {mailHost}.');
                }
            }
            $proxied = isset($r['proxied']) ? (bool) $r['proxied'] : null;
            if ($proxied !== null && ! in_array($type, Proxy::TYPES, true)) {
                self::fail("records.{$i}.proxied", 'Only A, AAAA and CNAME records can use the proxy of a DNS provider.');
            }
            try {
                $sample = Records::normalize($zone, [
                    'type' => $type, 'name' => self::fill($name, self::SAMPLES), 'value' => self::fill($value, self::SAMPLES),
                    'ttl' => $r['ttl'] ?? Records::DEFAULT_TTL, 'priority' => $r['priority'] ?? null,
                ]);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $field) => ["records.{$i}.{$field}" => $messages])->all());
            }
            self::checkPlace($sample, $samples, $i);
            $samples[] = $sample;
            $records[] = ['name' => $name, 'type' => $sample['type'], 'ttl' => $sample['ttl'], 'value' => $value, 'priority' => $sample['priority'], 'proxied' => $proxied];
        }
        foreach ($samples as $i => $r) {
            if ($r['type'] === 'DS' && ! collect($samples)->contains(fn (array $o) => $o['type'] === 'NS' && $o['name'] === $r['name'])) {
                self::fail("records.{$i}.name", "The template has no NS record for {$r['name']}. A DS record is for a sub-domain at different name servers: also add the NS records of {$r['name']} to the template.");
            }
        }

        return $records;
    }

    /**
     * The rules of the DNS for the records of a template with the same name, as for the records
     * of a zone (Records::checkPlace). The numbers in the messages start at 1, as in the list.
     *
     * @param  array{name: string, type: string, value: string, priority: ?int}  $record
     * @param  list<array{name: string, type: string, value: string, priority: ?int}>  $before
     */
    private static function checkPlace(array $record, array $before, int $i): void
    {
        ['name' => $name, 'type' => $type] = $record;
        if ($name === '@' && $type === 'NS') {
            self::fail("records.{$i}.name", 'The panel keeps the name servers of the zone itself. A template can have NS records only for a sub-domain, for example shop.');
        }
        if ($name === '@' && $type === 'CNAME') {
            self::fail("records.{$i}.name", 'The zone itself cannot have a CNAME record. Use an A record or an AAAA record for @.');
        }
        foreach ($before as $j => $other) {
            if ($other['name'] !== $name) {
                continue;
            }
            $number = $j + 1;
            if ($type === 'CNAME' || $other['type'] === 'CNAME') {
                self::fail("records.{$i}.name", "Record {$number} has the same name. A name with a CNAME record cannot have other records.");
            }
            if ($other['type'] === $type && $other['value'] === $record['value'] && $other['priority'] === $record['priority']) {
                self::fail("records.{$i}.value", "Record {$number} is the same record.");
            }
        }
    }

    /**
     * Saves the template of a brand: null is the default template, else a reseller. An empty
     * list removes the template.
     *
     * @param  list<array<string, mixed>>  $records  The result of check().
     */
    public static function save(?Customer $reseller, array $records): void
    {
        $write = fn () => DB::transaction(function () use ($reseller, $records) {
            $template = DnsTemplate::when($reseller, fn ($q) => $q->where('reseller_id', $reseller->id), fn ($q) => $q->whereNull('reseller_id'))->lockForUpdate()->first();
            if ($records === []) {
                $template?->delete();

                return;
            }
            $template ??= new DnsTemplate(['reseller_id' => $reseller?->id]);
            $template->records = $records;
            $template->save();
        });
        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            // A request at the same time made the template first. This request changes it.
            $write();
        }
    }

    /**
     * Adds the records of the template of the customer of a new zone, after its NS records and
     * the records of its websites. A record that the zone cannot take is skipped with the
     * reason, in the form of the skipped records of an import. Null when no template applies.
     *
     * @return ?array{added: list<array<string, mixed>>, skipped: list<array{line: int, text: string, code: string, reason: string}>}
     */
    public static function apply(DnsZone $zone): ?array
    {
        $template = self::applying($zone->customer);
        if ($template === null) {
            return null;
        }
        [$values, $missing] = self::values($zone);
        $proxy = Proxy::available($zone);
        $numbered = [];
        foreach ($template->records as $i => $r) {
            $numbered[] = ['line' => $i + 1] + $r;
        }
        // A DS record needs the NS records of its name, as in an import.
        $numbered = [...array_filter($numbered, fn (array $r) => $r['type'] !== 'DS'), ...array_filter($numbered, fn (array $r) => $r['type'] === 'DS')];
        $added = [];
        $skipped = [];
        DB::transaction(function () use ($zone, $numbered, $values, $missing, $proxy, &$added, &$skipped) {
            // The same lock as for a record that a user adds.
            DnsZone::whereKey($zone->id)->lockForUpdate()->first();
            $websites = $zone->records()->where('managed', DnsRecord::WEBSITE)->pluck('name')->flip();
            foreach ($numbered as $r) {
                $empty = collect(self::used($r['name'].' '.$r['value']))->first(fn (string $v) => ($values[$v] ?? []) === []);
                if ($empty !== null) {
                    $skipped[] = ['line' => $r['line'], 'text' => self::text($r), 'code' => self::NO_VALUE, 'reason' => $missing[$empty]];

                    continue;
                }
                foreach (self::expand($r, $values) as $one) {
                    $input = ['type' => $one['type'], 'name' => $one['name'], 'value' => $one['value'], 'ttl' => $one['ttl'], 'priority' => $one['priority'],
                        // The proxy applies only at a provider with a proxy. Elsewhere the record has no setting.
                        'proxied' => $proxy && in_array($one['type'], Proxy::TYPES, true) ? (bool) ($one['proxied'] ?? false) : null];
                    try {
                        $name = Records::normalize($zone, $input)['name'];
                        if (in_array($one['type'], ['A', 'AAAA', 'CNAME'], true) && $websites->has($name)) {
                            $skipped[] = ['line' => $r['line'], 'text' => self::text($one), 'code' => ZoneFile::WEBSITE,
                                'reason' => 'The panel made the address records of this name for a website on this panel. The website keeps them.'];

                            continue;
                        }
                        $record = $zone->records()->create(Records::check($zone, $input));
                    } catch (ValidationException $e) {
                        $skipped[] = ['line' => $r['line'], 'text' => self::text($one), 'code' => ZoneFile::INVALID, 'reason' => collect($e->errors())->flatten()->first() ?? 'The record is not valid.'];

                        continue;
                    }
                    $added[] = ['line' => $r['line'], 'name' => $record->name, 'type' => $record->type, 'value' => $record->value, 'ttl' => $record->ttl, 'priority' => $record->priority, 'proxied' => $record->proxied];
                }
            }
        });
        usort($added, fn (array $a, array $b) => $a['line'] <=> $b['line']);
        usort($skipped, fn (array $a, array $b) => $a['line'] <=> $b['line']);

        return ['added' => $added, 'skipped' => $skipped];
    }

    /**
     * The values of the variables for a zone, and the reason for each variable with no value.
     * {ipv4} and {ipv6} are the public addresses of the server of the oldest website of the
     * customer with a domain in the zone, as for the records of the website (Zones::addresses).
     *
     * @return array{0: array<string, list<string>>, 1: array<string, string>}
     */
    private static function values(DnsZone $zone): array
    {
        $website = Website::with(['domains', 'server'])->where('customer_id', $zone->customer_id)
            ->whereHas('domains', fn ($q) => $q->where('name', $zone->name)->orWhereLike('name', '%.'.$zone->name))
            ->orderBy('created_at')->orderBy('id')->get()
            ->first(fn (Website $w) => $w->domains->contains(fn (Domain $d) => Zones::zoneOf($zone->customer_id, $d->name)?->is($zone)));
        $addresses = Zones::addresses($website?->server);
        $of = fn (string $type) => array_values(array_map(fn (array $a) => $a[1], array_filter($addresses, fn (array $a) => $a[0] === $type)));
        $host = self::mailHost($zone->customer);
        $values = ['domain' => [$zone->name], 'ipv4' => $of('A'), 'ipv6' => $of('AAAA'), 'mailHost' => $host === null ? [] : [$host]];
        $address = fn (string $kind) => $website === null
            ? "No website of the customer has a domain in this zone, so {{$kind}} has no value."
            : "The server of the website {$website->name} has no public ".($kind === 'ipv4' ? 'IPv4' : 'IPv6')." address, so {{$kind}} has no value.";

        return [$values, [
            'ipv4' => $address('ipv4'),
            'ipv6' => $address('ipv6'),
            'mailHost' => 'The brand of the customer has no mail host name, and no server of the panel has a mail server that runs, so {mailHost} has no value.',
        ]];
    }

    /**
     * The records of one record of a template: one for each value of each variable. For
     * example, a record with {ipv4} gives one record for each IPv4 address.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, list<string>>  $values
     * @return list<array<string, mixed>>
     */
    private static function expand(array $record, array $values): array
    {
        $choices = [[]];
        foreach (self::used($record['name'].' '.$record['value']) as $variable) {
            $next = [];
            foreach ($choices as $choice) {
                foreach ($values[$variable] as $value) {
                    $next[] = $choice + [$variable => $value];
                }
            }
            $choices = $next;
        }

        return array_map(fn (array $choice) => ['name' => self::fill($record['name'], $choice), 'value' => self::fill($record['value'], $choice)] + $record, $choices);
    }

    /** @return list<string> The names of the variables in a text, for example "domain". */
    private static function used(string $text): array
    {
        preg_match_all(self::VARIABLE, $text, $m);

        return array_values(array_unique($m[1]));
    }

    /** @param  array<string, string>  $values */
    private static function fill(string $text, array $values): string
    {
        return strtr($text, collect($values)->mapWithKeys(fn (string $v, string $k) => ['{'.$k.'}' => $v])->all());
    }

    /** A record as one line of a zone file, for a skipped record. */
    private static function text(array $r): string
    {
        return mb_substr(trim("{$r['name']} {$r['ttl']} {$r['type']} ".($r['priority'] !== null ? "{$r['priority']} " : '').$r['value']), 0, 300);
    }

    /** @throws ValidationException */
    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}

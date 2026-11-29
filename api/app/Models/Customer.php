<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'branding',
    'email',
    'name',
    'plan_id',
    'plan_ids',
    'reseller_id',
    'role',
    'suspended',
    'suspended_by',
])]
class Customer extends Model
{
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'branding' => 'array',
            'suspended' => 'boolean',
            'plan_ids' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function websites(): HasMany
    {
        return $this->hasMany(Website::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function networks(): HasMany
    {
        return $this->hasMany(Network::class);
    }

    public function databaseServers(): HasMany
    {
        return $this->hasMany(DatabaseServer::class);
    }

    public function mailDomains(): HasMany
    {
        return $this->hasMany(MailDomain::class);
    }

    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class);
    }

    public function dnsZones(): HasMany
    {
        return $this->hasMany(DnsZone::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'reseller_id');
    }

    /**
     * R-07: the plans that this reseller can give to its customers. The administrator sets them.
     * With no list, the reseller can give only its own plan.
     *
     * @return list<string>
     */
    public function allowedPlanIds(): array
    {
        return array_values(array_unique([$this->plan_id, ...($this->plan_ids ?? [])]));
    }

    /**
     * The plans that this reseller can give to the customers below it and to their websites:
     * the plans of allowedPlanIds(), and the plans that the reseller made.
     *
     * @return list<string>
     */
    public function givablePlanIds(): array
    {
        return array_values(array_unique([...$this->allowedPlanIds(), ...Plan::where('reseller_id', $this->id)->orderBy('id')->pluck('id')->all()]));
    }

    /** CF-08: suspended by itself, or through its reseller. */
    public function isSuspended(): bool
    {
        return $this->suspended || ($this->reseller_id !== null && ($this->reseller?->suspended ?? false));
    }

    /**
     * Removes all tokens of the users of this customer and, for a reseller, of the users of
     * the customers below it. Then a suspension takes effect at once.
     */
    public function revokeTokens(): void
    {
        User::whereIn('customer_id', $this->treeIds())->each(fn (User $user) => $user->tokens()->delete());
    }

    /**
     * The IDs of this customer and of all the customers below it, at all depths: the customers
     * of a reseller, their customers, and so on. One recursive query. UNION keeps each customer
     * one time, so a loop of resellers in bad data cannot make the query go on forever.
     *
     * @return list<string>
     */
    public function treeIds(): array
    {
        $rows = $this->getConnection()->select(
            'WITH RECURSIVE tree_ids(id) AS ('
            .' SELECT id FROM customers WHERE id = ?'
            .' UNION'
            .' SELECT customers.id FROM customers JOIN tree_ids ON customers.reseller_id = tree_ids.id'
            .') SELECT id FROM tree_ids ORDER BY id',
            [$this->id],
        );

        return array_map(fn (object $row) => (string) $row->id, $rows);
    }

    /**
     * The resellers above this customer at all depths, nearest first: its reseller, the reseller
     * of that reseller, and so on. One recursive query. UNION keeps each customer one time, and
     * the walk stops at a customer that it found before, so a loop in bad data cannot go on
     * forever.
     *
     * @return Collection<int, Customer>
     */
    public function ancestors(): Collection
    {
        $line = static::fromQuery(
            'WITH RECURSIVE line_ids(id) AS ('
            .' SELECT id FROM customers WHERE id = ?'
            .' UNION'
            .' SELECT customers.reseller_id FROM customers JOIN line_ids ON customers.id = line_ids.id WHERE customers.reseller_id IS NOT NULL'
            .') SELECT customers.* FROM customers JOIN line_ids ON customers.id = line_ids.id',
            [$this->id],
        )->keyBy('id');
        $ancestors = new Collection;
        $seen = [$this->id => true];
        for ($id = $line->get($this->id)?->reseller_id; $id !== null && $line->has($id) && ! isset($seen[$id]); $id = $line->get($id)->reseller_id) {
            $seen[$id] = true;
            $ancestors->push($line->get($id));
        }

        return $ancestors;
    }

    /**
     * Locks the rows of the resellers above a customer, and then the row of the customer, for
     * a check of the plan limits. The caller runs it in a transaction. Each request locks from
     * the top of the tree down. Thus all requests lock the rows of a tree in the same order, and
     * two requests cannot wait for each other at the same time (a deadlock). Gives the customer
     * with its plan.
     */
    public static function lockForLimits(string $id): self
    {
        $customer = static::findOrFail($id);
        foreach ($customer->ancestors()->reverse() as $reseller) {
            static::whereKey($reseller->id)->lockForUpdate()->first();
        }

        return static::with('plan')->lockForUpdate()->findOrFail($id);
    }
}

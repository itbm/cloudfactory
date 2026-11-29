<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'branding',
    'edge_pages',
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
            'edge_pages' => 'array',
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

    /** CF-08: suspended by itself, or through its reseller. */
    public function isSuspended(): bool
    {
        return $this->suspended || ($this->reseller_id !== null && ($this->reseller?->suspended ?? false));
    }

    /**
     * Removes all tokens of the users of this customer and, for a reseller, of the users of
     * its customers. Then a suspension takes effect at once.
     */
    public function revokeTokens(): void
    {
        $customerIds = Customer::where('id', $this->id)->orWhere('reseller_id', $this->id)->pluck('id');
        User::whereIn('customer_id', $customerIds)->each(fn (User $user) => $user->tokens()->delete());
    }
}

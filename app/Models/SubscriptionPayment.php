<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class SubscriptionPayment extends Model
{
    protected $fillable = [
        'subscription_id',
        'user_id',
        'subscription_plan_id',
        'plan_slug',
        'amount',
        'payment_reference',
        'provider_reference',
        'payment_method',
        'paid_at',
    ];

    /**
     * The subscription ledger only exists after its migration has run.
     *
     * Old deployments (and a database restored from an older dump) can be missing
     * this table; revenue screens must fall back to `subscriptions.amount_paid`
     * instead of throwing a 500.
     */
    public static function tableReady(): bool
    {
        return Schema::hasTable((new static)->getTable());
    }

    /**
     * True when the ledger table exists AND already holds rows worth using.
     */
    public static function ledgerReady(): bool
    {
        return static::tableReady() && static::query()->exists();
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    /**
     * Ledger rows paid within the current calendar month.
     */
    public function scopePaidThisMonth(Builder $query): Builder
    {
        return $query->where('paid_at', '>=', now()->startOfMonth());
    }
}

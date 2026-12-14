<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stripe PaymentIntent mirror for an online booking deposit.
 */
class Payment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELED = 'canceled';

    protected $fillable = [
        'booking_id',
        'stripe_payment_intent_id',
        'amount',
        'currency',
        'status',
        'failure_message',
        'stripe_fee',
        'stripe_net',
        'stripe_fee_synced_at',
        'stripe_fee_attempts',
        'stripe_fee_failed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'stripe_fee' => 'decimal:2',
        'stripe_net' => 'decimal:2',
        'stripe_fee_synced_at' => 'datetime',
        'stripe_fee_attempts' => 'integer',
        'stripe_fee_failed_at' => 'datetime',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}

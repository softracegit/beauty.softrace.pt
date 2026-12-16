<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pagamento Stripe feito na Agenda: pré-pagamento da receção (MB WAY ou cartão guardado) ou MB WAY na caixa.
 * Os do booking estão em {@see Payment}.
 */
class AgendaStripePayment extends Model
{
    public const KIND_RESERVA = 'reserva';

    public const KIND_CAIXA = 'caixa';

    public const METHOD_CARD = 'card';

    public const METHOD_MBWAY = 'mb_way';

    protected $fillable = [
        'store_id',
        'calendar_event_id',
        'client_id',
        'sale_id',
        'staff_user_id',
        'stripe_payment_intent_id',
        'kind',
        'method',
        'amount',
        'wallet_amount',
        'total',
        'paid_at',
        'stripe_fee',
        'stripe_net',
        'stripe_fee_synced_at',
        'stripe_fee_attempts',
        'stripe_fee_failed_at',
        'refunded_at',
        'refunded_amount',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'wallet_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_at' => 'datetime',
        'stripe_fee' => 'decimal:2',
        'stripe_net' => 'decimal:2',
        'stripe_fee_synced_at' => 'datetime',
        'stripe_fee_attempts' => 'integer',
        'stripe_fee_failed_at' => 'datetime',
        'refunded_at' => 'datetime',
        'refunded_amount' => 'decimal:2',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function calendarEvent(): BelongsTo
    {
        return $this->belongsTo(CalendarEvent::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_user_id');
    }

    public static function methodFromTypes(mixed $types): string
    {
        $first = is_array($types) && isset($types[0]) ? strtolower((string) $types[0]) : '';

        return $first === 'card' ? self::METHOD_CARD : self::METHOD_MBWAY;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Contacto feito a um cliente (telefonema, WhatsApp…), registado no CRM.
 * Usado no dashboard Clientes → "Clientes a recuperar": quem já foi contactado sai da lista durante uns dias.
 */
class ClientContact extends Model
{
    public const CHANNEL_TELEFONE = 'telefone';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_PRESENCIAL = 'presencial';

    public const CHANNEL_EMAIL = 'email';

    public const REASON_EM_RISCO = 'em_risco';

    public const REASON_SEM_PROXIMA = 'sem_proxima';

    protected $fillable = [
        'organization_id',
        'store_id',
        'client_id',
        'user_id',
        'channel',
        'reason',
        'note',
        'contacted_at',
    ];

    protected $casts = [
        'contacted_at' => 'datetime',
    ];

    /** @return array<string, string> */
    public static function channels(): array
    {
        return [
            self::CHANNEL_TELEFONE => 'Telefone',
            self::CHANNEL_WHATSAPP => 'WhatsApp',
            self::CHANNEL_SMS => 'SMS',
            self::CHANNEL_PRESENCIAL => 'Pessoalmente',
            self::CHANNEL_EMAIL => 'Email',
        ];
    }

    /** @return list<string> */
    public static function reasons(): array
    {
        return [self::REASON_EM_RISCO, self::REASON_SEM_PROXIMA];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}

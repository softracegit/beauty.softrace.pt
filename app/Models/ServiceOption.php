<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ServiceOption extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['service_id', 'name', 'description', 'short_description', 'duration', 'price', 'online_price', 'sort_order', 'is_baseline', 'type', 'archived_at'])
            ->logOnlyDirty()
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => 'Opção de serviço criada',
                'updated' => 'Opção de serviço atualizada',
                'deleted' => 'Opção de serviço eliminada',
                default => 'Opção de serviço alterada',
            });
    }

    /** Escolha única (radio): define o preço e a duração do serviço. */
    public const TYPE_CHOICE = 'choice';

    /** Adicional (interruptor): soma-se à variante escolhida. */
    public const TYPE_ADDON = 'addon';

    public function isAddon(): bool
    {
        return $this->type === self::TYPE_ADDON;
    }

    public static function normalizeType(mixed $type): string
    {
        return $type === self::TYPE_ADDON ? self::TYPE_ADDON : self::TYPE_CHOICE;
    }

    protected $fillable = [
        'service_id',
        'name',
        'description',
        'short_description',
        'duration',
        'price',
        'online_price',
        'sort_order',
        'is_baseline',
        'type',
        'archived_at',
    ];

    protected $casts = [
        'service_id' => 'integer',
        'archived_at' => 'datetime',
        'duration' => 'integer',
        'price' => 'decimal:2',
        'online_price' => 'decimal:2',
        'sort_order' => 'integer',
        'is_baseline' => 'boolean',
    ];

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function getFormattedPriceAttribute(): string
    {
        return number_format((float) $this->price, 2, ',', '.').' €';
    }

    public function getFormattedOnlinePriceAttribute(): string
    {
        return number_format((float) $this->online_price, 2, ',', '.').' €';
    }

    public function getFormattedDurationAttribute(): string
    {
        $hours = (int) floor($this->duration / 60);
        $minutes = (int) ($this->duration % 60);

        if ($hours > 0 && $minutes > 0) {
            return $hours.'h '.$minutes.'min';
        }
        if ($hours > 0) {
            return $hours.'h';
        }

        return $minutes.'min';
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** Linhas de marcação (qualquer data ou estado) que usam esta variante. */
    public function eventServiceLines(): HasMany
    {
        return $this->hasMany(CalendarEventService::class, 'service_option_id');
    }

    /** Marcações futuras em aberto com esta variante (mesmo critério do contador do serviço). */
    public function futureActiveMarcacoes(): BelongsToMany
    {
        return Service::applyFutureActiveMarcacaoFilter(
            $this->belongsToMany(CalendarEvent::class, 'calendar_event_services', 'service_option_id', 'calendar_event_id')
        );
    }

    /** Acrescenta `future_marcacoes_count` a cada variante (lista e edição de serviços). */
    public function scopeWithFutureMarcacoesCount(Builder $query): Builder
    {
        return $query->withCount('futureActiveMarcacoes as future_marcacoes_count');
    }
}

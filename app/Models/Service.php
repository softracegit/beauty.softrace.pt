<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Service extends Model
{
    use BelongsToOrganization, LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['category_id', 'name', 'description', 'short_description', 'duration', 'price', 'online_price', 'sort_order', 'hidden_from_booking', 'hidden_from_agenda'])
            ->logOnlyDirty()
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => 'Serviço criado',
                'updated' => 'Serviço atualizado',
                'deleted' => 'Serviço eliminado',
                default => 'Serviço alterado',
            });
    }

    protected $fillable = [
        'organization_id',
        'store_id',
        'category_id',
        'name',
        'description',
        'short_description',
        'duration',
        'price',
        'online_price',
        'sort_order',
        'hidden_from_booking',
        'hidden_from_agenda',
    ];

    protected $casts = [
        'duration' => 'integer',
        'price' => 'decimal:2',
        'online_price' => 'decimal:2',
        'sort_order' => 'integer',
        'hidden_from_booking' => 'boolean',
        'hidden_from_agenda' => 'boolean',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Get the category that owns the service
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function isBookableOnline(): bool
    {
        if ($this->hidden_from_booking) {
            return false;
        }

        $this->loadMissing('category');

        if (! $this->category) {
            return true;
        }

        return ! $this->category->hidden_from_booking;
    }

    public function scopeVisibleInBooking(Builder $query): Builder
    {
        return $query->where('hidden_from_booking', false);
    }

    public function isSelectableInAgenda(): bool
    {
        if ($this->hidden_from_agenda) {
            return false;
        }

        $this->loadMissing('category');

        if (! $this->category) {
            return true;
        }

        return ! $this->category->hidden_from_agenda;
    }

    public function scopeVisibleInAgenda(Builder $query): Builder
    {
        return $query->where('hidden_from_agenda', false)
            ->where(function (Builder $q): void {
                $q->whereDoesntHave('category')
                    ->orWhereHas('category', fn (Builder $cq) => $cq->where('hidden_from_agenda', false));
            });
    }

    /**
     * Serviços «activos» numa loja = associados a pelo menos um agente dessa loja.
     *
     * @param  Builder<Service>  $query
     * @return Builder<Service>
     */
    public function scopeActiveInStore(Builder $query, int $storeId): Builder
    {
        return $query->whereHas('agents', fn (Builder $q) => $q->where('agents.store_id', $storeId));
    }

    /**
     * Get the agents associated with this service
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class);
    }

    /**
     * Agentes activos associados (contagens e avatares nas listas do CRM).
     */
    public function activeAgents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class)
            ->where('agents.status', Agent::STATUS_ACTIVE);
    }

    /**
     * Get the extras that can be added to this service
     */
    public function extras(): BelongsToMany
    {
        return $this->belongsToMany(Extra::class, 'service_extra')
            ->orderBy(
                ExtraCategory::query()
                    ->select('sort_order')
                    ->whereColumn('extra_categories.id', 'extras.extra_category_id')
                    ->limit(1)
            )
            ->orderBy('extras.sort_order')
            ->orderBy('extras.id');
    }

    public function fees(): BelongsToMany
    {
        return $this->belongsToMany(Fee::class, 'service_fee');
    }

    /**
     * Variantes do serviço (ex.: com/sem lavagem). Baseline espelha o serviço pai.
     */
    public function options(): HasMany
    {
        return $this->hasMany(ServiceOption::class)->whereNull('service_options.archived_at')->orderBy('sort_order');
    }

    /**
     * Todas as variantes, incluindo as arquivadas (retiradas do serviço mas ainda presentes em marcações).
     * Usar só onde se trata de marcações que já existem.
     */
    public function allOptions(): HasMany
    {
        return $this->hasMany(ServiceOption::class)->orderBy('sort_order');
    }

    /**
     * Get calendar events that include this service
     */
    public function calendarEvents(): BelongsToMany
    {
        return $this->belongsToMany(CalendarEvent::class, 'calendar_event_services')
            ->withPivot(
                'id',
                'service_option_id',
                'option_name',
                'option_duration',
                'option_price',
                'option_online_price',
                'duration',
                'price',
                'original_price',
                'sort_order',
            )
            ->withTimestamps();
    }

    /**
     * Marcações futuras ainda «abertas» (não terminadas / pagas / canceladas / faltou).
     * Útil para saber quando um serviço oculto no booking já pode ser arquivado.
     */
    public function futureActiveMarcacoes(): BelongsToMany
    {
        return self::applyFutureActiveMarcacaoFilter(
            $this->belongsToMany(CalendarEvent::class, 'calendar_event_services')
        );
    }

    /**
     * Critério de «marcação futura em aberto» (partilhado com {@see ServiceOption::futureActiveMarcacoes}).
     */
    public static function applyFutureActiveMarcacaoFilter(BelongsToMany $relation): BelongsToMany
    {
        $terminal = [
            CalendarEvent::STATUS_TERMINADO,
            CalendarEvent::STATUS_FALTOU,
            CalendarEvent::STATUS_CANCELADO,
            CalendarEvent::STATUS_ANULADO,
            CalendarEvent::STATUS_COMPLETO,
        ];

        return $relation
            ->where('calendar_events.event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('calendar_events.personal_time_type_id')
            ->where('calendar_events.start_at', '>=', now()->utc())
            ->where(function ($q) use ($terminal) {
                $q->whereNull('calendar_events.status')
                    ->orWhereNotIn('calendar_events.status', $terminal);
            });
    }

    /**
     * Get formatted price
     */
    public function getFormattedPriceAttribute(): string
    {
        return number_format($this->price, 2, ',', '.').' €';
    }

    /**
     * Get formatted online price (preço online, habitualmente mais baixo)
     */
    public function getFormattedOnlinePriceAttribute(): ?string
    {
        return $this->online_price ? number_format($this->online_price, 2, ',', '.').' €' : null;
    }

    /**
     * Get formatted duration
     */
    public function getFormattedDurationAttribute(): string
    {
        $hours = floor($this->duration / 60);
        $minutes = $this->duration % 60;

        if ($hours > 0 && $minutes > 0) {
            return $hours.'h '.$minutes.'min';
        } elseif ($hours > 0) {
            return $hours.'h';
        }

        return $minutes.'min';
    }
}

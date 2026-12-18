<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\MarcacaoTerminalReasons;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Motivo de cancelamento ou de falta (Definições › Cancelamentos e faltas), igual para todas as lojas da marca.
 * «Outra razão» não está aqui: é fixa e pede o texto.
 */
class TerminalReason extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'status',
        'name',
        'never_counts_as_incident',
        'is_correction',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'never_counts_as_incident' => 'boolean',
        'is_correction' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function calendarEvents(): HasMany
    {
        return $this->hasMany(CalendarEvent::class);
    }

    /** Só nos cancelamentos: uma falta conta sempre. Uma correção nunca conta. */
    public function waivesIncident(): bool
    {
        return $this->status === CalendarEvent::STATUS_CANCELADO && ($this->never_counts_as_incident || $this->is_correction);
    }

    /**
     * Motivos predefinidos (os que já existiam no código). Só cria quando a organização ainda não tem nenhum.
     */
    public static function ensureDefaultsForOrganization(int $organizationId): void
    {
        if ($organizationId <= 0 || static::query()->where('organization_id', $organizationId)->exists()) {
            return;
        }

        $order = 0;
        foreach ([CalendarEvent::STATUS_CANCELADO => MarcacaoTerminalReasons::CANCELADO, CalendarEvent::STATUS_FALTOU => MarcacaoTerminalReasons::FALTOU] as $status => $names) {
            foreach ($names as $name) {
                if (MarcacaoTerminalReasons::isOutraReason($name)) {
                    continue;
                }
                $correction = $status === CalendarEvent::STATUS_CANCELADO && in_array($name, MarcacaoTerminalReasons::CORRECOES, true);
                static::query()->create([
                    'organization_id' => $organizationId,
                    'status' => $status,
                    'name' => $name,
                    'never_counts_as_incident' => $correction,
                    'is_correction' => $correction,
                    'is_active' => true,
                    'sort_order' => ++$order,
                ]);
            }
        }
    }
}

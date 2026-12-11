<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\Client;
use App\Support\DepositPolicy;
use Carbon\CarbonInterface;

/**
 * O que uma cliente tem de pagar ao marcar (Termos, cláusulas 4 e 5):
 * - pagamento integral antecipado com N faltas / cancelamentos tardios em 12 meses (por defeito 2);
 * - pré-pagamento (escalões) para clientes novas ou com faltas recentes (por defeito 1), ou para todas;
 * - nada para clientes habituais sem faltas, no modo «por regras».
 * As faltas contam por cliente da organização (uma falta numa loja conta nas outras).
 */
class DepositRequirementService
{
    public const LEVEL_NONE = 'none';

    public const LEVEL_DEPOSIT = 'deposit';

    public const LEVEL_FULL = 'full';

    /**
     * @return array{level: string, amount: float, reason: string, incidents: int, is_new: bool}
     */
    public function forClient(?Client $client, int $storeId, string $channel, float $subtotal): array
    {
        $policy = DepositPolicy::forStore($storeId > 0 ? $storeId : null);
        $channelOn = $channel === DepositPolicy::CHANNEL_AGENDA ? $policy['agenda_enabled'] : $policy['booking_enabled'];
        $who = $policy['who_pays'];

        if (! $channelOn || $who === DepositPolicy::WHO_NONE || $subtotal <= 0.00001) {
            return $this->result(self::LEVEL_NONE, 0.0, 'disabled', 0, false);
        }

        $incidents = $client
            ? $this->countIncidents($client, (int) $policy['rules_window_months'], DepositPolicy::incidentsSince($policy, $storeId > 0 ? $storeId : null))
            : 0;
        $isNew = $this->isNewClient($client);

        $fullAfter = (int) $policy['rules_full_after'];
        if ($fullAfter > 0 && $incidents >= $fullAfter) {
            return $this->result(self::LEVEL_FULL, round($subtotal, 2), 'incidents_full', $incidents, $isNew);
        }

        $deposit = (float) DepositPolicy::resolve($storeId, $subtotal, $channel)['amount'];
        $depositLevel = $deposit > 0.00001 ? self::LEVEL_DEPOSIT : self::LEVEL_NONE;

        if ($who === DepositPolicy::WHO_ALL) {
            return $this->result($depositLevel, $deposit, 'all', $incidents, $isNew);
        }

        if ($isNew) {
            return $this->result($depositLevel, $deposit, 'new_client', $incidents, $isNew);
        }
        if ($incidents >= (int) $policy['rules_deposit_after']) {
            return $this->result($depositLevel, $deposit, 'incidents', $incidents, $isNew);
        }

        return $this->result(self::LEVEL_NONE, 0.0, 'regular_client', $incidents, $isNew);
    }

    /**
     * Nova = sem marcações pagas (Completo) nem marcações ainda por realizar na organização.
     * Anuladas, canceladas e faltas não contam aqui (as faltas contam nas regras de faltas).
     */
    public function isNewClient(?Client $client): bool
    {
        if (! $client) {
            return true;
        }

        $active = [
            CalendarEvent::STATUS_AGENDADO,
            CalendarEvent::STATUS_NOTIFICADO,
            CalendarEvent::STATUS_CONFIRMADO,
            CalendarEvent::STATUS_CHEGOU,
            CalendarEvent::STATUS_INICIADO,
        ];

        return ! CalendarEvent::query()
            ->where('client_id', $client->id)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where(function ($q) use ($active): void {
                $q->where('status', CalendarEvent::STATUS_COMPLETO)
                    ->orWhere(function ($q2) use ($active): void {
                        $q2->where('start_at', '>=', now())
                            ->where(function ($q3) use ($active): void {
                                $q3->whereNull('status')->orWhereIn('status', $active);
                            });
                    });
            })
            ->exists();
    }

    /**
     * Faltas e cancelamentos fora do prazo nos últimos N meses (ou desde $since, se indicado), sem os marcados como «não conta».
     * Os atrasos de mais de 20 min entram quando houver hora de chegada registada.
     */
    public function countIncidents(Client $client, int $windowMonths = 12, ?CarbonInterface $since = null): int
    {
        return CalendarEvent::query()
            ->where('client_id', $client->id)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('incident_waived_at')
            // Um cancelamento tardio conta logo, mesmo antes da hora da marcação passar.
            ->where('start_at', '>=', $since ?? now()->subMonths(max(1, $windowMonths)))
            ->where(function ($q): void {
                $q->where('status', CalendarEvent::STATUS_FALTOU)
                    ->orWhere(function ($q2): void {
                        $q2->where('status', CalendarEvent::STATUS_CANCELADO)
                            ->where('avisou_dentro_prazo', false);
                    });
            })
            ->count();
    }

    /**
     * @return array{level: string, amount: float, reason: string, incidents: int, is_new: bool}
     */
    private function result(string $level, float $amount, string $reason, int $incidents, bool $isNew): array
    {
        return [
            'level' => $level,
            'amount' => $level === self::LEVEL_NONE ? 0.0 : round($amount, 2),
            'reason' => $reason,
            'incidents' => $incidents,
            'is_new' => $isNew,
        ];
    }
}

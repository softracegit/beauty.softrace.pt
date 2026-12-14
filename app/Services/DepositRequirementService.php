<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Sale;
use App\Support\ApplicableFees;
use App\Support\DepositPolicy;
use Carbon\CarbonInterface;

/**
 * O que uma cliente tem de pagar ao marcar (Termos, cláusulas 4 e 5):
 * - pagamento integral antecipado com N faltas / cancelamentos tardios em 12 meses (por defeito 2);
 * - pré-pagamento (escalões) para clientes novas ou com faltas recentes (por defeito 1), ou para todas;
 * - nada para clientes habituais sem faltas, no modo «por regras».
 * As faltas contam por cliente da organização (uma falta numa loja conta nas outras).
 * Uma marcação paga na totalidade antecipadamente e concluída («Pago») anula as faltas anteriores (definição da loja, ligada por defeito).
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
            ? $this->countIncidents(
                $client,
                (int) $policy['rules_window_months'],
                DepositPolicy::incidentsSince($policy, $storeId > 0 ? $storeId : null),
                (bool) ($policy['rules_reset_after_full_paid'] ?? true),
            )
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
     * Nova = ainda sem nenhuma marcação concluída (Completo = paga) na organização.
     * Marcações futuras não contam: até à primeira visita, cada marcação nova paga o seu pré-pagamento.
     * Anuladas, canceladas e faltas também não contam aqui (as faltas contam nas regras de faltas).
     */
    public function isNewClient(?Client $client): bool
    {
        if (! $client) {
            return true;
        }

        return ! CalendarEvent::query()
            ->where('client_id', $client->id)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', CalendarEvent::STATUS_COMPLETO)
            ->exists();
    }

    /**
     * Faltas e cancelamentos fora do prazo nos últimos N meses (ou desde $since, se indicado), sem os marcados como «não conta».
     * Os atrasos de mais de 20 min entram quando houver hora de chegada registada.
     */
    public function countIncidents(Client $client, int $windowMonths = 12, ?CarbonInterface $since = null, bool $resetAfterFullPaid = false): int
    {
        $since ??= now()->subMonths(max(1, $windowMonths));
        // Só procura a marcação que anula as faltas quando há faltas (poupa consultas às clientes habituais).
        $resetAt = $resetAfterFullPaid && $this->countIncidents($client, $windowMonths, $since, false) > 0
            ? $this->lastFullPrepaidAttendedStart($client, $since)
            : null;

        return CalendarEvent::query()
            ->where('client_id', $client->id)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('incident_waived_at')
            // Um cancelamento tardio conta logo, mesmo antes da hora da marcação passar.
            ->where('start_at', '>=', $since)
            // Faltas até à marcação paga a 100% e concluída deixam de contar.
            ->when($resetAt !== null, fn ($q) => $q->where('start_at', '>', $resetAt))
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
     * Situação da cliente face às regras de faltas, para a receção (painel da Agenda e ficha da cliente).
     * level: full (paga a totalidade ao marcar), deposit (paga pré-pagamento por faltas), warning (tem faltas
     * mas ainda sem consequência) ou null (sem faltas a contar / regras desligadas).
     *
     * @return array{level: string|null, incidents: int, label: string|null, detail: string|null, expires_on: string|null}
     */
    public function standingForClient(Client $client, int $storeId): array
    {
        $none = ['level' => null, 'incidents' => 0, 'label' => null, 'detail' => null, 'expires_on' => null];
        $policy = DepositPolicy::forStore($storeId > 0 ? $storeId : null);
        if (($policy['who_pays'] ?? null) !== DepositPolicy::WHO_RULES) {
            return $none;
        }

        $since = DepositPolicy::incidentsSince($policy, $storeId > 0 ? $storeId : null);
        if ($this->countIncidents($client, (int) $policy['rules_window_months'], $since, false) === 0) {
            return $none;
        }
        $resetAt = (bool) ($policy['rules_reset_after_full_paid'] ?? true) ? $this->lastFullPrepaidAttendedStart($client, $since) : null;
        $incidentStarts = CalendarEvent::query()
            ->where('client_id', $client->id)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('incident_waived_at')
            ->where('start_at', '>=', $since)
            ->when($resetAt !== null, fn ($q) => $q->where('start_at', '>', $resetAt))
            ->where(function ($q): void {
                $q->where('status', CalendarEvent::STATUS_FALTOU)
                    ->orWhere(function ($q2): void {
                        $q2->where('status', CalendarEvent::STATUS_CANCELADO)
                            ->where('avisou_dentro_prazo', false);
                    });
            })
            ->orderBy('start_at')
            ->pluck('start_at');
        $incidents = $incidentStarts->count();
        if ($incidents === 0) {
            return $none;
        }

        $fullAfter = (int) $policy['rules_full_after'];
        $depositAfter = (int) $policy['rules_deposit_after'];
        $window = max(1, (int) $policy['rules_window_months']);
        $countWord = $incidents === 1 ? '1 falta' : $incidents.' faltas';

        if ($fullAfter > 0 && $incidents >= $fullAfter) {
            $level = 'full';
            $label = 'Paga tudo · '.$countWord;
            $consequence = 'Ao marcar, paga a totalidade antecipadamente.';
        } elseif ($incidents >= $depositAfter) {
            $level = 'deposit';
            $label = 'Pré-pagamento · '.$countWord;
            $consequence = $fullAfter > 0
                ? 'Ao marcar, paga pré-pagamento; com '.$fullAfter.' faltas passa a pagar a totalidade.'
                : 'Ao marcar, paga pré-pagamento.';
        } else {
            $level = 'warning';
            $label = $countWord;
            $consequence = 'Com '.$depositAfter.' faltas passa a pagar pré-pagamento.';
        }

        // A falta mais antiga deixa de contar quando sai da janela de N meses.
        $tz = \App\Support\StoreBusinessTime::timezoneForStore($storeId);
        $oldest = \Carbon\Carbon::parse((string) $incidentStarts->first())->addMonths($window)->timezone($tz);
        $expiresOn = $oldest->format('d/m/Y');

        return [
            'level' => $level,
            'incidents' => $incidents,
            'label' => $label,
            'detail' => $countWord.' nos últimos '.$window.' meses (faltas e cancelamentos fora do prazo). '
                .$consequence.' A falta mais antiga deixa de contar a '.$expiresOn.'.',
            'expires_on' => $expiresOn,
        ];
    }

    /**
     * Início da marcação mais recente (desde $since) paga na totalidade antes da caixa (pré-pagamento no booking ou
     * na receção), concluída («Pago») e já começada: a cliente compareceu e pagou tudo antecipadamente. Null se não houver.
     */
    public function lastFullPrepaidAttendedStart(Client $client, CarbonInterface $since): ?CarbonInterface
    {
        $candidates = CalendarEvent::query()
            ->where('client_id', $client->id)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', CalendarEvent::STATUS_COMPLETO)
            ->where('start_at', '>=', $since)
            // Só depois de a marcação começar: concluída antes da hora não prova que a cliente compareceu.
            ->where('start_at', '<=', now())
            ->with('eventServiceItems.extras.extra')
            ->orderByDesc('start_at')
            ->limit(20)
            ->get();

        foreach ($candidates as $event) {
            if ($this->isFullPrepaidAttended($event)) {
                return $event->start_at;
            }
        }

        return null;
    }

    /**
     * Marcação concluída e paga na totalidade antes da caixa (pré-pagamento no booking ou na receção), sem fatura
     * final da caixa: é a que anula as faltas anteriores. Não verifica a data (quem chama filtra «já começada»).
     */
    public function isFullPrepaidAttended(CalendarEvent $event): bool
    {
        if ($event->status !== CalendarEvent::STATUS_COMPLETO) {
            return false;
        }
        if (ApplicableFees::hasActiveCaixaLiquidacaoSaleForEvent((int) $event->id)) {
            return false;
        }
        $prepaid = Sale::query()
            ->where('calendar_event_id', $event->id)
            ->where('scope', Sale::SCOPE_BOOKING_RESERVA)
            ->where('status', '!=', Sale::STATUS_ANULADO)
            ->exists()
            || Booking::query()
                ->where('calendar_event_id', $event->id)
                ->where('payment_status', Booking::PAYMENT_PAID)
                ->exists();
        if (! $prepaid) {
            return false;
        }
        $subtotal = ApplicableFees::servicesExtrasSubtotalFromEventItems($event->eventServiceItems);

        return $subtotal > 0.00001 && ApplicableFees::amountDueCashFromEventId((int) $event->id, $subtotal) <= 0.00001;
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

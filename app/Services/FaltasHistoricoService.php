<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Sale;
use App\Support\DepositPolicy;
use App\Support\StoreBusinessTime;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Histórico das regras de faltas por cliente: reconstrói, a partir das marcações, quando a cliente passou a pagar
 * pré-pagamento ou a totalidade, e quando voltou ao normal (falta que saiu da janela de N meses, ou marcação
 * paga a 100% e concluída que anulou as faltas). Usa as regras atuais da loja (as regras não têm histórico).
 *
 * A situação «agora» é a mesma de {@see DepositRequirementService::standingForClient()}.
 */
class FaltasHistoricoService
{
    public const LEVEL_NONE = 'none';

    public const LEVEL_WARNING = 'warning';

    public const LEVEL_DEPOSIT = 'deposit';

    public const LEVEL_FULL = 'full';

    private const RANK = [self::LEVEL_NONE => 0, self::LEVEL_WARNING => 1, self::LEVEL_DEPOSIT => 2, self::LEVEL_FULL => 3];

    /** Meses de histórico mostrados (no mínimo; com janelas maiores, o dobro da janela). */
    public const HISTORY_MONTHS = 24;

    public function __construct(private DepositRequirementService $deposits) {}

    public static function levelLabel(string $level): string
    {
        return match ($level) {
            self::LEVEL_FULL => 'Paga tudo',
            self::LEVEL_DEPOSIT => 'Pré-pagamento',
            self::LEVEL_WARNING => 'Com faltas',
            default => 'Normal',
        };
    }

    /** @return array<string, mixed> */
    public function policy(int $storeId): array
    {
        return DepositPolicy::forStore($storeId > 0 ? $storeId : null);
    }

    public function rulesActive(array $policy): bool
    {
        return ($policy['who_pays'] ?? null) === DepositPolicy::WHO_RULES;
    }

    public function historyStart(array $policy): CarbonInterface
    {
        $window = max(1, (int) $policy['rules_window_months']);

        return now()->subMonths(max(self::HISTORY_MONTHS, $window * 2));
    }

    /**
     * Clientes da organização com faltas no período do histórico, já com a situação atual e a pior por que passaram.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function clientsWithIncidents(int $organizationId, int $storeId): Collection
    {
        $policy = $this->policy($storeId);
        $from = $this->historyStart($policy);
        $clientIds = Client::query()->forOrganization($organizationId)->select('id');

        $incidents = $this->incidentQuery($from)->whereIn('client_id', $clientIds)->get();
        if ($incidents->isEmpty()) {
            return collect();
        }
        $byClient = $incidents->groupBy('client_id');
        $resets = $this->resetStarts($byClient->keys()->all(), $from, $policy);
        $clients = Client::query()->whereIn('id', $byClient->keys())->get(['id', 'name', 'phone', 'email'])->keyBy('id');

        return $byClient->map(function (Collection $rows, $clientId) use ($policy, $resets, $clients, $storeId) {
            $client = $clients->get((int) $clientId);
            if (! $client) {
                return null;
            }
            $sim = $this->simulate($rows, $resets[(int) $clientId] ?? [], $policy, $storeId);

            return ['client' => $client] + $sim;
        })->filter()->values();
    }

    /**
     * Histórico completo de uma cliente (para o modal): situação atual, o que o booking lhe pede hoje e a linha do tempo.
     *
     * @return array<string, mixed>
     */
    public function forClient(Client $client, int $storeId): array
    {
        $policy = $this->policy($storeId);
        $from = $this->historyStart($policy);
        $incidents = $this->incidentQuery($from)->where('client_id', $client->id)->with(['store:id,name', 'incidentWaivedBy:id,name', 'eventServiceItems.service:id,name'])->get();
        $resets = $this->resetStarts([(int) $client->id], $from, $policy, withEvents: true)[(int) $client->id] ?? [];
        $sim = $this->simulate($incidents, $resets, $policy, $storeId);

        $requirement = $this->deposits->forClient($client, $storeId, DepositPolicy::CHANNEL_BOOKING, 1.0);

        return $sim + [
            'client' => $client,
            'policy' => $policy,
            'rules_active' => $this->rulesActive($policy),
            'history_from' => $from,
            'standing' => $this->deposits->standingForClient($client, $storeId),
            'booking_now' => $requirement,
            'bookings' => $this->onlineBookings($client, $from),
            'tz' => StoreBusinessTime::timezoneForStore($storeId),
        ];
    }

    /** Faltas e cancelamentos fora do prazo (incluindo os anulados pela receção, que aparecem como «não conta»). */
    private function incidentQuery(CarbonInterface $from)
    {
        return CalendarEvent::query()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('start_at', '>=', $from)
            ->where(function ($q): void {
                $q->where('status', CalendarEvent::STATUS_FALTOU)
                    ->orWhere(function ($q2): void {
                        $q2->where('status', CalendarEvent::STATUS_CANCELADO)
                            ->where('avisou_dentro_prazo', false);
                    });
            })
            ->orderBy('start_at');
    }

    /**
     * Marcações pagas a 100% antecipadamente, concluídas e já começadas (anulam as faltas anteriores), por cliente.
     *
     * @param  list<int>  $clientIds
     * @return array<int, list<array{at: CarbonInterface, event: CalendarEvent|null}>>
     */
    private function resetStarts(array $clientIds, CarbonInterface $from, array $policy, bool $withEvents = false): array
    {
        if ($clientIds === [] || ! (bool) ($policy['rules_reset_after_full_paid'] ?? true)) {
            return [];
        }

        $candidates = CalendarEvent::query()
            ->whereIn('client_id', $clientIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', CalendarEvent::STATUS_COMPLETO)
            ->where('start_at', '>=', $from)
            ->where('start_at', '<=', now())
            ->where(function ($q): void {
                $q->whereExists(function ($s): void {
                    $s->selectRaw('1')->from('sales')
                        ->whereColumn('sales.calendar_event_id', 'calendar_events.id')
                        ->where('sales.scope', Sale::SCOPE_BOOKING_RESERVA)
                        ->where('sales.status', '!=', Sale::STATUS_ANULADO);
                })->orWhereExists(function ($s): void {
                    $s->selectRaw('1')->from('bookings')
                        ->whereColumn('bookings.calendar_event_id', 'calendar_events.id')
                        ->where('bookings.payment_status', Booking::PAYMENT_PAID);
                });
            })
            ->with($withEvents ? ['eventServiceItems.extras.extra', 'eventServiceItems.service:id,name', 'store:id,name'] : ['eventServiceItems.extras.extra'])
            ->orderBy('start_at')
            ->get();

        $out = [];
        foreach ($candidates as $event) {
            if ($this->deposits->isFullPrepaidAttended($event)) {
                $out[(int) $event->client_id][] = ['at' => $event->start_at, 'event' => $withEvents ? $event : null];
            }
        }

        return $out;
    }

    /**
     * Reconstrói a situação ao longo do tempo. Cada falta conta a partir da marcação (um cancelamento fora do
     * prazo conta logo, mesmo antes da hora) e deixa de contar ao fim de N meses ou quando uma marcação paga a 100%
     * e concluída começa depois dela. As faltas antes da data «contar a partir de» e as anuladas não contam.
     *
     * @param  Collection<int, CalendarEvent>  $incidents
     * @param  list<array{at: CarbonInterface, event: CalendarEvent|null}>  $resets
     * @return array<string, mixed>
     */
    private function simulate(Collection $incidents, array $resets, array $policy, int $storeId): array
    {
        $window = max(1, (int) $policy['rules_window_months']);
        $depositAfter = max(1, (int) $policy['rules_deposit_after']);
        $fullAfter = (int) $policy['rules_full_after'];
        $countFrom = $this->countFrom($policy, $storeId);
        $now = now();

        $levelFor = function (int $n) use ($depositAfter, $fullAfter): string {
            if ($n <= 0) {
                return self::LEVEL_NONE;
            }
            if ($fullAfter > 0 && $n >= $fullAfter) {
                return self::LEVEL_FULL;
            }

            return $n >= $depositAfter ? self::LEVEL_DEPOSIT : self::LEVEL_WARNING;
        };

        // Pontos no tempo: faltas (entram), saídas da janela e marcações que anulam.
        $points = [];
        $counted = [];
        foreach ($incidents as $e) {
            $start = Carbon::instance($e->start_at);
            if ($e->incident_waived_at !== null) {
                $points[] = ['at' => $start, 'order' => 0, 'kind' => 'waived', 'event' => $e];

                continue;
            }
            if ($countFrom !== null && $start->lt($countFrom)) {
                $points[] = ['at' => $start, 'order' => 0, 'kind' => 'before_count', 'event' => $e];

                continue;
            }
            // Cancelamento fora do prazo de uma marcação futura: já conta hoje.
            $effective = $start->gt($now) ? $now->copy() : $start;
            $counted[(int) $e->id] = $start;
            $points[] = ['at' => $effective, 'order' => 1, 'kind' => 'incident', 'event' => $e];
            $expires = $start->copy()->addMonths($window);
            if ($expires->lte($now)) {
                $points[] = ['at' => $expires, 'order' => 2, 'kind' => 'expired', 'event' => $e];
            }
        }
        foreach ($resets as $r) {
            $points[] = ['at' => Carbon::instance($r['at']), 'order' => 3, 'kind' => 'reset', 'event' => $r['event']];
        }
        usort($points, fn ($a, $b) => [$a['at']->getTimestamp(), $a['order']] <=> [$b['at']->getTimestamp(), $b['order']]);

        $active = []; // id => start
        $level = self::LEVEL_NONE;
        $maxLevel = self::LEVEL_NONE;
        $levelSince = null;
        $exitedAt = null;
        $exitReason = null;
        $entries = [];

        foreach ($points as $p) {
            $e = $p['event'];
            $before = $level;
            $cleared = 0;
            switch ($p['kind']) {
                case 'incident':
                    $active[(int) $e->id] = $counted[(int) $e->id];
                    break;
                case 'expired':
                    if (! isset($active[(int) $e->id])) {
                        continue 2; // já tinha sido anulada por uma marcação paga a 100%
                    }
                    unset($active[(int) $e->id]);
                    break;
                case 'reset':
                    foreach ($active as $id => $start) {
                        if ($start->lte($p['at'])) {
                            unset($active[$id]);
                            $cleared++;
                        }
                    }
                    if ($cleared === 0) {
                        continue 2; // sem faltas a anular: não é um acontecimento das regras
                    }
                    break;
            }
            $level = $levelFor(count($active));
            if ($level !== $before) {
                $levelSince = $p['at'];
                if (self::RANK[$level] > self::RANK[$maxLevel]) {
                    $maxLevel = $level;
                }
                if (self::RANK[$level] < self::RANK[self::LEVEL_DEPOSIT] && self::RANK[$before] >= self::RANK[self::LEVEL_DEPOSIT]) {
                    $exitedAt = $p['at'];
                    $exitReason = $p['kind'];
                }
            }
            $entries[] = [
                'at' => $p['at'],
                'kind' => $p['kind'],
                'event' => $e,
                'counted' => count($active),
                'cleared' => $cleared,
                'level_before' => $before,
                'level_after' => $level,
            ];
        }

        $oldest = null;
        foreach ($active as $start) {
            if ($oldest === null || $start->lt($oldest)) {
                $oldest = $start;
            }
        }
        $nextExpiry = $oldest?->copy()->addMonths($window);

        return [
            'level' => $level,
            'max_level' => $maxLevel,
            'counted' => count($active),
            'level_since' => $level !== self::LEVEL_NONE ? $levelSince : null,
            'exited_at' => $exitedAt,
            'exit_reason' => $exitReason,
            'next_expiry' => $nextExpiry,
            'last_incident_at' => $incidents->isNotEmpty() ? $incidents->max('start_at') : null,
            'entries' => $entries,
        ];
    }

    private function countFrom(array $policy, int $storeId): ?CarbonInterface
    {
        $from = $policy['rules_count_from'] ?? null;
        if (! is_string($from) || $from === '') {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $from, StoreBusinessTime::timezoneForStore($storeId))->startOfDay()->utc();
    }

    /** Marcações online pagas (o que o booking cobrou), para se ver o efeito das regras. */
    private function onlineBookings(Client $client, CarbonInterface $from): Collection
    {
        return Booking::query()
            ->where('client_id', $client->id)
            ->where('payment_status', Booking::PAYMENT_PAID)
            ->where('created_at', '>=', $from)
            ->with('calendarEvent:id,start_at,status,store_id')
            ->orderBy('created_at')
            ->get(['id', 'calendar_event_id', 'total_price', 'paid_amount', 'wallet_applied_cents', 'deposit_percent_used', 'created_at']);
    }
}

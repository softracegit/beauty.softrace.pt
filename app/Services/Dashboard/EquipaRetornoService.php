<?php

namespace App\Services\Dashboard;

use App\Models\CalendarEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Dashboard → Equipa → "Retorno dos clientes novos": das clientes novas de cada técnica, quantas voltaram.
 *
 * - Nova = a 1.ª marcação válida de sempre (sem canceladas, anuladas nem faltas) foi no período e já aconteceu.
 *   Conta para a técnica dessa 1.ª marcação.
 * - Voltou = tem outra marcação válida noutro dia até RETURN_DAYS depois da 1.ª (já feita ou já marcada).
 * - Mesma técnica = essa marcação seguinte é com a mesma técnica.
 * - A aguardar = ainda não passaram RETURN_DAYS e não voltou: fica fora da taxa (ainda pode voltar).
 * - Taxa = voltaram ÷ (novas − a aguardar).
 */
final class EquipaRetornoService
{
    public const RETURN_DAYS = 60;

    private const EXCLUDED = [
        CalendarEvent::STATUS_CANCELADO,
        CalendarEvent::STATUS_ANULADO,
        CalendarEvent::STATUS_FALTOU,
    ];

    /**
     * @param  list<int>  $storeIds
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function build(array $storeIds, array $period, Carbon $now): array
    {
        $empty = ['rows' => [], 'total' => $this->finish(['novas' => 0, 'voltaram' => 0, 'mesma' => 0, 'aguardar' => 0])];
        if ($storeIds === []) {
            return $empty;
        }

        $start = $period['start']->copy()->startOfDay();
        $end = $period['end']->copy()->endOfDay();
        [$first, $next] = $this->firstAndNext($storeIds, $end, $now);

        $byUser = [];
        foreach ($this->records($first, $next, $start, $end, $now) as $r) {
            $key = $r['user'];
            $byUser[$key] ??= ['novas' => 0, 'voltaram' => 0, 'mesma' => 0, 'aguardar' => 0];
            $byUser[$key]['novas']++;
            if ($r['estado'] === 'voltou') {
                $byUser[$key]['voltaram']++;
                if ($r['mesma']) {
                    $byUser[$key]['mesma']++;
                }
            } elseif ($r['estado'] === 'aguardar') {
                $byUser[$key]['aguardar']++;
            }
        }

        $names = User::query()->whereIn('id', array_filter(array_keys($byUser)))->pluck('name', 'id');
        $rows = [];
        $sum = ['novas' => 0, 'voltaram' => 0, 'mesma' => 0, 'aguardar' => 0];
        foreach ($byUser as $userId => $c) {
            foreach ($sum as $k => $_) {
                $sum[$k] += $c[$k];
            }
            $rows[] = array_merge(['user_id' => $userId ?: null, 'nome' => $userId ? (string) ($names[$userId] ?? '—') : 'Sem técnica'], $this->finish($c));
        }
        usort($rows, fn ($a, $b) => [$b['novas'], $a['nome']] <=> [$a['novas'], $b['nome']]);

        return ['rows' => $rows, 'total' => $this->finish($sum)];
    }

    /**
     * Detalhe por cliente (offcanvas do dashboard Equipa): clientes novas de uma técnica (0 = sem técnica, null = todas).
     * $estado: null = todas; "voltou" | "aguardar" | "nao_voltou".
     *
     * @param  list<int>  $storeIds
     * @return list<array{client: int, user: int, first: Carbon, estado: string, next: ?Carbon, mesma: bool, deadline: Carbon}>
     */
    public function clients(array $storeIds, array $period, Carbon $now, ?int $userKey = null, ?string $estado = null): array
    {
        if ($storeIds === []) {
            return [];
        }
        $start = $period['start']->copy()->startOfDay();
        $end = $period['end']->copy()->endOfDay();
        [$first, $next] = $this->firstAndNext($storeIds, $end, $now);

        return array_values(array_filter(
            $this->records($first, $next, $start, $end, $now),
            fn (array $r) => ($userKey === null || $r['user'] === $userKey) && ($estado === null || $r['estado'] === $estado),
        ));
    }

    /** @return array{0: array<int, array{at: Carbon, user: ?int}>, 1: array<int, array{at: Carbon, user: ?int}>} */
    private function firstAndNext(array $storeIds, Carbon $end, Carbon $now): array
    {
        $tz = $now->getTimezone();
        $limit = $end->copy()->addDays(self::RETURN_DAYS + 1);

        // 1.ª visita de cada cliente e a marcação seguinte (noutro dia). Basta ler até ao fim da janela de retorno.
        $first = [];
        $next = [];
        CalendarEvent::query()
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->whereNotNull('client_id')
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::EXCLUDED))
            ->where('start_at', '<=', $limit->copy()->utc()->format('Y-m-d H:i:s'))
            ->orderBy('start_at')
            ->toBase()
            ->select(['client_id', 'user_id', 'start_at'])
            ->lazy(2000)
            ->each(function (object $r) use (&$first, &$next, $tz): void {
                $client = (int) $r->client_id;
                $at = Carbon::parse($r->start_at, 'UTC')->setTimezone($tz);
                $user = $r->user_id !== null ? (int) $r->user_id : null;
                if (! isset($first[$client])) {
                    $first[$client] = ['at' => $at, 'user' => $user];

                    return;
                }
                if (! isset($next[$client]) && ! $at->isSameDay($first[$client]['at'])) {
                    $next[$client] = ['at' => $at, 'user' => $user];
                }
            });


        return [$first, $next];
    }

    /** @return list<array{client: int, user: int, first: Carbon, estado: string, next: ?Carbon, mesma: bool, deadline: Carbon}> */
    private function records(array $first, array $next, Carbon $start, Carbon $end, Carbon $now): array
    {
        $out = [];
        foreach ($first as $client => $f) {
            if ($f['at']->lt($start) || $f['at']->gt($end) || $f['at']->gte($now)) {
                continue;
            }
            $deadline = $f['at']->copy()->startOfDay()->addDays(self::RETURN_DAYS)->endOfDay();
            $n = $next[$client] ?? null;
            $voltou = $n !== null && $n['at']->lte($deadline);
            $out[] = [
                'client' => (int) $client,
                'user' => $f['user'] ?? 0,
                'first' => $f['at'],
                'estado' => $voltou ? 'voltou' : ($now->lt($deadline) ? 'aguardar' : 'nao_voltou'),
                'next' => $voltou ? $n['at'] : null,
                'mesma' => $voltou && $n['user'] !== null && $n['user'] === $f['user'],
                'deadline' => $deadline,
            ];
        }

        return $out;
    }

    /** @param  array{novas: int, voltaram: int, mesma: int, aguardar: int}  $c */
    private function finish(array $c): array
    {
        $base = $c['novas'] - $c['aguardar'];

        return $c + [
            'avaliadas' => $base,
            'taxa' => $base > 0 ? (int) round($c['voltaram'] / $base * 100) : null,
            'pct_mesma' => $c['voltaram'] > 0 ? (int) round($c['mesma'] / $c['voltaram'] * 100) : null,
        ];
    }
}

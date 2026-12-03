<?php

namespace App\Services\Dashboard;

use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Store;
use App\Support\MarcacaoMoneyBatch;
use App\Support\PhoneDisplay;
use App\Support\StoreBusinessTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Resumo (admin) e página inicial da receção → "Para fazer hoje": o que se resolve em poucos minutos.
 *
 * - Confirmar: marcações de amanhã ainda por confirmar (agendado / notificado / sem estado).
 * - Por pagar: marcações dos últimos 30 dias que já aconteceram e têm valor em falta
 *   (mesma conta do "Pendentes" do Financeiro: MarcacaoMoneyBatch::amountDue).
 * - Aniversários: clientes com marcação nestas lojas nos últimos 12 meses que fazem anos nos próximos 7 dias.
 *
 * NÃO USADO de momento: retirado das páginas em dez. 2026 (ideia guardada para o futuro).
 * Para voltar a ligar: DashboardController::resumo (admin e ramo isRececao) + partial dashboard.partials.para-fazer-hoje.
 */
final class ParaFazerHojeService
{
    public const LIST_LIMIT = 8;

    public const UNPAID_DAYS = 30;

    public const BIRTHDAY_DAYS = 7;

    private const EXCLUDED = [
        CalendarEvent::STATUS_CANCELADO,
        CalendarEvent::STATUS_ANULADO,
        CalendarEvent::STATUS_FALTOU,
    ];

    /**
     * @param  list<int>  $storeIds
     * @return array{confirmar: array{total: int, rows: Collection}, por_pagar: array{total: int, valor: float, rows: Collection}, aniversarios: array{total: int, rows: Collection}, amanha: Carbon}
     */
    public function build(array $storeIds, int $organizationId, Carbon $now): array
    {
        $stores = Store::query()->whereIn('id', $storeIds)->get(['id', 'name', 'slug'])->keyBy('id');

        return [
            'confirmar' => $this->toConfirm($storeIds, $now, $stores),
            'por_pagar' => $this->unpaid($storeIds, $now),
            'aniversarios' => $this->birthdays($storeIds, $organizationId, $now, $stores),
            'amanha' => $now->copy()->addDay()->startOfDay(),
        ];
    }

    private function toConfirm(array $storeIds, Carbon $now, Collection $stores): array
    {
        $tz = $now->getTimezone();
        $day = $now->copy()->addDay();
        $query = $this->marcacoes($storeIds)
            ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', [CalendarEvent::STATUS_AGENDADO, CalendarEvent::STATUS_NOTIFICADO]))
            ->whereBetween('start_at', [$this->utc($day->copy()->startOfDay()), $this->utc($day->copy()->endOfDay())]);

        $total = (clone $query)->count();
        $rows = $query->with(['client:id,name,phone', 'user:id,name'])
            ->orderBy('start_at')
            ->limit(self::LIST_LIMIT)
            ->get(['id', 'store_id', 'client_id', 'user_id', 'start_at', 'status'])
            ->map(function (CalendarEvent $e) use ($tz, $stores) {
                $start = $e->start_at->copy()->setTimezone($tz);
                $store = $stores->get($e->store_id);
                $name = (string) ($e->client?->name ?? '');

                return (object) [
                    'id' => (int) $e->id,
                    'hora' => $start->format('H:i'),
                    'client_id' => $e->client_id,
                    'cliente' => $name !== '' ? $name : 'Sem cliente',
                    'tecnica' => $e->user?->name,
                    'estado' => CalendarEvent::statuses()[$e->status ?? CalendarEvent::STATUS_AGENDADO] ?? 'Agendado',
                    'tel_href' => $this->telHref($e->client),
                    'whatsapp_url' => $this->whatsapp($e->client, $this->firstName($name).' Aqui é da '.($store?->name ?? 'loja')
                        .'. Lembramos a sua marcação de amanhã às '.$start->format('H:i').'. Pode confirmar, por favor?'),
                ];
            });

        return ['total' => $total, 'rows' => $rows];
    }

    private function unpaid(array $storeIds, Carbon $now): array
    {
        $tz = $now->getTimezone();
        $events = $this->marcacoes($storeIds)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::EXCLUDED))
            ->where('start_at', '>=', $this->utc($now->copy()->subDays(self::UNPAID_DAYS)->startOfDay()))
            ->where('start_at', '<', $this->utc($now))
            ->with(['eventServiceItems.extras.extra', 'client:id,name', 'user:id,name'])
            ->get();

        $out = collect();
        foreach ($events->groupBy('store_id') as $storeId => $storeEvents) {
            $batch = new MarcacaoMoneyBatch($storeEvents->pluck('id')->map(fn ($id) => (int) $id)->all(), (int) $storeId);
            foreach ($storeEvents as $e) {
                $subtotal = max(0.0, $batch->chargeSubtotal($e, $e->eventServiceItems ?? collect()));
                $due = max(0.0, $batch->amountDue((int) $e->id, $subtotal));
                if ($due <= 0.009) {
                    continue;
                }
                $start = $e->start_at->copy()->setTimezone($tz);
                $out->push((object) [
                    'id' => (int) $e->id,
                    'start' => $start,
                    'quando' => $start->isSameDay($now) ? 'Hoje '.$start->format('H:i') : $start->format('d/m H:i'),
                    'client_id' => $e->client_id,
                    'cliente' => (string) ($e->client?->name ?: 'Sem cliente'),
                    'tecnica' => $e->user?->name,
                    'valor' => round($due, 2),
                ]);
            }
        }
        $out = $out->sortByDesc('start')->values();

        return ['total' => $out->count(), 'valor' => round((float) $out->sum('valor'), 2), 'rows' => $out->take(self::LIST_LIMIT)->values()];
    }

    private function birthdays(array $storeIds, int $organizationId, Carbon $now, Collection $stores): array
    {
        if ($storeIds === []) {
            return ['total' => 0, 'rows' => collect()];
        }
        $today = $now->copy()->startOfDay();

        // Clientes desta(s) loja(s): com marcação válida nos últimos 12 meses.
        $recent = $this->marcacoes($storeIds)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::EXCLUDED))
            ->whereNotNull('client_id')
            ->where('start_at', '>=', $this->utc($today->copy()->subYear()))
            ->groupBy('client_id')
            ->selectRaw('client_id, MAX(store_id) as store_id')
            ->toBase()
            ->get()
            ->pluck('store_id', 'client_id');

        $rows = collect();
        foreach ($recent->keys()->chunk(900) as $chunk) {
            Client::query()->forOrganization($organizationId)
                ->whereIn('id', $chunk->all())
                ->whereNotNull('birth_date')
                ->get(['id', 'name', 'phone', 'birth_date'])
                ->each(function (Client $c) use ($today, $rows, $recent, $stores): void {
                    $next = $this->nextBirthday($c->birth_date, $today);
                    $days = (int) round($today->diffInDays($next));
                    if ($days >= self::BIRTHDAY_DAYS) {
                        return;
                    }
                    $store = $stores->get((int) ($recent[$c->id] ?? 0));
                    $rows->push((object) [
                        'client_id' => (int) $c->id,
                        'cliente' => (string) $c->name,
                        'dias' => $days,
                        'quando' => match ($days) {
                            0 => 'Hoje',
                            1 => 'Amanhã',
                            default => mb_convert_case($next->copy()->locale('pt_PT')->translatedFormat('D'), MB_CASE_TITLE, 'UTF-8').' '.$next->format('d/m'),
                        },
                        'tel_href' => $this->telHref($c),
                        'whatsapp_url' => $this->whatsapp($c, $this->firstName((string) $c->name).' A equipa da '.($store?->name ?? 'loja')
                            .' deseja-lhe um feliz aniversário! 🎉'),
                    ]);
                });
        }
        $rows = $rows->sortBy([fn ($a, $b) => $a->dias <=> $b->dias, fn ($a, $b) => strcmp($a->cliente, $b->cliente)])->values();

        return ['total' => $rows->count(), 'rows' => $rows->take(self::LIST_LIMIT)->values()];
    }

    /** Próximo aniversário a partir de hoje (29/02 → 28/02 nos anos comuns). */
    private function nextBirthday(\DateTimeInterface $birth, Carbon $today): Carbon
    {
        $b = Carbon::instance($birth);
        $make = function (int $year) use ($b, $today): Carbon {
            $day = $b->month === 2 && $b->day === 29 && ! Carbon::create($year)->isLeapYear() ? 28 : $b->day;

            return Carbon::create($year, $b->month, $day, 0, 0, 0, $today->getTimezone());
        };
        $next = $make($today->year);

        return $next->lt($today) ? $make($today->year + 1) : $next;
    }

    private function marcacoes(array $storeIds)
    {
        return CalendarEvent::query()
            ->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id');
    }

    private function firstName(string $name): string
    {
        $first = trim(explode(' ', trim($name))[0] ?? '');

        return $first !== '' ? 'Olá '.$first.'!' : 'Olá!';
    }

    private function telHref(?Client $client): ?string
    {
        $phone = trim((string) ($client?->phone ?? ''));

        return $phone !== '' ? PhoneDisplay::telHref($phone) : null;
    }

    private function whatsapp(?Client $client, string $message): ?string
    {
        $e164 = PhoneDisplay::toE164($client?->phone);

        return $e164 !== null ? 'https://wa.me/'.ltrim($e164, '+').'?text='.rawurlencode($message) : null;
    }

    private function utc(Carbon $local): string
    {
        return StoreBusinessTime::toUtcInstant($local)->format('Y-m-d H:i:s');
    }
}

<?php

namespace App\Services\Dashboard;

use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Store;
use App\Support\BookingPublicUrl;
use App\Support\MarcacoesReportEstadoFilter;
use App\Support\PhoneDisplay;
use App\Support\StoreBusinessTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Dashboard → Clientes → "Clientes a recuperar" (situação de hoje, não depende do período escolhido).
 *
 * - Em risco: ≥ 3 visitas; intervalo habitual = mediana dos dias entre visitas (dias diferentes);
 *   sem nada marcado e já passaram ≥ 1,5 × o intervalo (mín. 14 dias) desde a última visita,
 *   até 12 meses (depois disso conta como perdido e sai da lista).
 * - Sem próxima marcação: última visita nos últimos 60 dias e nada marcado para a frente.
 * Visita = marcação passada sem ser cancelada, anulada ou falta. "Marcado" = marcação futura válida.
 * Quem foi contactado depois da última visita (client_contacts) sai das listas durante 14 dias.
 */
final class ClientesRetencaoService
{
    public const LIST_EM_RISCO = 'em_risco';

    public const LIST_SEM_PROXIMA = 'sem_proxima';

    public const LISTS = [self::LIST_EM_RISCO, self::LIST_SEM_PROXIMA];

    public const MIN_VISITS = 3;

    public const RISK_FACTOR = 1.5;

    /** Limiar mínimo de "em risco" (evita alertas com intervalos muito curtos, ex.: tratamentos seguidos). */
    public const MIN_RISK_DAYS = 14;

    /** Mais do que isto sem vir = perdido (fora da lista). */
    public const LOST_AFTER_DAYS = 365;

    public const RECENT_DAYS = 60;

    /** Dias em que um cliente contactado fica fora das listas. */
    public const CONTACT_SNOOZE_DAYS = 14;

    private const EXCLUDED = [
        CalendarEvent::STATUS_CANCELADO,
        CalendarEvent::STATUS_ANULADO,
        CalendarEvent::STATUS_FALTOU,
    ];

    /**
     * @param  list<int>  $storeIds
     * @return array{em_risco: Collection<int, object>, sem_proxima: Collection<int, object>, contactados: array{em_risco: int, sem_proxima: int}}
     */
    public function build(array $storeIds, int $organizationId, Carbon $now, bool $includeContacted = false): array
    {
        $empty = ['em_risco' => collect(), 'sem_proxima' => collect(), 'contactados' => ['em_risco' => 0, 'sem_proxima' => 0]];
        if ($storeIds === []) {
            return $empty;
        }

        $tz = $now->getTimezone();
        $today = $now->copy()->startOfDay();
        $nowUtc = StoreBusinessTime::toUtcInstant($now)->format('Y-m-d H:i:s');
        $valid = fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::EXCLUDED);

        $base = fn () => CalendarEvent::query()
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->whereNotNull('client_id')
            ->where($valid);

        $withFuture = $base()->where('start_at', '>=', $nowUtc)->distinct()->pluck('client_id')
            ->map(fn ($id) => (int) $id)->flip();

        // Visitas passadas, por cliente: dias diferentes (no fuso da loja) e a última marcação.
        /** @var array<int, array{days: array<string, true>, last_at: Carbon, last_event: int, last_store: int}> $byClient */
        $byClient = [];
        $base()->where('start_at', '<', $nowUtc)
            ->orderBy('start_at')
            ->toBase()
            ->select(['id', 'client_id', 'store_id', 'start_at'])
            ->lazy(2000)
            ->each(function (object $r) use (&$byClient, $tz, $withFuture): void {
                $client = (int) $r->client_id;
                if (isset($withFuture[$client])) {
                    return;
                }
                $at = Carbon::parse($r->start_at, 'UTC')->setTimezone($tz);
                $byClient[$client]['days'][$at->toDateString()] = true;
                $byClient[$client]['last_at'] = $at;
                $byClient[$client]['last_event'] = (int) $r->id;
                $byClient[$client]['last_store'] = (int) $r->store_id;
            });

        $risk = [];
        $recent = [];
        foreach ($byClient as $client => $info) {
            $lastDay = $info['last_at']->copy()->startOfDay();
            $since = (int) round($lastDay->diffInDays($today)); // round: mudança de hora
            $days = array_keys($info['days']);
            $visits = count($days);
            $median = $visits >= self::MIN_VISITS ? $this->medianGap($days) : null;

            $row = (object) [
                'client_id' => $client,
                'last_at' => $info['last_at'],
                'last_event_id' => $info['last_event'],
                'last_store_id' => $info['last_store'],
                'days_since' => $since,
                'visits' => $visits,
                'median' => $median,
                'threshold' => $median !== null ? max(self::MIN_RISK_DAYS, (int) ceil($median * self::RISK_FACTOR)) : null,
            ];
            $row->em_risco = $row->threshold !== null && $since >= $row->threshold && $since <= self::LOST_AFTER_DAYS;
            $row->days_late = $median !== null ? $since - $median : null;

            if ($row->em_risco) {
                $risk[$client] = $row;
            }
            if ($since <= self::RECENT_DAYS) {
                $recent[$client] = $row;
            }
        }

        $candidateIds = array_keys($risk + $recent);
        $clients = Client::query()->forOrganization($organizationId)->whereIn('id', $candidateIds)
            ->get(['id', 'name', 'phone'])->keyBy('id');
        $lastContacts = $this->lastContacts($organizationId, $candidateIds);
        $snoozeFrom = $now->copy()->subDays(self::CONTACT_SNOOZE_DAYS);

        $contactados = ['em_risco' => 0, 'sem_proxima' => 0];
        $finish = function (array $rows, string $list) use ($clients, $lastContacts, $snoozeFrom, $includeContacted, &$contactados, $tz): Collection {
            $out = collect();
            foreach ($rows as $client => $row) {
                $model = $clients->get($client);
                if ($model === null) {
                    continue;
                }
                $contact = $lastContacts[$client] ?? null;
                $row->last_contact = $contact;
                $row->snoozed = $contact !== null
                    && $contact->contacted_at->gt($row->last_at)
                    && $contact->contacted_at->gte($snoozeFrom);
                if ($row->snoozed) {
                    $contactados[$list]++;
                    if (! $includeContacted) {
                        continue;
                    }
                }
                $row->client = $model;
                $row->list = $list;
                $out->push($row);
            }

            return $out;
        };

        // Em risco: quem passou o limiar há menos tempo primeiro (mais fácil de recuperar).
        $emRisco = $finish($risk, self::LIST_EM_RISCO)
            ->sortBy([fn ($a, $b) => ($a->days_since - $a->threshold) <=> ($b->days_since - $b->threshold), fn ($a, $b) => $b->visits <=> $a->visits])
            ->values();
        // Sem próxima: há mais tempo sem vir primeiro (estão mais perto de ficar em risco).
        $semProxima = $finish($recent, self::LIST_SEM_PROXIMA)
            ->sortBy([fn ($a, $b) => $b->days_since <=> $a->days_since, fn ($a, $b) => $b->visits <=> $a->visits])
            ->values();

        return ['em_risco' => $emRisco, 'sem_proxima' => $semProxima, 'contactados' => $contactados];
    }

    /** Dias para ver se um contacto resultou numa marcação. */
    public const RESULT_WINDOW_DAYS = 14;

    /** Janela de contactos resumidos no cartão. */
    public const RESULT_LOOKBACK_DAYS = 30;

    /**
     * Resultado dos contactos dos últimos 30 dias: quantas clientes marcaram nos 14 dias seguintes.
     * "Marcou" = criou-se uma marcação (não anulada) para a cliente, numa destas lojas, depois do contacto.
     * "A aguardar" = ainda dentro dos 14 dias e sem marcação (conta na taxa como "ainda não marcou").
     *
     * @param  list<int>  $storeIds
     * @return array{contactados: int, marcaram: int, aguardar: int, taxa: ?int, canais: array<string, array{contactados: int, marcaram: int, aguardar: int, taxa: ?int}>}
     */
    public function contactResults(array $storeIds, int $organizationId, Carbon $now): array
    {
        $blank = ['contactados' => 0, 'marcaram' => 0, 'aguardar' => 0];
        $total = $blank;
        $canais = [];
        if ($storeIds === []) {
            return $this->rate($total) + ['canais' => []];
        }

        $contacts = ClientContact::query()
            ->where('organization_id', $organizationId)
            ->where(fn ($q) => $q->whereIn('store_id', $storeIds)->orWhereNull('store_id'))
            ->where('contacted_at', '>=', $now->copy()->subDays(self::RESULT_LOOKBACK_DAYS)->utc())
            ->orderBy('contacted_at')
            ->get(['client_id', 'channel', 'contacted_at']);

        // Um contacto por cliente (o primeiro da janela): várias tentativas à mesma cliente não inflacionam a taxa.
        $contacts = $contacts->unique('client_id');

        $created = [];
        foreach ($contacts->pluck('client_id')->chunk(900) as $chunk) {
            CalendarEvent::query()
                ->whereIn('store_id', $storeIds)
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->whereIn('client_id', $chunk->all())
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', CalendarEvent::STATUS_ANULADO))
                ->where('created_at', '>=', $now->copy()->subDays(self::RESULT_LOOKBACK_DAYS + 1)->utc())
                ->toBase()
                ->get(['client_id', 'created_at'])
                ->each(function ($r) use (&$created): void {
                    $created[(int) $r->client_id][] = Carbon::parse($r->created_at, 'UTC');
                });
        }

        foreach ($contacts as $c) {
            $at = $c->contacted_at->copy()->utc();
            $deadline = $at->copy()->addDays(self::RESULT_WINDOW_DAYS);
            $marcou = collect($created[(int) $c->client_id] ?? [])->contains(fn (Carbon $d) => $d->gte($at) && $d->lte($deadline));
            $canais[$c->channel] ??= $blank;
            foreach ([&$total, &$canais[$c->channel]] as &$bucket) {
                $bucket['contactados']++;
                if ($marcou) {
                    $bucket['marcaram']++;
                } elseif ($now->lt($deadline)) {
                    $bucket['aguardar']++;
                }
            }
            unset($bucket);
        }

        return $this->rate($total) + ['canais' => array_map(fn ($b) => $this->rate($b), $canais)];
    }

    /** @param  array{contactados: int, marcaram: int, aguardar: int}  $b */
    /** Taxa = marcaram ÷ contactados (até agora: quem ainda está "a aguardar" pode vir a marcar e a taxa sobe). */
    private function rate(array $b): array
    {
        return $b + ['taxa' => $b['contactados'] > 0 ? (int) round($b['marcaram'] / $b['contactados'] * 100) : null];
    }

    /**
     * Acrescenta o que só é preciso para mostrar (último serviço, telefone, links de contacto).
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    public function present(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $events = CalendarEvent::query()
            ->whereIn('id', $rows->pluck('last_event_id'))
            ->with(['user:id,name', 'eventServiceItems.service.category'])
            ->get()
            ->keyBy('id');
        $stores = Store::query()->whereIn('id', $rows->pluck('last_store_id')->unique())->get(['id', 'name', 'slug'])->keyBy('id');

        return $rows->map(function (object $row) use ($events, $stores) {
            $event = $events->get($row->last_event_id);
            $store = $stores->get($row->last_store_id);
            $row->last_service = $event ? MarcacoesReportEstadoFilter::eventRowServicesLabel($event) : '—';
            $row->last_user = $event?->user?->name;
            $phone = trim((string) ($row->client->phone ?? ''));
            $e164 = $phone !== '' ? PhoneDisplay::toE164($phone) : null;
            $row->phone_label = $phone !== '' ? (string) ($row->client->formatted_phone ?? $phone) : null;
            $row->tel_href = $phone !== '' ? PhoneDisplay::telHref($phone) : null;
            $row->whatsapp_url = $e164 !== null
                ? 'https://wa.me/'.ltrim($e164, '+').'?text='.rawurlencode($this->whatsappMessage($row, $store))
                : null;

            return $row;
        });
    }

    /** Mensagem pré-escrita do WhatsApp (tom formal, como no booking). */
    public function whatsappMessage(object $row, ?Store $store): string
    {
        $first = trim(explode(' ', trim((string) $row->client->name))[0] ?? '');
        $hello = $first !== '' ? 'Olá '.$first.'!' : 'Olá!';
        $from = $store?->name ? ' Aqui é da '.$store->name.'.' : '';
        $link = $store?->slug ? ' '.BookingPublicUrl::storeBase($store->slug) : '';

        $body = $row->list === self::LIST_EM_RISCO
            ? ' Já há algum tempo que não nos visita. Quando quiser, pode fazer a sua próxima marcação aqui:'
            : ' Obrigado pela sua última visita. Quando quiser, pode fazer já a próxima marcação aqui:';

        return trim($hello.$from.$body.$link);
    }

    /** @param  list<string>  $days  datas Y-m-d ordenadas */
    private function medianGap(array $days): ?int
    {
        $gaps = [];
        for ($i = 1, $n = count($days); $i < $n; $i++) {
            $gaps[] = (int) round(Carbon::parse($days[$i - 1], 'UTC')->diffInDays(Carbon::parse($days[$i], 'UTC')));
        }
        if ($gaps === []) {
            return null;
        }
        sort($gaps);
        $mid = intdiv(count($gaps), 2);

        return count($gaps) % 2 ? $gaps[$mid] : (int) round(($gaps[$mid - 1] + $gaps[$mid]) / 2);
    }

    /**
     * @param  list<int>  $clientIds
     * @return array<int, ClientContact>
     */
    private function lastContacts(int $organizationId, array $clientIds): array
    {
        $out = [];
        foreach (array_chunk($clientIds, 900) as $chunk) {
            ClientContact::query()
                ->where('organization_id', $organizationId)
                ->whereIn('client_id', $chunk)
                ->orderBy('contacted_at')
                ->get(['id', 'client_id', 'channel', 'contacted_at', 'note'])
                ->each(function (ClientContact $c) use (&$out): void {
                    $out[(int) $c->client_id] = $c; // fica o mais recente
                });
        }

        return $out;
    }
}

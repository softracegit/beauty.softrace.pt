<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\AgentCommissionPeriod;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Client;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Support\CurrentStore;
use App\Support\StoreBusinessTime;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Dados de TESTE para os dashboards (Marcações, Financeiro) e o Year Recap.
 *
 *   php artisan db:seed --class=DashboardTestDataSeeder
 *   SEED_STORE=aveiro-centro php artisan db:seed --class=DashboardTestDataSeeder   (loja específica)
 *
 * Cria, numa loja:
 * - 4 técnicas de teste (email @seed.local, password "password");
 * - 120 clientes de teste (email @seed.local);
 * - marcações de janeiro do ano passado até daqui a 3 semanas, com serviços, faturas
 *   pagas, faltas, cancelamentos e origem (antes de agosto deste ano: importadas, como o Zappy).
 *
 * Tudo fica marcado para se apagar com:
 *   php artisan db:seed --class=DashboardTestDataCleanupSeeder
 *
 * Nunca corre em produção.
 */
class DashboardTestDataSeeder extends Seeder
{
    public const MARKER = '[seed-dashboard]';

    public const EMAIL_DOMAIN = 'seed.local';

    public const INVOICE_PREFIX = 'SEED/';

    private const TECHS = [
        ['name' => 'Inês Carvalho (teste)', 'per_day' => [4, 7], 'rate' => 40],
        ['name' => 'Joana Matos (teste)', 'per_day' => [3, 6], 'rate' => 35],
        ['name' => 'Rita Lopes (teste)', 'per_day' => [3, 5], 'rate' => 40],
        ['name' => 'Sofia Pinto (teste)', 'per_day' => [2, 5], 'rate' => 30, 'since' => '+3 months'], // entrou em abril do ano passado
    ];

    private const FIRST_NAMES = ['Ana', 'Beatriz', 'Carla', 'Daniela', 'Eva', 'Filipa', 'Gabriela', 'Helena', 'Inês', 'Joana', 'Leonor', 'Mariana', 'Marta', 'Patrícia', 'Raquel', 'Rita', 'Sara', 'Sofia', 'Teresa', 'Vera', 'Catarina', 'Cláudia', 'Diana', 'Lara'];

    private const LAST_NAMES = ['Silva', 'Santos', 'Ferreira', 'Pereira', 'Oliveira', 'Costa', 'Rodrigues', 'Martins', 'Sousa', 'Fernandes', 'Gonçalves', 'Gomes', 'Lopes', 'Marques', 'Alves', 'Almeida', 'Ribeiro', 'Pinto', 'Carvalho', 'Teixeira'];

    private const PAYMENTS = [Sale::PAYMENT_MBWAY, Sale::PAYMENT_MBWAY, Sale::PAYMENT_CARTAO_TPA, Sale::PAYMENT_CARTAO_TPA, Sale::PAYMENT_DINHEIRO, Sale::PAYMENT_MULTIBANCO];

    /** Mais trabalho em dezembro, julho e antes do verão; menos em agosto e janeiro. */
    private const SEASON = [1 => 0.8, 2 => 0.9, 3 => 1.0, 4 => 1.0, 5 => 1.1, 6 => 1.15, 7 => 1.2, 8 => 0.75, 9 => 1.0, 10 => 1.0, 11 => 1.05, 12 => 1.25];

    private int $invoiceSeq = 0;

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('DashboardTestDataSeeder não corre em produção.');

            return;
        }

        $store = $this->targetStore();
        if ($store === null) {
            $this->command?->error('Nenhuma loja encontrada (define SEED_STORE=slug-da-loja).');

            return;
        }

        if (Client::query()->withoutGlobalScopes()->where('email', 'like', '%@'.self::EMAIL_DOMAIN)->where('store_id', $store->id)->exists()) {
            $this->command?->warn('Já existem dados de teste nesta loja. Corre primeiro o DashboardTestDataCleanupSeeder.');

            return;
        }

        mt_srand(20261202);
        app(CurrentStore::class)->set($store);
        if (function_exists('activity')) {
            activity()->disableLogging();
        }

        $tz = StoreBusinessTime::timezoneForStore($store->id);
        $now = Carbon::now($tz);
        $this->command?->info("Loja: {$store->name} ({$store->slug}) · fuso {$tz}");

        $services = $this->services($store);
        $techs = $this->techs($store, $now);
        $clients = $this->clients($store);

        $from = $now->copy()->subYear()->startOfYear();
        $until = $now->copy()->addWeeks(3)->endOfDay();
        $crmStart = Carbon::create($now->year, 8, 1, 0, 0, 0, $tz); // antes: "importadas" (como o Zappy)

        $count = 0;
        $day = $from->copy();
        DB::beginTransaction();
        try {
            while ($day->lte($until)) {
                if ($day->dayOfWeekIso === 7) { // domingo fechado
                    $day->addDay();

                    continue;
                }

                foreach ($techs as $tech) {
                    if ($day->lt($tech['since'])) {
                        continue;
                    }
                    // Folgas: ~1 dia útil em 6, e 2 semanas de férias em agosto.
                    if (mt_rand(1, 6) === 1 || ($day->month === 8 && $day->day >= 10 && $day->day <= 23 && $tech['index'] % 2 === 0)) {
                        continue;
                    }

                    $season = self::SEASON[$day->month];
                    $weekdayBoost = $day->dayOfWeekIso >= 5 ? 1.15 : 1.0; // sexta e sábado mais cheios
                    $n = (int) round(mt_rand($tech['per_day'][0], $tech['per_day'][1]) * $season * $weekdayBoost);
                    $isFuture = $day->gt($now);
                    if ($isFuture) {
                        // Quanto mais à frente, menos já está marcado.
                        $n = (int) round($n * max(0.15, 1 - $now->diffInDays($day) / 25));
                    }

                    $cursor = $day->copy()->setTime(9, 0)->addMinutes(mt_rand(0, 4) * 15);
                    for ($i = 0; $i < $n; $i++) {
                        $service = $services[array_rand($services)];
                        $minutes = max(30, (int) ($service->duration ?: 60));
                        if ($cursor->copy()->addMinutes($minutes)->gt($day->copy()->setTime(19, 30))) {
                            break;
                        }
                        $this->marcacao($store, $tech['user'], $clients[array_rand($clients)], $service, $cursor->copy(), $minutes, $now, $crmStart);
                        $count++;
                        $cursor->addMinutes($minutes + mt_rand(0, 6) * 15); // intervalos para espalhar pela tarde
                    }
                }

                if ($day->day === 1) {
                    $this->command?->getOutput()?->write('.');
                }
                $day->addDay();
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->command?->newLine();
        $this->command?->info("Feito: {$count} marcações, ".count($techs).' técnicas e '.count(array_unique(array_map(fn ($c) => $c->id, $clients))).' clientes de teste.');
        $this->command?->line('Técnicas: entrar com o email @'.self::EMAIL_DOMAIN.' e a password "password".');
    }

    private function targetStore(): ?Store
    {
        $slug = env('SEED_STORE');
        $query = Store::query()->withoutGlobalScopes();

        return $slug ? $query->where('slug', $slug)->first() : $query->orderBy('id')->first();
    }

    /** @return list<Service> */
    private function services(Store $store): array
    {
        $services = Service::query()->withoutGlobalScopes()
            ->where('store_id', $store->id)
            ->where('price', '>', 0)
            ->get()
            ->all();

        if ($services === []) {
            $category = \App\Models\Category::query()->withoutGlobalScopes()->firstOrCreate(
                ['store_id' => $store->id, 'name' => 'Unhas (teste)'],
                ['sort_order' => 99]
            );
            foreach ([['Verniz Gel (teste)', 60, 25], ['Manicure (teste)', 45, 15], ['Pedicure (teste)', 60, 22], ['Unhas de Gel (teste)', 90, 35]] as [$name, $duration, $price]) {
                $services[] = Service::query()->create([
                    'store_id' => $store->id, 'category_id' => $category->id, 'name' => $name,
                    'duration' => $duration, 'price' => $price, 'online_price' => $price, 'sort_order' => 99,
                ]);
            }
        }

        return $services;
    }

    /** @return list<array{user: User, since: Carbon, index: int, per_day: array{int, int}}> */
    private function techs(Store $store, Carbon $now): array
    {
        $out = [];
        $start = $now->copy()->subYear()->startOfYear();
        foreach (self::TECHS as $i => $t) {
            $email = 'tecnica'.($i + 1).'@'.self::EMAIL_DOMAIN;
            $user = User::query()->create([
                'name' => $t['name'],
                'email' => $email,
                'password' => Hash::make('password'),
                'role' => User::ROLE_PRESTADOR,
                'organization_id' => $store->organization_id,
            ]);
            $agent = Agent::query()->create([
                'user_id' => $user->id, 'store_id' => $store->id, 'name' => $t['name'],
                'status' => Agent::STATUS_ACTIVE, 'visible_in_agenda' => true, 'visible_in_booking' => true,
                'commission_rate' => $t['rate'], 'commission_unit' => Agent::COMMISSION_UNIT_PERCENT,
                'commission_effective_from' => $start->toDateString(),
            ]);
            AgentCommissionPeriod::query()->create([
                'agent_id' => $agent->id, 'rate' => $t['rate'], 'unit' => Agent::COMMISSION_UNIT_PERCENT,
                'effective_from' => $start->toDateString(),
            ]);
            $user->stores()->syncWithoutDetaching([$store->id]);

            $out[] = [
                'user' => $user,
                'since' => isset($t['since']) ? $start->copy()->modify($t['since']) : $start->copy(),
                'index' => $i,
                'per_day' => $t['per_day'],
            ];
        }

        return $out;
    }

    /** @return list<Client> */
    private function clients(Store $store): array
    {
        $out = [];
        for ($i = 1; $i <= 120; $i++) {
            $first = self::FIRST_NAMES[($i * 7) % count(self::FIRST_NAMES)];
            $last = self::LAST_NAMES[($i * 11) % count(self::LAST_NAMES)];
            $out[] = Client::query()->create([
                'organization_id' => $store->organization_id,
                'store_id' => $store->id,
                'name' => "{$first} {$last} (teste)",
                'email' => sprintf('cliente%03d@%s', $i, self::EMAIL_DOMAIN),
                'phone' => sprintf('+3519300%05d', $i),
                'type' => Client::TYPE_POTENCIAL_CLIENTE,
            ]);
        }

        // Clientes fiéis vêm muito mais vezes: as primeiras 25 aparecem 4× mais.
        $weighted = $out;
        foreach (array_slice($out, 0, 25) as $c) {
            array_push($weighted, $c, $c, $c);
        }

        return $weighted;
    }

    private function marcacao(Store $store, User $tech, Client $client, Service $service, Carbon $startLocal, int $minutes, Carbon $now, Carbon $crmStart): void
    {
        $isPast = $startLocal->lt($now);
        $roll = mt_rand(1, 1000);
        $cancelledAt = null;
        $withinNotice = null;

        if ($isPast) {
            $status = match (true) {
                $roll <= 40 => CalendarEvent::STATUS_FALTOU,      // 4%
                $roll <= 105 => CalendarEvent::STATUS_CANCELADO,  // 6,5%
                $roll <= 112 => CalendarEvent::STATUS_ANULADO,    // 0,7%
                default => CalendarEvent::STATUS_COMPLETO,
            };
        } else {
            $status = match (true) {
                $roll <= 50 => CalendarEvent::STATUS_CANCELADO,
                $roll <= 450 => CalendarEvent::STATUS_CONFIRMADO,
                $roll <= 550 => CalendarEvent::STATUS_NOTIFICADO,
                default => CalendarEvent::STATUS_AGENDADO,
            };
        }

        if ($status === CalendarEvent::STATUS_CANCELADO) {
            $hoursBefore = [1, 3, 6, 12, 20, 30, 48, 72, 120, 240][mt_rand(0, 9)];
            $cancelledAt = $startLocal->copy()->subHours($hoursBefore);
            if ($cancelledAt->gt($now)) {
                $cancelledAt = $now->copy()->subHours(mt_rand(1, 48));
            }
            $withinNotice = $hoursBefore >= 24;
        }

        $source = $startLocal->lt($crmStart)
            ? 'import'
            : (mt_rand(1, 100) <= 58 ? 'online' : 'agenda');

        $startUtc = $startLocal->copy()->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $store->id,
            'client_id' => $client->id,
            'user_id' => $tech->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => $status,
            'marcacao_source' => $source,
            'title' => $service->name,
            'description' => self::MARKER,
            'start_at' => $startUtc,
            'end_at' => $startUtc->copy()->addMinutes($minutes),
            'cancellation_evaluated_at' => $cancelledAt?->copy()->utc(),
            'avisou_dentro_prazo' => $withinNotice,
        ]);

        $price = (float) $service->price;
        $esi = CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $service->id,
            'duration' => $minutes, 'price' => $price, 'sort_order' => 0,
        ]);

        if ($status !== CalendarEvent::STATUS_COMPLETO || $price <= 0) {
            return;
        }

        $sale = Sale::query()->create([
            'store_id' => $store->id,
            'calendar_event_id' => $event->id,
            'client_id' => $client->id,
            'numero_fatura' => self::INVOICE_PREFIX.$store->id.'/'.(++$this->invoiceSeq),
            'data_emissao' => $startLocal->toDateString(),
            'total' => $price,
            'valor_pago' => $price,
            'payment_method' => self::PAYMENTS[mt_rand(0, count(self::PAYMENTS) - 1)],
            'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO,
            'status' => Sale::STATUS_PAGO,
            'invoice_status' => Sale::INVOICE_STATUS_FATURADO,
        ]);
        SaleItem::query()->create([
            'sale_id' => $sale->id, 'tipo' => SaleItem::TIPO_SERVICO, 'calendar_event_service_id' => $esi->id,
            'service_id' => $service->id, 'descricao' => $service->name, 'quantidade' => 1,
            'preco_unitario' => $price, 'subtotal' => $price, 'sort_order' => 0,
        ]);
    }
}

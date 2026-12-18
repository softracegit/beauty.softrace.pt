<?php

/**
 * Loja fictícia para os prints da ajuda. Só corre em APP_ENV=local com SQLite: nunca na BD do CRM.
 * Uso: php scripts/ajuda-prints/seed.php   (depois de migrate:fresh na BD da demonstração)
 */

use App\Actions\SyncServiceOptionsAction;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! app()->environment('local') || config('database.default') !== 'sqlite') {
    fwrite(STDERR, "Recusado: precisa de APP_ENV=local e DB_CONNECTION=sqlite.\n");
    exit(1);
}

Carbon::setTestNow(Carbon::parse(getenv('AJUDA_AGORA') ?: '2026-12-16 10:00', 'Europe/Lisbon'));
Notification::fake();

$org = Organization::create(['name' => 'Studio Exemplo', 'slug' => 'studio-exemplo', 'status' => 'active']);
$store = Store::create([
    'organization_id' => $org->id, 'name' => 'Studio Exemplo', 'slug' => 'studio-exemplo', 'timezone' => 'Europe/Lisbon',
    'phone' => '+351 300 000 000', 'email' => 'loja@exemplo.pt', 'address_line' => 'Rua de Exemplo, 1', 'city' => 'Lisboa', 'postal_code' => '1000-000',
]);

$person = function (string $name, string $role, string $slug, int $order) use ($org, $store): array {
    $user = User::create([
        'name' => $name, 'email' => $slug.'@exemplo.pt', 'password' => Hash::make('demo-local'),
        'role' => $role, 'organization_id' => $org->id,
    ]);
    $user->stores()->sync([$store->id]);
    $user->forceFill(['year_recap_seen_year' => 2100])->saveQuietly(); // sem o aviso do Year Recap nos prints
    $provider = $role === User::ROLE_PRESTADOR;
    $agent = Agent::create([
        'user_id' => $user->id, 'store_id' => $store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE,
        'visible_in_agenda' => $provider, 'visible_in_booking' => $provider, 'booking_slug' => $slug, 'agenda_order' => $order,
    ]);

    return [$user, $agent];
};

$person('Administração', User::ROLE_ADMIN, 'admin', 8);
$person('Receção', User::ROLE_RECECAO, 'rececao', 9);
$team = [
    $person('Ana Martins', User::ROLE_PRESTADOR, 'ana', 1),
    $person('Rui Lopes', User::ROLE_PRESTADOR, 'rui', 2),
    $person('Sofia Neves', User::ROLE_PRESTADOR, 'sofia', 3),
];
$agentIds = array_map(fn (array $m) => $m[1]->id, $team);

$category = fn (string $name, int $order, string $color) => Category::create([
    'organization_id' => $org->id, 'store_id' => $store->id, 'name' => $name, 'sort_order' => $order, 'color' => $color,
]);
$service = function (Category $c, string $name, int $duration, float $price, int $order) use ($org, $store, $agentIds): Service {
    $s = Service::create([
        'organization_id' => $org->id, 'store_id' => $store->id, 'category_id' => $c->id, 'name' => $name,
        'duration' => $duration, 'price' => $price, 'online_price' => $price, 'sort_order' => $order,
    ]);
    $s->agents()->sync($agentIds);

    return $s;
};

$hair = $category('Cabelo', 1, '#5b8def');
$hands = $category('Mãos', 2, '#14b8a6');
$cut = $service($hair, 'Corte', 45, 18, 1);
$colour = $service($hair, 'Coloração', 90, 45, 2);
$nails = $service($hands, 'Manicure', 45, 15, 1);
app(SyncServiceOptionsAction::class)->execute($colour, true, [
    ['name' => 'Raiz', 'duration' => 75, 'price' => 35, 'online_price' => 35, 'sort_order' => 0, 'is_baseline' => true, 'type' => 'choice'],
    ['name' => 'Cabelo completo', 'duration' => 120, 'price' => 55, 'online_price' => 55, 'sort_order' => 1, 'is_baseline' => false, 'type' => 'choice'],
]);

$clients = [];
foreach (['Marta Exemplo', 'João Teste', 'Carla Modelo', 'Inês Amostra', 'Pedro Demo'] as $i => $name) {
    $clients[] = Client::create([
        'organization_id' => $org->id, 'store_id' => $store->id, 'name' => $name, 'phone' => '+35191000000'.($i + 1),
        'email' => Str::slug($name, '.').'@exemplo.pt', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
    ]);
}

$booking = function (int $client, int $member, string $when, Service $s, int $minutes, float $price, string $status) use ($clients, $team, $store): void {
    $start = Carbon::parse($when, 'Europe/Lisbon');
    $event = CalendarEvent::create([
        'store_id' => $store->id, 'client_id' => $clients[$client]->id, 'user_id' => $team[$member][0]->id,
        'event_type' => 'marcacao', 'status' => $status, 'marcacao_source' => 'agenda', 'title' => $clients[$client]->name,
        'start_at' => $start->copy()->utc(), 'end_at' => $start->copy()->addMinutes($minutes)->utc(), 'service_id' => $s->id,
    ]);
    CalendarEventService::create([
        'calendar_event_id' => $event->id, 'service_id' => $s->id, 'duration' => $minutes,
        'price' => $price, 'original_price' => $price, 'sort_order' => 0,
    ]);
};
$booking(1, 0, '2026-12-17 09:30', $cut, 45, 18, 'confirmado');
$booking(2, 1, '2026-12-17 10:00', $colour, 90, 45, 'notificado');
$booking(3, 2, '2026-12-17 11:00', $nails, 45, 15, 'agendado');
$booking(4, 0, '2026-12-17 14:00', $cut, 45, 18, 'agendado');

echo "Loja fictícia criada.\n";

<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Support\CrmPrivacyLock;
use App\Support\CurrentStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Marcações/vendas de outra loja abertas a partir da ficha do cliente, serviços ou relatórios:
 * o pedido corre na loja do registo (sem "No query results"), sem mudar a loja da sessão.
 */
class CrossStoreBindingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org XS', 'slug' => 'org-xs', 'status' => 'active']);
        $a = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja A', 'slug' => 'loja-xs-a']);
        $b = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja B', 'slug' => 'loja-xs-b']);
        $otherOrg = Organization::query()->create(['name' => 'Outra', 'slug' => 'outra-xs', 'status' => 'active']);
        $c = Store::query()->create(['organization_id' => $otherOrg->id, 'name' => 'Loja C', 'slug' => 'loja-xs-c']);

        $admin = User::query()->create(['name' => 'Admin XS', 'email' => 'admin-xs@test.test', 'password' => Hash::make('password'), 'role' => User::ROLE_ADMIN, 'organization_id' => $org->id]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $a->id, 'name' => 'Admin XS', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$a->id, $b->id]);

        $event = function (Store $s) use ($admin) {
            $client = Client::query()->create(['store_id' => $s->id, 'organization_id' => $s->organization_id, 'name' => 'Cliente '.$s->name, 'phone' => '9170000'.$s->id.'0', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);

            return CalendarEvent::query()->create([
                'store_id' => $s->id, 'client_id' => $client->id,
                'user_id' => $admin->id, 'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO,
                'title' => 'Marcação', 'start_at' => Carbon::parse('2026-11-10 10:00', 'UTC'), 'end_at' => Carbon::parse('2026-11-10 11:00', 'UTC'),
            ]);
        };

        $eventB = $event($b);
        $saleB = Sale::query()->create([
            'store_id' => $b->id, 'client_id' => $eventB->client_id, 'calendar_event_id' => $eventB->id,
            'status' => Sale::STATUS_PAGO, 'total' => 25, 'numero_fatura' => 'FT-XS-1', 'data_emissao' => '2026-11-10',
        ]);

        return ['a' => $a, 'b' => $b, 'admin' => $admin, 'eventB' => $eventB, 'eventC' => $event($c), 'saleB' => $saleB];
    }

    private function inStore(array $fx, Store $store, array $session = [])
    {
        // Cada pedido HTTP real começa sem loja; no teste o singleton sobrevive entre pedidos.
        $this->app->forgetInstance(CurrentStore::class);

        return $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $store->id] + $session);
    }

    public function test_logs_da_marcacao_de_outra_loja_abrem_sem_mudar_a_loja_da_sessao(): void
    {
        $fx = $this->fixture();

        $this->inStore($fx, $fx['a'])
            ->getJson(route('agenda.events.activity_log', $fx['eventB']))
            ->assertOk()
            ->assertJson(['success' => true])
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['a']->id);

        $this->inStore($fx, $fx['a'])
            ->getJson(route('agenda.events.show', $fx['eventB']))
            ->assertOk()
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['a']->id);
    }

    public function test_pdf_da_venda_de_outra_loja_abre(): void
    {
        $fx = $this->fixture();

        $this->inStore($fx, $fx['a'])
            ->get(route('sales.pdf', $fx['saleB']))
            ->assertOk()
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['a']->id);
    }

    public function test_checkout_de_outra_loja_passa_a_loja_da_sessao(): void
    {
        $fx = $this->fixture();

        $res = $this->inStore($fx, $fx['a'])->get(route('agenda.checkout', $fx['eventB']));
        $this->assertNotSame(404, $res->status());
        $res->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['b']->id);
    }

    public function test_sem_acesso_ou_posto_bloqueado_continua_404(): void
    {
        $fx = $this->fixture();

        // Loja de outra organização: continua a não existir para este utilizador.
        $this->inStore($fx, $fx['a'])
            ->getJson(route('agenda.events.activity_log', $fx['eventC']))
            ->assertNotFound();

        // Posto bloqueado: não se lê nada de outra loja.
        CrmSetting::setPrivacyLockPinHash(Hash::make('1234'), (int) $fx['a']->id);
        $res = $this->inStore($fx, $fx['a'], [CrmPrivacyLock::SESSION_LOCKED_KEY => true])
            ->getJson(route('agenda.events.activity_log', $fx['eventB']));
        $this->assertNotSame(200, $res->status());
    }
}

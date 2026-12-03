<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Support\CrmPrivacyLock;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Link ?event=ID de outra loja: a agenda muda para essa loja (se houver acesso) em vez de dar erro. */
class AgendaEventStoreSwitchTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org AS', 'slug' => 'org-as', 'status' => 'active']);
        $a = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja A', 'slug' => 'loja-as-a']);
        $b = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja B', 'slug' => 'loja-as-b']);
        $otherOrg = Organization::query()->create(['name' => 'Outra', 'slug' => 'outra-as', 'status' => 'active']);
        $c = Store::query()->create(['organization_id' => $otherOrg->id, 'name' => 'Loja C', 'slug' => 'loja-as-c']);

        $admin = User::query()->create(['name' => 'Admin AS', 'email' => 'admin-as@test.test', 'password' => Hash::make('password'), 'role' => User::ROLE_ADMIN, 'organization_id' => $org->id]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $a->id, 'name' => 'Admin AS', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$a->id, $b->id]);

        $event = fn (Store $s) => CalendarEvent::query()->create([
            'store_id' => $s->id,
            'client_id' => Client::query()->create(['store_id' => $s->id, 'organization_id' => $s->organization_id, 'name' => 'Cliente '.$s->name, 'phone' => '9160000'.$s->id.'0', 'type' => Client::TYPE_POTENCIAL_CLIENTE])->id,
            'user_id' => $admin->id, 'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Marcação', 'start_at' => Carbon::parse('2026-11-10 10:00', 'UTC'), 'end_at' => Carbon::parse('2026-11-10 11:00', 'UTC'),
        ]);

        return ['a' => $a, 'b' => $b, 'admin' => $admin, 'eventB' => $event($b), 'eventA' => $event($a), 'eventC' => $event($c)];
    }

    private function inStore(array $fx, Store $store, array $session = [])
    {
        return $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $store->id] + $session);
    }

    public function test_marcacao_de_outra_loja_muda_a_loja_ativa(): void
    {
        $fx = $this->fixture();

        $this->inStore($fx, $fx['a'])->get(route('agenda.index', ['event' => $fx['eventB']->id]))
            ->assertRedirect(route('agenda.index', ['event' => $fx['eventB']->id, 'loja' => $fx['b']->id]));

        $this->inStore($fx, $fx['a'])->get(route('agenda.index', ['event' => $fx['eventB']->id, 'loja' => $fx['b']->id]))
            ->assertOk()
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['b']->id);

        $this->inStore($fx, $fx['a'])->get(route('agenda.v2', ['event' => $fx['eventB']->id]))
            ->assertRedirect(route('agenda.v2', ['event' => $fx['eventB']->id, 'loja' => $fx['b']->id]));
    }

    public function test_mesma_loja_sem_acesso_ou_posto_bloqueado_nao_muda(): void
    {
        $fx = $this->fixture();

        // Mesma loja: abre direto.
        $this->inStore($fx, $fx['a'])->get(route('agenda.index', ['event' => $fx['eventA']->id]))->assertOk();
        // Loja de outra organização: não muda (fica a loja atual).
        $this->inStore($fx, $fx['a'])->get(route('agenda.index', ['event' => $fx['eventC']->id]))->assertOk()
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['a']->id);

        // Posto bloqueado: não se sai do bloqueio por um link.
        CrmSetting::setPrivacyLockPinHash(Hash::make('1234'), (int) $fx['a']->id);
        $this->inStore($fx, $fx['a'], [CrmPrivacyLock::SESSION_LOCKED_KEY => true])
            ->get(route('agenda.index', ['event' => $fx['eventB']->id]))->assertOk()
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['a']->id);
    }
}

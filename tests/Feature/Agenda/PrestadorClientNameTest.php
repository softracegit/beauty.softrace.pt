<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PrestadorClientNameTest extends TestCase
{
    use RefreshDatabase;

    private function setupStore(): array
    {
        $org = Organization::query()->create(['name' => 'Org Nome', 'slug' => 'org-nome', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Nome', 'slug' => 'loja-nome']);
        $make = function (string $email, string $role) use ($org, $store): User {
            $u = User::query()->create([
                'name' => 'User '.$role, 'email' => $email, 'password' => Hash::make('password'),
                'role' => $role, 'organization_id' => $org->id,
            ]);
            Agent::query()->create(['user_id' => $u->id, 'store_id' => $store->id, 'name' => $u->name, 'status' => Agent::STATUS_ACTIVE]);
            $u->stores()->sync([$store->id]);

            return $u;
        };
        $client = Client::query()->create([
            'store_id' => $store->id, 'organization_id' => $org->id, 'name' => 'Maria Silva', 'phone' => '+351912000222', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);

        return [
            'store' => $store,
            'admin' => $make('admin-nome@test.test', User::ROLE_ADMIN),
            'prestador' => $make('prest-nome@test.test', User::ROLE_PRESTADOR),
            'client' => $client,
        ];
    }

    public function test_prestador_nao_pode_alterar_o_nome_do_cliente(): void
    {
        $fx = $this->setupStore();

        $this->actingAs($fx['prestador'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->putJson(route('agenda.clients.profile', $fx['client']), ['name' => 'Outra Pessoa'])
            ->assertForbidden();
        $this->assertSame('Maria Silva', $fx['client']->fresh()->name);

        // Outros campos (e o nome igual) continuam a poder ser guardados.
        $this->actingAs($fx['prestador'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->putJson(route('agenda.clients.profile', $fx['client']), ['name' => 'Maria Silva', 'profissao' => 'Professora'])
            ->assertOk();
        $this->assertSame('Professora', $fx['client']->fresh()->profissao);
    }

    public function test_admin_pode_alterar_o_nome_do_cliente(): void
    {
        $fx = $this->setupStore();

        $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->putJson(route('agenda.clients.profile', $fx['client']), ['name' => 'Maria Santos'])
            ->assertOk();
        $this->assertSame('Maria Santos', $fx['client']->fresh()->name);
    }
}

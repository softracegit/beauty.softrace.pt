<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OcupacaoDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_abre_sem_a_seccao_otimizar_agenda(): void
    {
        $org = Organization::query()->create(['name' => 'Org Oc', 'slug' => 'org-oc', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Oc', 'slug' => 'loja-oc']);
        $admin = User::query()->create([
            'name' => 'Ana Admin', 'email' => 'admin-oc@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $store->id, 'name' => 'Ana Admin', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$store->id]);

        $this->actingAs($admin)
            ->withSession([SetCurrentStore::SESSION_KEY => $store->id])
            ->get(route('dashboard.ocupacao', ['periodo' => 'mes', 'glue_period' => 'semana']))
            ->assertOk()
            ->assertSee('Ocupação')
            ->assertDontSee('Otimizar agenda')
            ->assertDontSee('glue_period');
    }
}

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

class ResumoDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_abre_sempre_em_hoje_e_respeita_o_periodo_do_url(): void
    {
        $org = Organization::query()->create(['name' => 'Org Rs', 'slug' => 'org-rs', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Rs', 'slug' => 'loja-rs']);
        $admin = User::query()->create([
            'name' => 'Ana Admin', 'email' => 'admin-rs@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $store->id, 'name' => 'Ana Admin', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$store->id]);

        $as = fn () => $this->actingAs($admin)->withSession([SetCurrentStore::SESSION_KEY => $store->id]);

        // Vindo de "Mudar de loja" (o formulário leva a tab à vista) → mantém o período.
        $this->assertSame('semana', $as()->get(route('dashboard', ['periodo' => 'semana']))->assertOk()->viewData('activePeriod'));
        // Tab trocada no browser (pedido antigo que guardava na sessão) não muda o que abre a seguir.
        $as()->post(route('dashboard.resumo.periodo'), ['periodo' => 'mes']);
        // Voltar ao Resumo sem período no URL → Hoje.
        $this->assertSame('hoje', $as()->get(route('dashboard'))->assertOk()->viewData('activePeriod'));
    }
}

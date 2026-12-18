<?php

namespace Tests\Feature;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContextPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * O filtro «Todas / loja» dos dashboards e relatórios só muda no seletor dessas páginas: mudar de loja na agenda
 * (seletor ou link de uma marcação de outra loja, ?loja=) não o altera.
 */
class StoreFilterPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Store $a;

    private Store $b;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::query()->create(['name' => 'Org Filtro', 'slug' => 'org-filtro', 'status' => 'active']);
        $this->a = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja A', 'slug' => 'loja-a-filtro']);
        $this->b = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja B', 'slug' => 'loja-b-filtro']);
        $this->admin = User::query()->create([
            'name' => 'Admin Filtro', 'email' => 'admin-filtro@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $this->admin->id, 'store_id' => $this->a->id, 'name' => 'Admin Filtro', 'status' => Agent::STATUS_ACTIVE]);
        $this->admin->stores()->sync([$this->a->id, $this->b->id]);
        $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->a->id]);
    }

    private function scopeDoDashboard(array $query = []): string
    {
        $html = $this->get(route('dashboard.marcacoes', $query))->assertOk()->getContent();
        preg_match('/<option value="([^"]+)"[^>]*selected/', substr($html, (int) strpos($html, 'store_context_filter')), $m);

        return $m[1] ?? '?';
    }

    public function test_todas_as_lojas_mantem_se_depois_de_mudar_de_loja_na_agenda(): void
    {
        $this->assertSame(StoreContextPreference::SCOPE_ALL, $this->scopeDoDashboard(['loja' => 'todas']));

        // Abrir na agenda uma marcação da loja B (o link leva ?loja=B) e depois voltar ao dashboard.
        $this->get(route('agenda.index', ['loja' => $this->b->id]))->assertOk();
        $this->assertSame($this->b->id, (int) session(SetCurrentStore::SESSION_KEY)); // a agenda ficou na B

        $this->assertSame(StoreContextPreference::SCOPE_ALL, $this->scopeDoDashboard());
        $this->assertSame(StoreContextPreference::SCOPE_ALL, $this->scopeDoRelatorio());
        // E ver o dashboard não mexe na loja da agenda.
        $this->assertSame($this->b->id, (int) session(SetCurrentStore::SESSION_KEY));
    }

    public function test_loja_escolhida_no_dashboard_mantem_se_e_so_muda_no_seletor(): void
    {
        $this->assertSame((string) $this->a->id, $this->scopeDoDashboard(['loja' => $this->a->id]));
        $this->get(route('agenda.index', ['loja' => $this->b->id]))->assertOk();

        $this->assertSame((string) $this->a->id, $this->scopeDoDashboard());

        // Mudar no seletor do dashboard: passa a valer.
        $this->assertSame(StoreContextPreference::SCOPE_ALL, $this->scopeDoDashboard(['loja' => 'todas']));
        $this->assertSame(StoreContextPreference::SCOPE_ALL, $this->scopeDoDashboard());
    }

    private function scopeDoRelatorio(): string
    {
        $html = $this->get(route('relatorios.comissoes'))->assertOk()->getContent();
        preg_match('/<option value="([^"]+)"[^>]*selected/', substr($html, (int) strpos($html, 'name="loja"')), $m);

        return $m[1] ?? '?';
    }
}

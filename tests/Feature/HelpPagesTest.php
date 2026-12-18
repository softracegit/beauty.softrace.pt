<?php

namespace Tests\Feature;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Support\CrmPrivacyLock;
use App\Support\HelpCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HelpPagesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{user: User, store: Store}
     */
    private function staffFixture(string $role = User::ROLE_RECECAO): array
    {
        $org = Organization::query()->create([
            'name' => 'Org Ajuda',
            'slug' => 'org-ajuda',
            'status' => 'active',
        ]);
        $store = Store::query()->create([
            'organization_id' => $org->id,
            'name' => 'Loja Ajuda',
            'slug' => 'loja-ajuda',
        ]);
        $user = User::query()->create([
            'name' => 'Pessoa Ajuda',
            'email' => $role.'-ajuda@test.test',
            'password' => Hash::make('password'),
            'role' => $role,
            'organization_id' => $org->id,
        ]);
        Agent::query()->create([
            'user_id' => $user->id,
            'store_id' => $store->id,
            'name' => 'Pessoa Ajuda',
            'status' => Agent::STATUS_ACTIVE,
        ]);
        $user->stores()->sync([$store->id]);

        return ['user' => $user, 'store' => $store];
    }

    /** Índice com um artigo só da administração (e fora do modo posto), para testar permissões sem depender do conteúdo. */
    private function useFakeIndex(): void
    {
        $this->app->instance(HelpCenter::class, new class($this->app->make(CrmPrivacyLock::class)) extends HelpCenter
        {
            public function index(): array
            {
                $index = parent::index();
                $index['artigos']['agenda/so-admin'] = [
                    'titulo' => 'Artigo reservado',
                    'resumo' => 'Só administração.',
                    'vista' => 'ajuda.agenda',
                    'perfis' => [User::ROLE_ADMIN],
                    'rotas' => ['agenda.index'],
                    'revisto_em' => '2026-12-17',
                ];

                return $index;
            }
        });
    }

    /** @return array<string, array{string}> */
    public static function profiles(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN],
            'receção' => [User::ROLE_RECECAO],
            'prestador' => [User::ROLE_PRESTADOR],
        ];
    }

    #[DataProvider('profiles')]
    public function test_cada_perfil_abre_a_ajuda(string $role): void
    {
        $this->actingAs($this->staffFixture($role)['user']);

        $this->get(route('ajuda.index'))->assertOk()->assertSee('Dúvidas frequentes')->assertSee('Como crio uma marcação?')->assertSee('Base de conhecimento');
        $this->get('/ajuda/agenda')->assertOk()->assertSee('Criar uma marcação');
        $this->get('/ajuda/agenda/criar-marcacao')
            ->assertOk()
            ->assertSee('id="cliente-novo"', false)
            ->assertSee('template/img/ajuda/nova-marcacao.webp', false)
            ->assertSee('ajuda-print__marca', false);
        $this->get('/ajuda/agenda/guia-geral')->assertOk()->assertSee('Perguntas frequentes');
    }

    public function test_artigo_e_modulo_desconhecidos_dao_404(): void
    {
        $this->actingAs($this->staffFixture()['user']);

        $this->get('/ajuda/agenda/nao-existe')->assertNotFound();
        $this->get('/ajuda/nao-existe')->assertNotFound();
    }

    public function test_inicio_mostra_tres_destaques_e_so_os_temas_do_perfil(): void
    {
        $this->actingAs($this->staffFixture(User::ROLE_PRESTADOR)['user']);

        $html = $this->get(route('ajuda.index'))->assertOk()
            ->assertSee('Gerir marcações')
            ->assertSee('Acompanhar os números')
            ->assertDontSee('Conhecer os clientes')
            ->assertSee(route('ajuda.modulo', 'booking'))
            ->assertDontSee(route('ajuda.modulo', 'definicoes'))
            ->getContent();
        $this->assertSame(3, substr_count(explode('Dúvidas frequentes', $html)[0], 'class="ajuda-card"'));

        $this->get('/ajuda/definicoes')->assertNotFound();
    }

    public function test_tema_sem_artigos_abre_com_aviso(): void
    {
        $this->actingAs($this->staffFixture()['user']);

        $this->get('/ajuda/clientes')->assertOk()->assertSee('ainda estão a ser escritos');
    }

    public function test_tema_junta_por_subtema_e_o_artigo_mostra_o_menu_do_tema(): void
    {
        $this->actingAs($this->staffFixture()['user']);

        $this->get('/ajuda/agenda')->assertOk()
            ->assertSee('id="marcacoes"', false)
            ->assertSee('href="#conhecer"', false)
            ->assertSee('bloquear horários');
        $this->get('/ajuda/agenda/criar-marcacao')->assertOk()
            ->assertSee('aria-label="Artigos de Agenda"', false)
            ->assertSee(route('ajuda.artigo', ['agenda', 'guia-geral']));
    }

    public function test_artigo_reservado_nao_abre_nem_aparece_na_pesquisa_ou_no_painel(): void
    {
        $this->useFakeIndex();
        $this->actingAs($this->staffFixture(User::ROLE_PRESTADOR)['user']);

        $this->get('/ajuda/agenda/so-admin')->assertNotFound();
        $this->get('/ajuda/agenda')->assertOk()->assertDontSee('Artigo reservado');
        $this->get(route('ajuda.painel', ['rota' => 'agenda.index']))->assertOk()->assertDontSee('Artigo reservado');
        $titles = array_column($this->getJson(route('ajuda.pesquisa'))->assertOk()->json('artigos'), 'titulo');
        $this->assertContains('Criar uma marcação', $titles);
        $this->assertNotContains('Artigo reservado', $titles);
    }

    public function test_modo_posto_abre_so_os_artigos_do_posto(): void
    {
        $this->useFakeIndex();
        $fx = $this->staffFixture(User::ROLE_ADMIN);
        CrmSetting::setPrivacyLockPinHash(Hash::make('1234'), (int) $fx['store']->id);
        $this->actingAs($fx['user']);

        $this->get('/ajuda/agenda/so-admin')->assertOk();

        $this->withSession([
            SetCurrentStore::SESSION_KEY => $fx['store']->id,
            CrmPrivacyLock::SESSION_LOCKED_KEY => true,
        ]);
        $this->assertTrue(CrmSetting::privacyLockEnabled((int) $fx['store']->id));
        $this->get('/ajuda/agenda/criar-marcacao')->assertOk();
        $this->get('/ajuda/agenda/so-admin')->assertNotFound();
        $this->get('/ajuda/definicoes')->assertNotFound();
    }

    public function test_painel_mostra_os_artigos_da_pagina_aberta(): void
    {
        $this->actingAs($this->staffFixture()['user']);

        $this->get(route('agenda.index'))->assertOk()->assertSee('data-ajuda-painel', false)->assertSee('id="ajudaPainel"', false);
        $this->get(route('ajuda.painel', ['rota' => 'agenda.index']))->assertOk()->assertSee('Nesta página')->assertSee('Criar uma marcação');
        $this->get(route('ajuda.painel', ['rota' => 'clientes.index']))->assertOk()->assertDontSee('Nesta página')->assertSee('Dúvidas comuns');
        $this->get('/ajuda/agenda/criar-marcacao?painel=1')->assertOk()->assertSee('Passo a passo')->assertDontSee('<html', false);
    }

    public function test_voto_guarda_um_por_pessoa_e_o_comentario_so_com_nao(): void
    {
        $user = $this->staffFixture(User::ROLE_PRESTADOR)['user'];
        $this->actingAs($user);
        $url = route('ajuda.votar', ['agenda', 'criar-marcacao']);

        $this->postJson($url, ['util' => false, 'comentario' => 'Falta falar de extras.'])->assertOk();
        $this->assertDatabaseHas('help_article_votes', [
            'user_id' => $user->id, 'article' => 'agenda/criar-marcacao', 'useful' => false, 'comment' => 'Falta falar de extras.',
        ]);
        $this->artisan('ajuda:votos')->expectsOutputToContain('Falta falar de extras.')->assertSuccessful();

        $this->postJson($url, ['util' => true, 'comentario' => 'ignorado'])->assertOk();
        $this->assertDatabaseCount('help_article_votes', 1);
        $this->assertDatabaseHas('help_article_votes', ['useful' => true, 'comment' => null]);
        $this->get('/ajuda/agenda/criar-marcacao')->assertOk()->assertSee('data-util="1" aria-pressed="true"', false);

        $this->postJson($url, ['comentario' => 'sem voto'])->assertUnprocessable();
        $this->postJson(route('ajuda.votar', ['agenda', 'nao-existe']), ['util' => true])->assertNotFound();
    }

    public function test_voto_anterior_a_revisao_do_artigo_deixa_de_contar(): void
    {
        $user = $this->staffFixture()['user'];
        $this->actingAs($user);
        $this->travelTo('2026-12-01 10:00');
        $this->postJson(route('ajuda.votar', ['agenda', 'criar-marcacao']), ['util' => true])->assertOk();

        $this->get('/ajuda/agenda/criar-marcacao')->assertOk()->assertDontSee('aria-pressed="true"', false);
    }

    public function test_artigo_abre_antes_de_correr_a_migracao(): void
    {
        $this->actingAs($this->staffFixture()['user']);
        Schema::drop('help_article_votes');

        $this->get('/ajuda/agenda/criar-marcacao')->assertOk()->assertSee('Este artigo foi útil?');
    }

    public function test_artigo_mostra_o_prazo_definido_na_loja(): void
    {
        $fx = $this->staffFixture();
        $this->actingAs($fx['user']);

        CrmSetting::setBookingCancellationNoticeHours(5, (int) $fx['store']->id);
        $this->get('/ajuda/agenda/cancelar-ou-falta')->assertOk()->assertSee('5 horas antes da marcação');
        CrmSetting::setBookingCancellationNoticeHours(0, (int) $fx['store']->id);
        $this->get('/ajuda/agenda/cancelar-ou-falta')->assertOk()->assertSee('até ao início da marcação');
    }

    public function test_prestador_nao_ve_o_artigo_de_cancelar_nem_a_ligacao(): void
    {
        $this->actingAs($this->staffFixture(User::ROLE_PRESTADOR)['user']);

        $this->get('/ajuda/agenda/cancelar-ou-falta')->assertNotFound();
        $this->get('/ajuda/agenda/mudar-estado')->assertOk()
            ->assertSee('Cancelar ou registar uma falta')
            ->assertDontSee('/ajuda/agenda/cancelar-ou-falta');
    }

    public function test_mais_pesquisados_sao_no_maximo_tres(): void
    {
        $this->actingAs($this->staffFixture()['user']);

        $this->assertSame(['Criar uma marcação', 'Cancelar ou registar uma falta', 'Mudar o estado'], $this->mostSearchedTitles());
    }

    public function test_mais_pesquisados_so_tem_artigos_que_o_perfil_ve(): void
    {
        $this->actingAs($this->staffFixture(User::ROLE_PRESTADOR)['user']);

        $this->assertSame(['Criar uma marcação', 'Mudar o estado', 'Guia geral da agenda'], $this->mostSearchedTitles());
    }

    /** @return list<string> */
    private function mostSearchedTitles(): array
    {
        return array_column($this->getJson(route('ajuda.pesquisa'))->assertOk()->json('mais_pesquisados'), 'titulo');
    }
}

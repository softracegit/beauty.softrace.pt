<?php

namespace Tests\Feature\Legal;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\LegalDocument;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\LegalDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Textos legais por organização (com versões) e aceitação dos Termos em cada marcação online.
 */
class LegalDocumentsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{org: Organization, store: Store, admin: User, rececao: User, other: Store} */
    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Pedido Mágico', 'slug' => 'pedido-magico', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Fada Aveiro', 'slug' => 'fada-aveiro']);
        $otherOrg = Organization::query()->create(['name' => 'Outra', 'slug' => 'outra-legal', 'status' => 'active']);
        $other = Store::query()->create(['organization_id' => $otherOrg->id, 'name' => 'Outra Loja', 'slug' => 'outra-loja']);

        $mk = function (string $email, string $role) use ($org, $store): User {
            $u = User::query()->create([
                'name' => $email, 'email' => $email, 'password' => Hash::make('password'),
                'role' => $role, 'organization_id' => $org->id,
            ]);
            Agent::query()->create(['user_id' => $u->id, 'store_id' => $store->id, 'name' => $email, 'status' => Agent::STATUS_ACTIVE]);
            $u->stores()->sync([$store->id]);

            return $u;
        };

        return [
            'org' => $org, 'store' => $store, 'other' => $other,
            'admin' => $mk('admin-legal@test.test', User::ROLE_ADMIN),
            'rececao' => $mk('rececao-legal@test.test', User::ROLE_RECECAO),
        ];
    }

    private function asUser(User $user, Store $store)
    {
        return $this->actingAs($user)->withSession([SetCurrentStore::SESSION_KEY => $store->id]);
    }

    public function test_rascunho_nao_publica_e_publicar_cria_versoes(): void
    {
        $fx = $this->fixture();

        $this->asUser($fx['admin'], $fx['store'])
            ->post(route('definicoes.textos-legais.update'), ['type' => 'terms', 'content' => "# Termos\n\nRascunho", 'action' => 'draft'])
            ->assertRedirect(route('definicoes.textos-legais', ['tipo' => 'terms']));
        $this->assertNull(LegalDocument::current($fx['org']->id, 'terms'));
        $this->assertSame("# Termos\n\nRascunho", LegalDocument::draft($fx['org']->id, 'terms')?->content);

        $this->asUser($fx['admin'], $fx['store'])
            ->post(route('definicoes.textos-legais.update'), ['type' => 'terms', 'content' => "# Termos\n\nVersão um", 'action' => 'publish']);
        $this->asUser($fx['admin'], $fx['store'])
            ->post(route('definicoes.textos-legais.update'), ['type' => 'terms', 'content' => "# Termos\n\nVersão dois", 'action' => 'publish']);

        $current = LegalDocument::current($fx['org']->id, 'terms');
        $this->assertSame(2, $current->version);
        $this->assertStringContainsString('Versão dois', $current->content);
        $this->assertNull(LegalDocument::draft($fx['org']->id, 'terms'), 'Publicar apaga o rascunho');
        $this->assertSame(2, LegalDocument::query()->where('organization_id', $fx['org']->id)->published()->count());

        $this->asUser($fx['admin'], $fx['store'])
            ->get(route('definicoes.textos-legais', ['tipo' => 'terms']))
            ->assertOk()
            ->assertSee('Em vigor: Versão 2')
            ->assertSee('Publicar versão 3');
    }

    public function test_pagina_publica_mostra_o_texto_da_organizacao_da_loja(): void
    {
        $fx = $this->fixture();
        app(LegalDocumentService::class)->publish(
            $fx['org']->id, 'privacy', "# Política\n\nA **Pedido Mágico** trata os dados.\n\n<script>alert(1)</script>", null
        );

        $this->get(route('legal.privacy', ['loja' => $fx['store']->slug]))
            ->assertOk()
            ->assertSee('<strong>Pedido Mágico</strong>', false)
            ->assertSee('Pedido Mágico · Versão 1')
            ->assertDontSee('<script>alert(1)</script>', false);

        // Outra organização, ou sem loja: texto genérico da plataforma.
        $this->get(route('legal.privacy', ['loja' => $fx['other']->slug]))
            ->assertOk()
            ->assertDontSee('Pedido Mágico');
        $this->get(route('legal.privacy'))->assertOk()->assertSee('Responsável pelo tratamento');
    }

    public function test_com_loja_a_pagina_tem_navbar_e_rodape_do_booking(): void
    {
        $fx = $this->fixture();

        foreach (['legal.terms', 'legal.privacy', 'legal.cookies'] as $route) {
            $this->get(route($route, ['loja' => $fx['store']->slug]))
                ->assertOk()
                ->assertSee('booking-navbar', false)
                ->assertSee('booking-legal-footer', false)
                ->assertDontSee('booking-summary', false)
                ->assertSee(route('booking.index', ['store' => $fx['store']->slug], false), false);
        }

        // Publicado pela organização: também com a navbar.
        app(LegalDocumentService::class)->publish($fx['org']->id, 'terms', '# Termos da loja', null);
        $this->get(route('legal.terms', ['loja' => $fx['store']->slug]))
            ->assertOk()
            ->assertSee('Termos da loja')
            ->assertSee('booking-navbar', false);

        // Sem loja: página simples.
        $this->get(route('legal.terms'))
            ->assertOk()
            ->assertDontSee('booking-navbar', false)
            ->assertSee('legal-nav', false);
    }

    public function test_so_admin_edita_e_nao_ve_versoes_de_outra_organizacao(): void
    {
        $fx = $this->fixture();
        $foreign = app(LegalDocumentService::class)->publish($fx['other']->organization_id, 'terms', '# Outros termos', null);

        $res = $this->asUser($fx['rececao'], $fx['store'])->get(route('definicoes.textos-legais'));
        $this->assertNotSame(200, $res->status());

        $this->asUser($fx['admin'], $fx['store'])
            ->get(route('definicoes.textos-legais.versao', $foreign))
            ->assertNotFound();
    }

    public function test_marcacao_sem_pagamento_exige_aceitacao_dos_termos(): void
    {
        $fx = $this->fixture();

        $this->postJson(route('booking.confirm.without_payment', ['store' => $fx['store']->slug]), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['accept_terms']);
    }

    public function test_aceitacao_fica_no_booking_antes_de_pagar_com_a_versao_em_vigor(): void
    {
        $fx = $this->fixture();
        $svc = app(LegalDocumentService::class);
        $terms = $svc->publish($fx['org']->id, 'terms', '# Termos v1', null);
        $privacy = $svc->publish($fx['org']->id, 'privacy', '# Privacidade v1', null);

        $booking = Booking::query()->create([
            'store_id' => $fx['store']->id,
            'public_id' => (string) \Illuminate\Support\Str::ulid(),
            'total_price' => 30, 'paid_amount' => 5, 'remaining_amount' => 25, 'deposit_percent_used' => 17,
            'payment_status' => Booking::PAYMENT_PENDING,
            'request_payload' => [],
        ]);
        $url = route('booking.payment.accept_terms', ['store' => $fx['store']->slug]);

        $this->postJson($url, ['booking_public_id' => $booking->public_id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['accept_terms']);

        $this->postJson($url, ['booking_public_id' => $booking->public_id, 'accept_terms' => true])->assertOk();
        $booking->refresh();
        $this->assertNotNull($booking->legal_accepted_at);
        $this->assertSame($terms->id, (int) $booking->legal_terms_document_id);
        $this->assertSame($privacy->id, (int) $booking->legal_privacy_document_id);

        // Uma versão nova não altera o que já foi aceite.
        $svc->publish($fx['org']->id, 'terms', '# Termos v2', null);
        $this->postJson($url, ['booking_public_id' => $booking->public_id, 'accept_terms' => true])->assertOk();
        $this->assertSame($terms->id, (int) $booking->fresh()->legal_terms_document_id);

        // O Booking de outra loja não aceita pelo link desta.
        $this->postJson(route('booking.payment.accept_terms', ['store' => $fx['other']->slug]), [
            'booking_public_id' => $booking->public_id, 'accept_terms' => true,
        ])->assertStatus(403);
    }
}

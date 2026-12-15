<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Client;
use App\Models\ClientWalletTransaction;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\ClientWalletService;
use App\Services\Dashboard\ClientesCreditosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Dashboard Clientes → «Créditos dos clientes»: quem tem, quem já teve e o reembolso em € (só admin). */
class ClientesCreditosTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Store $store;

    private User $admin;

    private ClientWalletService $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::query()->create(['name' => 'Org CR', 'slug' => 'org-cr', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $this->org->id, 'name' => 'Loja CR', 'slug' => 'loja-cr']);
        $this->admin = $this->staff('Ana Admin', 'admin-cr@test.test', User::ROLE_ADMIN);
        $this->wallet = app(ClientWalletService::class);
    }

    private function staff(string $name, string $email, string $role): User
    {
        $user = User::query()->create([
            'name' => $name, 'email' => $email, 'password' => Hash::make('password'),
            'role' => $role, 'organization_id' => $this->org->id,
        ]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $this->store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$this->store->id]);

        return $user;
    }

    private function cliente(string $name, string $phone): Client
    {
        return Client::query()->create([
            'store_id' => $this->store->id, 'organization_id' => $this->org->id, 'name' => $name,
            'phone' => $phone, 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function method(): string
    {
        return (string) array_key_first(Sale::paymentMethods($this->store->id));
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    public function test_lista_quem_tem_creditos_e_quem_ja_teve(): void
    {
        $com = $this->cliente('Carla Créditos', '912000201');
        $this->wallet->credit($com, 2000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'cr-1');
        $this->wallet->debit($com, 500, ClientWalletTransaction::TYPE_DEBIT_BOOKING_CHECKOUT, 'cr-2');

        $teve = $this->cliente('Teresa Teve', '912000202');
        $this->wallet->credit($teve, 1000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'cr-3');
        $this->wallet->debit($teve, 1000, ClientWalletTransaction::TYPE_DEBIT_POS_CHECKOUT, 'cr-4');

        $this->cliente('Nunca Teve', '912000203');

        $data = app(ClientesCreditosService::class)->build($this->org->id);
        $this->assertSame([$com->id], $data['com']->map(fn ($r) => $r->client->id)->all());
        $this->assertSame(1500, $data['com'][0]->saldo_cents);
        $this->assertSame(500, $data['com'][0]->usado_cents);
        $this->assertNotNull($data['com'][0]->proxima_expiracao);
        $this->assertSame([$teve->id], $data['tiveram']->map(fn ($r) => $r->client->id)->all());
        $this->assertSame(1500, $data['totais']['saldo_cents']);

        $this->as($this->admin)->get(route('dashboard.clientes', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('Créditos dos clientes')
            ->assertSee('Carla Créditos')
            ->assertSee('Teresa Teve')
            ->assertSee('id="crRefundModal"', false);
    }

    public function test_admin_reembolsa_e_tira_os_creditos(): void
    {
        $client = $this->cliente('Rita Reembolso', '912000211');
        $this->wallet->credit($client, 2000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'cr-10');

        $url = route('dashboard.clientes.creditos.reembolso', ['client' => $client]);
        $payload = ['amount' => '12.50', 'method' => $this->method(), 'note' => 'Devolvido ao balcão', 'token' => 'tok-1'];
        $this->as($this->admin)->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        // Duplo clique / reenvio do mesmo formulário: não tira duas vezes.
        $this->as($this->admin)->post($url, $payload)->assertRedirect();

        $this->assertSame(750, (int) $client->fresh()->wallet_balance_cents);
        $refunds = ClientWalletTransaction::query()->where('type', ClientWalletTransaction::TYPE_DEBIT_REFUND)->get();
        $this->assertCount(1, $refunds);
        $this->assertSame(-1250, (int) $refunds[0]->amount_cents);
        $this->assertSame($this->admin->id, (int) $refunds[0]->created_by_user_id);
        $this->assertSame('Devolvido ao balcão', $refunds[0]->metadata['note'] ?? null);
        $this->assertStringNotContainsString('balcão', (string) $refunds[0]->description);

        $data = app(ClientesCreditosService::class)->build($this->org->id);
        $this->assertSame(1250, $data['com'][0]->reembolsado_cents);
    }

    public function test_reembolso_fica_no_historico_da_cliente(): void
    {
        $client = $this->cliente('Lara Log', '912000241');
        $this->wallet->credit($client, 2000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'cr-40');

        $this->as($this->admin)->post(route('dashboard.clientes.creditos.reembolso', ['client' => $client]), [
            'amount' => '20', 'method' => $this->method(), 'note' => 'Transferência', 'token' => 'tok-40',
        ])->assertRedirect();

        $log = \App\Models\Activity::query()->where('event', 'creditos_reembolso')->where('subject_id', $client->id)->first();
        $this->assertNotNull($log);
        $this->assertContains('Valor devolvido: 20,00 €', $log->properties['alteracoes']);
        $this->assertContains('Créditos que ficam: 0,00 €', $log->properties['alteracoes']);
        $this->assertSame($this->admin->id, (int) $log->causer_id);
    }

    public function test_nao_reembolsa_mais_do_que_o_saldo(): void
    {
        $client = $this->cliente('Sara Saldo', '912000221');
        $this->wallet->credit($client, 1000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'cr-20');

        $this->as($this->admin)->post(route('dashboard.clientes.creditos.reembolso', ['client' => $client]), [
            'amount' => '10.01', 'method' => $this->method(), 'token' => 'tok-2',
        ])->assertRedirect()->assertSessionHasErrors('creditos');

        $this->assertSame(1000, (int) $client->fresh()->wallet_balance_cents);
    }

    public function test_so_o_admin_reembolsa(): void
    {
        $client = $this->cliente('Rute Rececao', '912000231');
        $this->wallet->credit($client, 1000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'cr-30');
        $rececao = $this->staff('Rui Receção', 'rececao-cr@test.test', User::ROLE_RECECAO);

        $response = $this->as($rececao)->post(route('dashboard.clientes.creditos.reembolso', ['client' => $client]), [
            'amount' => '5', 'method' => $this->method(), 'token' => 'tok-3',
        ]);
        $this->assertContains($response->status(), [302, 403]);
        $this->assertSame(1000, (int) $client->fresh()->wallet_balance_cents);

        $page = $this->as($rececao)->get(route('dashboard.clientes', ['periodo' => 'mes']));
        if ($page->status() === 200) {
            $page->assertSee('Rute Rececao')->assertDontSee('id="crRefundModal"', false);
        }
    }

    public function test_ficha_mostra_creditos_movimentos_e_reembolsa(): void
    {
        $client = $this->cliente('Rita Ficha', '912000250');
        $event = \App\Models\CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $client->id, 'event_type' => \App\Models\CalendarEvent::TYPE_MARCACAO,
            'status' => \App\Models\CalendarEvent::STATUS_CANCELADO, 'title' => 'Marcação',
            'start_at' => now()->addDay()->setTime(10, 0), 'end_at' => now()->addDay()->setTime(11, 0),
        ]);
        $this->wallet->credit($client, 3000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'fi-1', ['calendar_event_id' => $event->id]);
        $this->wallet->debit($client, 1000, ClientWalletTransaction::TYPE_DEBIT_POS_CHECKOUT, 'fi-2');

        $cr = app(ClientesCreditosService::class)->forClient($client->fresh());
        $this->assertSame(2000, $cr['saldo_cents']);
        $this->assertSame(3000, $cr['recebido_cents']);
        $this->assertSame(1000, $cr['usado_cents']);
        $this->assertSame(0, $cr['reembolsado_cents']);
        $this->assertSame('Usado na loja', $cr['ultimo']->label);
        $origem = $cr['movimentos']->firstWhere('label', 'Cancelamento dentro do prazo');
        $this->assertSame($event->id, $origem->event->id);
        $this->assertStringContainsString('?event='.$event->id, $origem->agenda_url);

        $this->actingAs($this->admin);
        $html = view('clientes.partials.creditos', ['errors' => new \Illuminate\Support\ViewErrorBag, 
            'cr' => $cr, 'cliente' => $client, 'canRefundCredits' => true, 'refundMethods' => Sale::paymentMethods($this->store->id),
        ])->render();
        $this->assertStringContainsString('20,00 €', $html);
        $this->assertStringContainsString('Ver movimentos e marcações (2)', $html);
        $this->assertStringContainsString('fichaCrRefundModal', $html);
        $this->assertStringContainsString('name="voltar" value="ficha"', $html);
        // Receção: vê, mas não reembolsa.
        $html = view('clientes.partials.creditos', ['errors' => new \Illuminate\Support\ViewErrorBag, 'cr' => $cr, 'cliente' => $client, 'canRefundCredits' => false, 'refundMethods' => []])->render();
        $this->assertStringNotContainsString('fichaCrRefundModal', $html);

        // Reembolso a partir da ficha volta para a ficha.
        $this->as($this->admin)->post(route('dashboard.clientes.creditos.reembolso', ['client' => $client]), [
            'amount' => '5', 'method' => $this->method(), 'token' => 'fi-tok', 'voltar' => 'ficha',
        ])->assertRedirect(route('clientes.show', $client).'#ficha-creditos');
        $cr = app(ClientesCreditosService::class)->forClient($client->fresh());
        $this->assertSame(1500, $cr['saldo_cents']);
        $this->assertSame(500, $cr['reembolsado_cents']);

        $vazio = $this->cliente('Sem Créditos', '912000251');
        $html = view('clientes.partials.creditos', ['errors' => new \Illuminate\Support\ViewErrorBag, 
            'cr' => app(ClientesCreditosService::class)->forClient($vazio), 'cliente' => $vazio, 'canRefundCredits' => true, 'refundMethods' => [],
        ])->render();
        $this->assertStringContainsString('Sem créditos.', $html);
    }
}

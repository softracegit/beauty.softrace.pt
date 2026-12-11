<?php

namespace Tests\Feature\Wallet;

use App\Models\Client;
use App\Models\ClientWalletTransaction;
use App\Models\Organization;
use App\Models\Store;
use App\Services\ClientWalletService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Validade de 12 meses no crédito de cancelamento: gasta-se primeiro o que expira mais cedo e,
 * no fim da validade, o que sobrar fica registado como «Crédito expirado».
 */
class WalletCreditExpiryTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private ClientWalletService $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-01-10 12:00:00', 'UTC'));
        $org = Organization::query()->create(['name' => 'Org Wallet', 'slug' => 'org-wallet', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Wallet', 'slug' => 'loja-wallet']);
        $this->client = Client::query()->create(['store_id' => $store->id, 'name' => 'Cliente Wallet', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
        $this->wallet = app(ClientWalletService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cancelCredit(int $cents, string $key): ClientWalletTransaction
    {
        return $this->wallet->credit($this->client, $cents, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, $key);
    }

    public function test_credito_de_cancelamento_vale_12_meses_e_outros_nao_expiram(): void
    {
        $cancel = $this->cancelCredit(500, 'c1');
        $topup = $this->wallet->credit($this->client, 1000, ClientWalletTransaction::TYPE_CREDIT_MANUAL_TOPUP, 't1');

        $this->assertSame('2027-01-10', $cancel->expires_at->format('Y-m-d'));
        $this->assertSame(500, $cancel->remaining_cents);
        $this->assertNull($topup->expires_at);
    }

    public function test_gasta_primeiro_o_que_expira_e_expira_so_o_que_sobra(): void
    {
        $topup = $this->wallet->credit($this->client, 1000, ClientWalletTransaction::TYPE_CREDIT_MANUAL_TOPUP, 't1');
        $cancel = $this->cancelCredit(500, 'c1');

        // Gasta 3 €: sai do crédito de cancelamento (expira), não do carregamento.
        $this->wallet->debit($this->client, 300, ClientWalletTransaction::TYPE_DEBIT_POS_CHECKOUT, 'd1');
        $this->assertSame(200, $cancel->fresh()->remaining_cents);
        $this->assertSame(1000, $topup->fresh()->remaining_cents);

        // Ainda dentro da validade: nada expira.
        Artisan::call('wallet:expire-credits');
        $this->assertSame(1200, $this->client->fresh()->wallet_balance_cents);

        // Passados 12 meses: expiram os 2 € que sobravam; o carregamento fica.
        Carbon::setTestNow(Carbon::parse('2027-01-11 03:00:00', 'UTC'));
        Artisan::call('wallet:expire-credits');
        Artisan::call('wallet:expire-credits'); // idempotente

        $this->assertSame(1000, $this->client->fresh()->wallet_balance_cents);
        $this->assertSame(0, $cancel->fresh()->remaining_cents);
        $expired = ClientWalletTransaction::query()->where('type', ClientWalletTransaction::TYPE_DEBIT_CREDIT_EXPIRED)->get();
        $this->assertCount(1, $expired);
        $this->assertSame(-200, $expired->first()->amount_cents);
        $this->assertStringContainsString('Crédito expirado', $expired->first()->description);

        // O saldo em cache continua a bater certo com o histórico.
        $this->assertSame(1000, $this->wallet->getLedgerBalanceCents($this->client->fresh()));
    }

    public function test_cliente_ve_a_validade_na_carteira_do_booking(): void
    {
        $this->cancelCredit(500, 'c1');

        $credits = $this->wallet->expiringCredits($this->client);
        $this->assertCount(1, $credits);
        $this->assertSame(
            'Válido até 10/01/2027: 5,00 €',
            __('booking.account.wallet_expires_line', [
                'amount' => '5,00 €',
                'date' => $credits->first()->expires_at->format('d/m/Y'),
            ])
        );
    }
}

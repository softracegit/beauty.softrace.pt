<?php

namespace Tests\Feature\Booking;

use App\Models\BookingSavedCard;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Support\DepositPolicy;
use App\Support\StripeCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/** Booking → Conta → Definições → Cartões: definir principal e remover (o Stripe é simulado). */
class BookingAccountSavedCardsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $user;

    private Client $client;

    /** @var array<string, array{0: int, 1: array}> resposta do Stripe por "MÉTODO caminho" */
    private array $stripe = [];

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::query()->create(['name' => 'Org BC', 'slug' => 'org-bc', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja BC', 'slug' => 'loja-bc', 'timezone' => 'Europe/Lisbon']);
        StripeCredentials::setEnabled(true, $this->store->id);
        StripeCredentials::setPublishableKey('pk_test_x', $this->store->id);
        StripeCredentials::setSecretKey('sk_test_x', $this->store->id);
        StripeCredentials::setWebhookSecret('whsec_x', $this->store->id);
        DepositPolicy::setForStore(['booking_enabled' => true, 'who_pays' => DepositPolicy::WHO_ALL], $this->store->id);

        $this->client = Client::query()->create([
            'store_id' => $this->store->id, 'name' => 'Cliente BC', 'type' => Client::TYPE_POTENCIAL_CLIENTE, 'stripe_customer_id' => 'cus_bc',
        ]);
        $this->user = User::query()->create([
            'name' => 'Cliente BC', 'email' => 'cliente-bc@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE, 'client_id' => $this->client->id,
        ]);

        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface
        {
            public function __construct(private BookingAccountSavedCardsTest $test) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                [$code, $body] = $this->test->stripeResponse(strtoupper($method).' '.parse_url($absUrl, PHP_URL_PATH));

                return [json_encode($body), $code, []];
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    /** @return array{0: int, 1: array} */
    public function stripeResponse(string $key): array
    {
        $this->calls[] = $key;

        return $this->stripe[$key] ?? [404, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such object']]];
    }

    private function card(string $pm, bool $default = false): BookingSavedCard
    {
        return BookingSavedCard::query()->create([
            'client_id' => $this->client->id, 'stripe_customer_id' => 'cus_bc', 'stripe_payment_method_id' => $pm,
            'brand' => 'visa', 'last4' => substr($pm, -4), 'exp_month' => 1, 'exp_year' => 2031, 'is_default' => $default,
        ]);
    }

    private function pm(string $id, ?string $customer): array
    {
        return [200, ['id' => $id, 'object' => 'payment_method', 'type' => 'card', 'customer' => $customer, 'card' => ['brand' => 'visa', 'last4' => '4242']]];
    }

    private function url(string $name, BookingSavedCard $card): string
    {
        return route($name, ['store' => $this->store->slug, 'card' => $card->id]);
    }

    public function test_define_cartao_principal(): void
    {
        $a = $this->card('pm_aaaa', true);
        $b = $this->card('pm_bbbb');
        $this->stripe['GET /v1/payment_methods/pm_bbbb'] = $this->pm('pm_bbbb', 'cus_bc');
        $this->stripe['POST /v1/customers/cus_bc'] = [200, ['id' => 'cus_bc', 'object' => 'customer']];

        $this->actingAs($this->user)->postJson($this->url('booking.conta.cards.default', $b))
            ->assertOk()->assertJsonPath('success', true);

        $this->assertTrue((bool) $b->fresh()->is_default);
        $this->assertFalse((bool) $a->fresh()->is_default);
        $this->assertContains('POST /v1/customers/cus_bc', $this->calls);
    }

    public function test_remove_cartao(): void
    {
        $a = $this->card('pm_aaaa', true);
        $b = $this->card('pm_bbbb');
        $this->stripe['GET /v1/payment_methods/pm_aaaa'] = $this->pm('pm_aaaa', 'cus_bc');
        $this->stripe['POST /v1/payment_methods/pm_aaaa/detach'] = $this->pm('pm_aaaa', null);
        $this->stripe['POST /v1/customers/cus_bc'] = [200, ['id' => 'cus_bc', 'object' => 'customer']];

        $this->actingAs($this->user)->deleteJson($this->url('booking.conta.cards.destroy', $a))
            ->assertOk()->assertJsonPath('success', true)->assertJsonCount(1, 'cards');

        $this->assertNotNull($a->fresh()->detached_at);
        $this->assertTrue((bool) $b->fresh()->is_default);
        $this->assertContains('POST /v1/payment_methods/pm_aaaa/detach', $this->calls);
    }

    public function test_cartao_que_o_stripe_ja_nao_tem_e_removido_da_lista(): void
    {
        // Registado sem a cliente ter marcado «guardar» (o Stripe não o associou).
        $solto = $this->card('pm_solto');
        $this->stripe['GET /v1/payment_methods/pm_solto'] = $this->pm('pm_solto', null);

        $this->actingAs($this->user)->deleteJson($this->url('booking.conta.cards.destroy', $solto))
            ->assertOk()->assertJsonPath('success', true);
        $this->assertNotNull($solto->fresh()->detached_at);
        $this->assertNotContains('POST /v1/payment_methods/pm_solto/detach', $this->calls);

        $outro = $this->card('pm_outro');
        $this->stripe['GET /v1/payment_methods/pm_outro'] = $this->pm('pm_outro', null);
        $this->actingAs($this->user)->postJson($this->url('booking.conta.cards.default', $outro))
            ->assertStatus(422)
            ->assertJsonPath('message', __('booking.validation.card_no_longer_saved'))
            ->assertJsonCount(0, 'cards');
        $this->assertNotNull($outro->fresh()->detached_at);
    }

    public function test_nao_mexe_em_cartao_de_outra_cliente(): void
    {
        $outra = Client::query()->create(['store_id' => $this->store->id, 'name' => 'Outra', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
        $alheio = BookingSavedCard::query()->create([
            'client_id' => $outra->id, 'stripe_customer_id' => 'cus_x', 'stripe_payment_method_id' => 'pm_x', 'brand' => 'visa', 'last4' => '1111',
        ]);

        $this->actingAs($this->user)->deleteJson($this->url('booking.conta.cards.destroy', $alheio))->assertStatus(404);
        $this->assertNull($alheio->fresh()->detached_at);
        $this->assertSame([], $this->calls);
    }
}

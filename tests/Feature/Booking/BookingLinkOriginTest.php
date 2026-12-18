<?php

namespace Tests\Feature\Booking;

use App\Models\Agent;
use App\Models\Booking;
use App\Models\BookingSlotHold;
use App\Models\BookingSmsActionLink;
use App\Models\CalendarEvent;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Services\StripePaymentIntentFetcher;
use App\Support\ActivityLogMarcacaoOrigin;
use App\Support\DepositPolicy;
use App\Support\StripeCredentials;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\PaymentIntent;
use Tests\TestCase;

/**
 * Link por onde a cliente chegou ao booking (geral / técnica), gravado na marcação com e sem pagamento.
 */
class BookingLinkOriginTest extends TestCase
{
    use RefreshDatabase;

    private string $tz = 'Europe/Lisbon';

    private Store $store;

    private Agent $ana;

    private Agent $bia;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-21 08:00:00', $this->tz)->utc());
        Notification::fake();
        Mail::fake();
        Cache::flush();

        $org = Organization::query()->create(['name' => 'Org Link', 'slug' => 'org-link', 'status' => 'active']);
        $this->store = Store::query()->create([
            'organization_id' => $org->id, 'name' => 'Loja Link', 'slug' => 'loja-link',
            'timezone' => $this->tz, 'weekly_schedule' => Store::defaultWeeklySchedule(),
        ]);
        $category = Category::query()->create(['organization_id' => $org->id, 'store_id' => $this->store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $this->service = Service::query()->create([
            'organization_id' => $org->id, 'store_id' => $this->store->id, 'category_id' => $category->id,
            'name' => 'Manicure', 'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $this->ana = $this->tecnica($org, 'Ana', 'ana');
        $this->bia = $this->tecnica($org, 'Bia', 'bia');
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tecnica(Organization $org, string $name, string $slug): Agent
    {
        $user = User::query()->create([
            'name' => $name, 'email' => $slug.'-link@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR, 'organization_id' => $org->id,
        ]);
        $agent = Agent::query()->create([
            'user_id' => $user->id, 'store_id' => $this->store->id, 'name' => $name, 'booking_slug' => $slug,
            'status' => Agent::STATUS_ACTIVE, 'visible_in_booking' => true, 'visible_in_agenda' => true,
        ]);
        $agent->services()->sync([$this->service->id]);

        return $agent;
    }

    private function abrirGeral(): void
    {
        $this->get(route('booking.index', ['store' => $this->store->slug]))->assertOk();
    }

    private function abrirTecnica(Agent $agent): void
    {
        $this->get(route('booking.agent', ['store' => $this->store->slug, 'agent' => $agent->booking_slug]))->assertOk();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $token = 'sessao-cliente-link-1234';
        $escolha = [
            'date' => '2026-10-21', 'time' => '10:00', 'agent_id' => (string) $this->ana->id,
            'services' => [['id' => $this->service->id]],
        ];
        $this->postJson(route('booking.slot_hold.acquire', ['store' => $this->store->slug]), $escolha + ['hold_session_token' => $token])->assertOk();
        $hold = BookingSlotHold::query()->latest('id')->firstOrFail();

        return [
            'name' => 'Cliente Link', 'email' => 'cliente-link@test.test', 'phone' => '+351912345678',
            'slot_hold_public_id' => $hold->public_id, 'slot_hold_token' => $token, 'accept_terms' => '1',
            // O browser não pode escolher a origem.
            'link_origin' => ['link' => 'tecnica', 'agent_id' => $this->bia->id],
        ] + $escolha;
    }

    private function confirmarSemPagamento(): CalendarEvent
    {
        DepositPolicy::setForStore(['booking_enabled' => false, 'who_pays' => DepositPolicy::WHO_NONE], $this->store->id);
        $this->postJson(route('booking.confirm.without_payment', ['store' => $this->store->slug]), $this->payload())
            ->assertOk()->assertJson(['success' => true]);

        return CalendarEvent::query()->sole();
    }

    private function iniciarPagamento(): Booking
    {
        DepositPolicy::setForStore(['booking_enabled' => true, 'who_pays' => DepositPolicy::WHO_ALL], $this->store->id);
        StripeCredentials::setEnabled(true, $this->store->id);
        StripeCredentials::setPublishableKey('pk_test_x', $this->store->id);
        StripeCredentials::setSecretKey('sk_test_x', $this->store->id);
        StripeCredentials::setWebhookSecret('whsec_x', $this->store->id);
        ApiRequestor::setHttpClient(new class implements ClientInterface
        {
            private int $amount = 0;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                // POST cria o pagamento; GET (passo final do browser) devolve-o já pago.
                $this->amount = (int) ($params['amount'] ?? $this->amount);

                return [json_encode([
                    'id' => 'pi_link_origin', 'object' => 'payment_intent', 'client_secret' => 'pi_link_origin_secret',
                    'amount' => $this->amount, 'currency' => 'eur', 'payment_method_types' => ['card'],
                    'status' => strtolower($method) === 'get' ? 'succeeded' : 'requires_payment_method',
                ]), 200, []];
            }
        });
        $this->postJson(route('booking.payment.intent', ['store' => $this->store->slug]), $this->payload())->assertOk();

        $this->app->instance(StripePaymentIntentFetcher::class, new class extends StripePaymentIntentFetcher
        {
            public function retrieve(int $storeId, string $paymentIntentId): PaymentIntent
            {
                $booking = Booking::query()->where('stripe_payment_intent_id', $paymentIntentId)->firstOrFail();

                return PaymentIntent::constructFrom([
                    'id' => $paymentIntentId, 'object' => 'payment_intent', 'status' => 'succeeded',
                    'amount' => (int) round(((float) $booking->paid_amount) * 100), 'currency' => 'eur',
                    'payment_method_types' => ['card'],
                ]);
            }
        });

        return Booking::query()->sole();
    }

    /** A cliente fechou a página: a tarefa agendada cria a marcação, já sem a sessão. */
    private function concluirEmSegundoPlano(Booking $booking): CalendarEvent
    {
        $this->app['session']->flush();
        $booking->update(['payment_status' => Booking::PAYMENT_PAID]);
        $this->travel(4)->minutes();
        Artisan::call('booking:finalize-paid-without-appointment');

        return CalendarEvent::query()->sole();
    }

    private function assertOrigem(CalendarEvent $event, ?string $link, ?Agent $agent): void
    {
        $this->assertSame($link, $event->booking_link);
        $this->assertSame($agent?->id, $event->booking_link_agent_id);
        $this->assertSame(ActivityLogMarcacaoOrigin::ONLINE, $event->marcacao_source);
    }

    public function test_sem_pagamento_link_geral(): void
    {
        $this->abrirGeral();
        $this->assertOrigem($this->confirmarSemPagamento(), 'geral', null);
    }

    public function test_sem_pagamento_link_da_tecnica(): void
    {
        $this->abrirTecnica($this->ana);
        $this->assertOrigem($this->confirmarSemPagamento(), 'tecnica', $this->ana);
    }

    public function test_conta_o_ultimo_link_aberto(): void
    {
        $this->abrirGeral();
        $this->abrirTecnica($this->bia);
        $this->abrirTecnica($this->ana);
        $this->assertOrigem($this->confirmarSemPagamento(), 'tecnica', $this->ana);
    }

    public function test_link_geral_depois_do_link_da_tecnica(): void
    {
        $this->abrirTecnica($this->ana);
        $this->abrirGeral();
        $this->assertOrigem($this->confirmarSemPagamento(), 'geral', null);
    }

    public function test_sem_link_aberto_fica_sem_registo_e_ignora_o_que_o_browser_envia(): void
    {
        $this->assertOrigem($this->confirmarSemPagamento(), null, null);
    }

    public function test_com_pagamento_a_origem_segue_no_booking_mesmo_sem_sessao(): void
    {
        $this->abrirTecnica($this->ana);
        $booking = $this->iniciarPagamento();
        $this->assertSame(['link' => 'tecnica', 'agent_id' => $this->ana->id], $booking->request_payload['link_origin']);

        $this->assertOrigem($this->concluirEmSegundoPlano($booking), 'tecnica', $this->ana);
    }

    public function test_com_pagamento_concluido_no_browser(): void
    {
        $this->abrirGeral();
        $booking = $this->iniciarPagamento();
        // Abriu outro link já depois de iniciar o pagamento: conta o que estava aberto quando pagou.
        $this->abrirTecnica($this->bia);
        $this->postJson(route('booking.payment.complete', ['store' => $this->store->slug]), [
            'booking_public_id' => $booking->public_id, 'payment_intent_id' => $booking->stripe_payment_intent_id,
        ])->assertOk();

        $this->assertOrigem(CalendarEvent::query()->sole(), 'geral', null);
    }

    public function test_com_pagamento_sem_link_fica_sem_registo(): void
    {
        $this->assertOrigem($this->concluirEmSegundoPlano($this->iniciarPagamento()), null, null);
    }

    public function test_tecnica_apagada_durante_o_pagamento_nao_impede_a_marcacao(): void
    {
        $this->abrirTecnica($this->bia);
        $booking = $this->iniciarPagamento();
        $this->bia->delete();

        $this->assertOrigem($this->concluirEmSegundoPlano($booking), 'tecnica', null);
    }

    public function test_cancelar_pelo_link_do_sms_grava_que_foi_a_cliente(): void
    {
        $client = Client::query()->create([
            'organization_id' => $this->store->organization_id, 'store_id' => $this->store->id,
            'name' => 'Cliente SMS', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $start = Carbon::parse('2026-11-20 10:00', $this->tz)->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $client->id, 'user_id' => $this->ana->user_id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        BookingSmsActionLink::query()->create([
            'token' => 'tokenlink1', 'calendar_event_id' => $event->id,
            'channel' => BookingSmsActionLink::CHANNEL_SMS, 'expires_at' => now()->addDays(40),
        ]);

        $this->post(route('booking.sms.cancel', ['token' => 'tokenlink1']), ['cancellation_reason' => 'Tive um imprevisto no trabalho'])->assertOk();

        $event->refresh();
        $this->assertSame(CalendarEvent::STATUS_CANCELADO, $event->status);
        $this->assertSame(CalendarEvent::CANCELLED_BY_CLIENT, $event->cancelled_by);
    }
}

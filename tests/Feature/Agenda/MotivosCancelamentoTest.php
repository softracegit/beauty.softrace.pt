<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Store;
use App\Models\TerminalReason;
use App\Models\User;
use App\Services\AppointmentReactivationService;
use App\Services\DepositRequirementService;
use App\Support\MarcacaoTerminalReasons;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Motivos de cancelamento e falta nas Definições, e a regra «nunca conta como falta» no cancelamento da agenda.
 */
class MotivosCancelamentoTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Store $store;

    private User $admin;

    private User $rececao;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        // Marcação às 15:00, prazo de 3 h: às 13:00 já está fora do prazo.
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());
        $this->org = Organization::query()->create(['name' => 'Org Motivos', 'slug' => 'org-motivos', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $this->org->id, 'name' => 'Loja Motivos', 'slug' => 'loja-motivos', 'timezone' => 'Europe/Lisbon']);
        CrmSetting::setInt(CrmSetting::KEY_BOOKING_CANCELLATION_NOTICE_HOURS, 3, $this->store->id);
        $this->admin = $this->user('Admin', User::ROLE_ADMIN);
        $this->rececao = $this->user('Receção', User::ROLE_RECECAO);
        $this->client = Client::query()->create([
            'organization_id' => $this->org->id, 'store_id' => $this->store->id, 'name' => 'Cliente Motivos', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create([
            'name' => $name, 'email' => Str::slug($name).'-motivos@test.test', 'password' => Hash::make('password'),
            'role' => $role, 'organization_id' => $this->org->id,
        ]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $this->store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$this->store->id]);

        return $user;
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    /** Marcação às 15:00 com 20 € de pré-pagamento. */
    private function marcacaoPaga(): CalendarEvent
    {
        $start = Carbon::parse('2026-06-15 15:00', 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $this->client->id, 'user_id' => $this->rececao->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'calendar_event_id' => $event->id,
            'client_id' => $this->client->id, 'total_price' => 100, 'paid_amount' => 20, 'remaining_amount' => 80,
            'deposit_percent_used' => 20, 'payment_status' => Booking::PAYMENT_PAID, 'request_payload' => [],
        ]);

        return $event;
    }

    private function cancelar(CalendarEvent $event, array $payload)
    {
        return $this->as($this->rececao)->postJson(route('agenda.events.status', $event), ['status' => CalendarEvent::STATUS_CANCELADO] + $payload);
    }

    private function motivo(string $name, string $status = CalendarEvent::STATUS_CANCELADO): TerminalReason
    {
        TerminalReason::ensureDefaultsForOrganization($this->org->id);

        return TerminalReason::query()->where('organization_id', $this->org->id)->where('status', $status)->where('name', $name)->firstOrFail();
    }

    private function faltasQueContam(): int
    {
        return app(DepositRequirementService::class)->countIncidents($this->client, 12);
    }

    public function test_predefinidos_e_opcoes_da_agenda(): void
    {
        $opcoes = MarcacaoTerminalReasons::agendaOptions($this->org->id);

        $this->assertSame(MarcacaoTerminalReasons::CANCELADO, array_column($opcoes['cancelado'], 'label'));
        $this->assertSame(MarcacaoTerminalReasons::FALTOU, array_column($opcoes['faltou'], 'label'));
        $porNome = array_column($opcoes['cancelado'], null, 'label');
        $this->assertTrue($porNome['Marcação duplicada']['waives']);
        $this->assertTrue($porNome['Marcação duplicada']['correction']);
        $this->assertFalse($porNome['Cliente pediu para cancelar']['waives']);
        $this->assertFalse($porNome['Outra razão']['waives']);
        $this->assertNotContains(true, array_column($opcoes['faltou'], 'waives')); // uma falta conta sempre

        $this->as($this->rececao)->get(route('agenda.index'))->assertOk()->assertSee('Marca\\u00e7\\u00e3o duplicada', false);
    }

    public function test_correcao_fora_do_prazo_nao_conta_devolve_creditos_e_nao_pergunta_quem(): void
    {
        $event = $this->marcacaoPaga();

        $this->cancelar($event, ['cancellation_reason' => 'Marcação duplicada'])->assertOk();

        $event->refresh();
        $this->assertSame(CalendarEvent::STATUS_CANCELADO, $event->status);
        $this->assertSame($this->motivo('Marcação duplicada')->id, $event->terminal_reason_id);
        $this->assertNull($event->cancelled_by);
        $this->assertTrue($event->avisou_dentro_prazo);
        $this->assertNotNull($event->incident_waived_at);
        $this->assertSame($this->rececao->id, $event->incident_waived_by_user_id);
        $this->assertSame(2000, $this->client->fresh()->wallet_balance_cents);
        $this->assertSame(0, $this->faltasQueContam());
    }

    public function test_motivo_que_nunca_conta_vale_tambem_quando_a_cliente_cancela(): void
    {
        $motivo = TerminalReason::query()->create([
            'organization_id' => $this->org->id, 'status' => CalendarEvent::STATUS_CANCELADO, 'name' => 'Técnica doente',
            'never_counts_as_incident' => true, 'sort_order' => 99,
        ]);
        $event = $this->marcacaoPaga();

        $this->cancelar($event, ['cancellation_reason' => 'Técnica doente', 'cancelled_by' => 'cliente'])->assertOk();

        $event->refresh();
        $this->assertSame($motivo->id, $event->terminal_reason_id);
        $this->assertSame('cliente', $event->cancelled_by);
        $this->assertFalse((bool) $event->notice_overridden);
        $this->assertSame(CalendarEvent::CANCEL_CHANNEL_AGENDA, $event->cancellation_channel);
        $this->assertSame(2000, $this->client->fresh()->wallet_balance_cents);
        $this->assertSame(0, $this->faltasQueContam());
    }

    public function test_motivo_que_segue_o_prazo_conta_como_falta_e_pede_quem_cancelou(): void
    {
        $event = $this->marcacaoPaga();

        $this->cancelar($event, ['cancellation_reason' => 'Cliente pediu para cancelar'])
            ->assertStatus(422)->assertJsonPath('message', 'Indique quem cancelou.');
        $this->cancelar($event, ['cancellation_reason' => 'Cliente pediu para cancelar', 'cancelled_by' => 'cliente'])->assertOk();

        $event->refresh();
        $this->assertFalse($event->avisou_dentro_prazo);
        $this->assertNull($event->incident_waived_at);
        $this->assertSame(0, (int) $this->client->fresh()->wallet_balance_cents);
        $this->assertSame(1, $this->faltasQueContam());
    }

    public function test_motivo_inativo_ou_de_outra_marca_e_recusado(): void
    {
        $this->motivo('Marcação inserida para testes')->update(['is_active' => false]);
        $outra = Organization::query()->create(['name' => 'Outra', 'slug' => 'outra-motivos', 'status' => 'active']);
        TerminalReason::query()->create(['organization_id' => $outra->id, 'status' => 'cancelado', 'name' => 'Só da outra marca']);
        $event = $this->marcacaoPaga();

        $this->cancelar($event, ['cancellation_reason' => 'Marcação inserida para testes'])->assertStatus(422);
        $this->cancelar($event, ['cancellation_reason' => 'Só da outra marca', 'cancelled_by' => 'loja'])->assertStatus(422);
        $this->assertNotContains('Marcação inserida para testes', array_column(MarcacaoTerminalReasons::agendaOptions($this->org->id)['cancelado'], 'label'));
    }

    public function test_falta_grava_o_motivo_e_conta_sempre(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 16:00:00', 'Europe/Lisbon')->utc());
        $event = $this->marcacaoPaga();

        $this->as($this->rececao)->postJson(route('agenda.events.status', $event), [
            'status' => CalendarEvent::STATUS_FALTOU, 'cancellation_reason' => 'O cliente esqueceu-se',
        ])->assertOk();

        $this->assertSame($this->motivo('O cliente esqueceu-se', 'faltou')->id, $event->fresh()->terminal_reason_id);
        $this->assertSame(1, $this->faltasQueContam());
    }

    public function test_reativar_limpa_o_motivo_e_o_nao_conta(): void
    {
        $start = Carbon::parse('2026-06-16 15:00', 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $this->client->id, 'user_id' => $this->rececao->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        $this->cancelar($event, ['cancellation_reason' => 'Marcação inserida por engano'])->assertOk();
        $this->assertNotNull($event->fresh()->incident_waived_at);

        app(AppointmentReactivationService::class)->reactivate($event->fresh());

        $event->refresh();
        $this->assertSame(CalendarEvent::STATUS_AGENDADO, $event->status);
        $this->assertNull($event->terminal_reason_id);
        $this->assertNull($event->incident_waived_at);
        $this->assertNull($event->cancellation_channel);
    }

    public function test_definicoes_criar_editar_ordenar_e_apagar(): void
    {
        $this->as($this->admin)->get(route('definicoes.motivos'))->assertOk()
            ->assertSee('Motivos de cancelamento e falta')->assertSee('Marcação duplicada')->assertSee('Outra razão')
            ->assertSee('Correção da agenda')->assertSee('Nunca conta');

        // Criar: uma correção nunca conta, mesmo que se escolha «segue o prazo».
        $this->as($this->admin)->post(route('definicoes.motivos.store'), [
            'status' => 'cancelado', 'name' => 'Erro de sistema', 'conta_falta' => 'prazo', 'is_correction' => '1',
        ])->assertRedirect(route('definicoes.motivos', ['tab' => 'cancelado']));
        $novo = TerminalReason::query()->where('name', 'Erro de sistema')->firstOrFail();
        $this->assertTrue($novo->is_correction);
        $this->assertTrue($novo->never_counts_as_incident);
        $this->assertSame('Erro de sistema', collect(MarcacaoTerminalReasons::agendaOptions($this->org->id)['cancelado'])->slice(-2, 1)->first()['label']);

        // Numa falta as regras não se aplicam.
        $this->as($this->admin)->post(route('definicoes.motivos.store'), [
            'status' => 'faltou', 'name' => 'Trânsito', 'conta_falta' => 'nunca', 'is_correction' => '1',
        ]);
        $this->assertFalse(TerminalReason::query()->where('name', 'Trânsito')->firstOrFail()->waivesIncident());

        // Nome repetido ou «Outra razão»: recusado.
        $this->as($this->admin)->post(route('definicoes.motivos.store'), ['status' => 'cancelado', 'name' => 'Marcação duplicada'])->assertSessionHasErrors('name');
        $this->as($this->admin)->post(route('definicoes.motivos.store'), ['status' => 'cancelado', 'name' => 'Outra razão'])->assertSessionHasErrors('name');

        // Editar: mudar o nome e a regra.
        $this->as($this->admin)->put(route('definicoes.motivos.update', $novo), [
            'name' => 'Erro do sistema', 'conta_falta' => 'prazo', 'is_correction' => '0', 'is_active' => '1',
        ])->assertSessionHasNoErrors();
        $novo->refresh();
        $this->assertSame(['Erro do sistema', false, false], [$novo->name, $novo->is_correction, $novo->never_counts_as_incident]);

        // Subir: troca com o anterior.
        $this->as($this->admin)->post(route('definicoes.motivos.move', $novo), ['direcao' => 'cima']);
        $nomes = TerminalReason::query()->where('organization_id', $this->org->id)->where('status', 'cancelado')->orderBy('sort_order')->pluck('name')->all();
        $this->assertSame(['Erro do sistema', 'Cliente pediu para cancelar'], array_slice($nomes, -2));

        // Apagar: sem uso apaga; já usado fica desativado.
        $this->as($this->admin)->delete(route('definicoes.motivos.destroy', $novo));
        $this->assertModelMissing($novo);
        $usado = $this->motivo('Marcação duplicada');
        $this->cancelar($this->marcacaoPaga(), ['cancellation_reason' => 'Marcação duplicada'])->assertOk();
        $this->as($this->admin)->delete(route('definicoes.motivos.destroy', $usado));
        $this->assertFalse($usado->fresh()->is_active);
    }

    /** A migração do canal só classifica as antigas quando não há dúvida; o resto fica sem registo. */
    public function test_migracao_do_canal_classifica_as_antigas(): void
    {
        $start = Carbon::parse('2026-06-10 10:00', 'Europe/Lisbon')->utc();
        $antiga = fn (array $extra) => CalendarEvent::query()->create($extra + [
            'store_id' => $this->store->id, 'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_CANCELADO,
            'title' => 'Antiga', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        $sms = $antiga(['cancellation_reason' => 'Cancelado pelo cliente via link SMS.']);
        $conta = $antiga(['cancellation_reason' => 'Cancelled by the customer in the account area.']);
        $motivo = $antiga(['cancellation_reason' => 'Cliente pediu para cancelar', 'terminal_reason_id' => $this->motivo('Cliente pediu para cancelar')->id]);
        $loja = $antiga(['cancellation_reason' => 'Técnica doente', 'cancelled_by' => 'loja']);
        $livre = $antiga(['cancellation_reason' => 'Fiquei doente', 'cancelled_by' => 'cliente']);
        $migration = require database_path('migrations/2026_12_18_190000_add_cancellation_channel_to_calendar_events_table.php');
        $migration->down();
        $migration->up();

        $this->assertSame(
            ['sms', 'conta', 'agenda', 'agenda', null],
            [$sms->fresh()->cancellation_channel, $conta->fresh()->cancellation_channel, $motivo->fresh()->cancellation_channel, $loja->fresh()->cancellation_channel, $livre->fresh()->cancellation_channel],
        );
    }

    /** A migração cria os predefinidos nas marcas que já existem e liga-lhes as marcações antigas com o mesmo texto. */
    public function test_migracao_liga_as_marcacoes_antigas(): void
    {
        $start = Carbon::parse('2026-06-10 10:00', 'Europe/Lisbon')->utc();
        $antiga = fn (string $status, string $motivo) => CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status,
            'cancellation_reason' => $motivo, 'title' => 'Antiga', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        $dup = $antiga(CalendarEvent::STATUS_CANCELADO, 'Marcação duplicada');
        $livre = $antiga(CalendarEvent::STATUS_CANCELADO, 'Texto livre');
        $falta = $antiga(CalendarEvent::STATUS_FALTOU, 'O cliente esqueceu-se');
        $migration = require database_path('migrations/2026_12_18_090000_create_terminal_reasons_table.php');
        $migration->down();
        $migration->up();

        $this->assertSame(8, TerminalReason::query()->where('organization_id', $this->org->id)->count()); // 4 + 4, sem «Outra razão»
        $this->assertSame($this->motivo('Marcação duplicada')->id, $dup->fresh()->terminal_reason_id);
        $this->assertSame($this->motivo('O cliente esqueceu-se', 'faltou')->id, $falta->fresh()->terminal_reason_id);
        $this->assertNull($livre->fresh()->terminal_reason_id);
    }

    /** Offcanvas: por baixo do estado aparecem o motivo, quem cancelou, se conta como falta e a nota. */
    public function test_offcanvas_mostra_o_motivo(): void
    {
        $info = fn (CalendarEvent $e) => $this->as($this->rececao)->getJson(route('agenda.events.show', $e))->assertOk()->json('terminal_info');

        $event = $this->marcacaoPaga();
        $this->assertNull($info($event));

        $this->cancelar($event, ['cancellation_reason' => 'Cliente pediu para cancelar', 'cancelled_by' => 'cliente', 'cancellation_notes' => 'Ligou de manhã'])->assertOk();
        $this->assertSame(
            ['reason' => 'Cliente pediu para cancelar', 'meta' => ['Cancelado pelo cliente', 'Conta como falta'], 'notes' => 'Ligou de manhã'],
            $info($event->fresh()),
        );

        $outra = $this->marcacaoPaga();
        $this->cancelar($outra, ['cancellation_reason' => 'Marcação duplicada'])->assertOk();
        $this->assertSame(['reason' => 'Marcação duplicada', 'meta' => ['Não conta como falta'], 'notes' => null], $info($outra->fresh()));
    }

    public function test_so_o_admin_gere_e_so_os_da_sua_marca(): void
    {
        $this->assertNotSame(200, $this->as($this->rececao)->get(route('definicoes.motivos'))->status());
        $outra = Organization::query()->create(['name' => 'Outra', 'slug' => 'outra-motivos-2', 'status' => 'active']);
        $alheio = TerminalReason::query()->create(['organization_id' => $outra->id, 'status' => 'cancelado', 'name' => 'Alheio']);
        $this->as($this->admin)->put(route('definicoes.motivos.update', $alheio), ['name' => 'X'])->assertNotFound();
    }
}

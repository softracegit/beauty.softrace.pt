<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\TerminalReason;
use App\Models\User;
use App\Support\MarcacaoTerminalReasons as R;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Dashboard Marcações → «Cancelamentos e Faltas» e «Origem do booking»: cada número = a lista que abre.
 */
class CancelamentosFaltasTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private Agent $ana;

    private Agent $bia;

    private int $minuto = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-20 09:00:00', 'UTC'));
        $org = Organization::query()->create(['name' => 'Org CF', 'slug' => 'org-cf', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja CF', 'slug' => 'loja-cf', 'timezone' => 'Europe/Lisbon']);
        $this->admin = User::query()->create([
            'name' => 'Admin CF', 'email' => 'admin-cf@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        $this->admin->stores()->sync([$this->store->id]);
        $this->ana = $this->tecnica('Ana');
        $this->bia = $this->tecnica('Bia');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tecnica(string $name): Agent
    {
        $user = User::query()->create([
            'name' => $name, 'email' => strtolower($name).'-cf@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR, 'organization_id' => $this->store->organization_id,
        ]);

        return Agent::query()->create(['user_id' => $user->id, 'store_id' => $this->store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
    }

    private function cliente(string $name): Client
    {
        return Client::query()->create([
            'organization_id' => $this->store->organization_id, 'store_id' => $this->store->id,
            'name' => $name, 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(string $status, array $extra = [], ?Client $client = null): CalendarEvent
    {
        $start = Carbon::parse('2026-11-10 10:00', 'Europe/Lisbon')->addMinutes($this->minuto++)->utc();

        return CalendarEvent::query()->create(array_merge([
            'store_id' => $this->store->id, 'user_id' => $this->ana->user_id, 'client_id' => $client?->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ], $extra));
    }

    private function cancelada(?string $motivo, ?string $quem, ?int $horasAntes, ?bool $dentro, bool $corrigido = false): CalendarEvent
    {
        $e = $this->marcacao(CalendarEvent::STATUS_CANCELADO, [
            'cancellation_reason' => $motivo, 'cancelled_by' => $quem, 'avisou_dentro_prazo' => $dentro, 'notice_overridden' => $corrigido,
        ]);
        if ($horasAntes !== null) {
            $e->update(['cancellation_evaluated_at' => $e->start_at->copy()->subHours($horasAntes)]);
        }

        return $e;
    }

    private function pagina()
    {
        return $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->get(route('dashboard.marcacoes', ['periodo' => 'mes']))->assertOk();
    }

    private function lista(string $metrica, array $extra = [])
    {
        return $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->get(route('dashboard.detalhe.marcacoes', ['metrica' => $metrica, 'desde' => '2026-11-01', 'ate' => '2026-11-30'] + $extra))->assertOk();
    }

    private function total(string $metrica, array $extra = []): int
    {
        return $this->lista($metrica, $extra)->viewData('total');
    }

    public function test_cancelamentos_numeros_motivos_e_listas(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->marcacao(CalendarEvent::STATUS_COMPLETO);
        }
        // De clientes.
        $this->cancelada(R::CLIENTE_PEDIU, 'cliente', 48, true);
        $this->cancelada('Cancelado pelo cliente via link SMS.', null, 72, true);      // antiga do SMS: sabe-se pelo texto
        $this->cancelada('=Fiquei doente, desculpem', 'cliente', 12, false);            // escrito no booking
        $this->cancelada(R::CLIENTE_PEDIU, 'cliente', 2, true, corrigido: true);         // prazo corrigido: sem antecedência
        // Da loja (o prazo fica sempre «dentro» e não conta) e sem registo.
        $this->cancelada('Técnica doente', 'loja', 1, true);
        $this->cancelada(null, null, 5, true);
        $this->cancelada('Importado Zappy', null, null, null);
        // Correções: fora de tudo, seja quem for que ficou escolhido.
        $this->cancelada('Marcação duplicada', 'cliente', 1, false);
        $this->cancelada('marcação inserida por  engano', 'loja', 1, true);
        $this->cancelada('Marcação inserida para testes', null, 1, false);

        $response = $this->pagina();
        $dash = $response->viewData('dash');
        $c = $dash['cancelamentos'];

        $this->assertSame(10, $dash['kpis']['canceladas']); // o cartão do topo continua com todas
        $this->assertSame([10, 7, 58.3], [$c['canceladas'], $c['total'], $c['pct']]); // 7 de 5 + 7
        $this->assertSame(['cliente' => 4, 'loja' => 1, 'sem_registo' => 2], $c['quem']);
        $this->assertSame(100, array_sum($c['quem_pct']));
        $this->assertSame([3, 44.0, 1], [$c['antecedencia_base'], $c['antecedencia_media_horas'], $c['em_cima_da_hora']]); // 48, 72, 12
        $this->assertSame([4, 3, 75], [$c['prazo_base'], $c['dentro_prazo'], $c['pct_dentro_prazo']]);
        // Por onde foram feitos: texto automático do booking → Booking; motivo das Definições ou «loja» → Agenda;
        // texto livre antigo, vazio ou importado → Sem registo.
        $this->assertSame([
            'Booking' => [1, ['Sem motivo (antigas)' => 1]],
            'Agenda' => [3, ['Cliente pediu para cancelar' => 2, 'Outra razão' => 1]],
            'Sem registo' => [3, []],
        ], $this->grupos($c));
        $this->assertSame(3, $c['correcoes']['total']);

        // Cada número = a sua lista.
        $this->assertSame($c['total'], $this->total('cancelamentos'));
        $this->assertSame($c['correcoes']['total'], $this->total('correcoes'));
        $this->assertSame($c['em_cima_da_hora'], $this->total('cancelamentos_24h'));
        $this->assertSame($c['dentro_prazo'], $this->total('cancelamentos_prazo'));
        foreach ($c['quem'] as $quem => $n) {
            $this->assertSame($n, $this->total('cancelamentos', ['quem' => $quem]), $quem);
        }
        $this->assertGruposBatemComListas($c);
        foreach ($c['correcoes']['motivos'] as $m) {
            $this->assertSame($m['total'], $this->total('correcoes', ['motivo' => $m['key']]), $m['key']);
        }

        // «Outra razão»: o texto aparece na lista e no CSV (sem ser lido como fórmula).
        $this->lista('cancelamentos', ['canal' => 'agenda', 'motivo' => 'outros'])
            ->assertSee('Motivo: Técnica doente')->assertSee('Cancelada em: Agenda · por: Loja');
        $csv = $this->lista('cancelamentos', ['canal' => 'sem_registo', 'formato' => 'csv'])->streamedContent();
        $this->assertStringContainsString('Motivo;"Cancelada em";"Cancelada por"', $csv);
        $this->assertStringContainsString("\"'=Fiquei doente, desculpem\";\"Sem registo\";Cliente", $csv);

        $response->assertSee('Cancelamentos (7)')->assertSee('Correções da agenda')
            ->assertSee('10 canceladas = 7 cancelamentos + 3 correções');
    }

    /** Motivos das Definições: agrupam pelo motivo gravado (nome atual) e a regra «correção» vem de lá. */
    public function test_motivos_das_definicoes_renomeados_correcoes_e_nao_conta(): void
    {
        TerminalReason::ensureDefaultsForOrganization($this->store->organization_id);
        $pediu = TerminalReason::query()->forOrganization($this->store->organization_id)->where('name', R::CLIENTE_PEDIU)->firstOrFail();
        $erro = TerminalReason::query()->create([
            'organization_id' => $this->store->organization_id, 'status' => 'cancelado', 'name' => 'Erro de sistema',
            'is_correction' => true, 'never_counts_as_incident' => true,
        ]);
        $doente = TerminalReason::query()->create([
            'organization_id' => $this->store->organization_id, 'status' => 'cancelado', 'name' => 'Técnica doente', 'never_counts_as_incident' => true,
        ]);
        $this->cancelada(R::CLIENTE_PEDIU, 'cliente', 48, true)->update(['terminal_reason_id' => $pediu->id]);
        $this->cancelada(R::CLIENTE_PEDIU, 'cliente', 2, false); // sem id e o nome mudou: fica em «Outros» (a migração liga as antigas)
        $this->cancelada('Erro de sistema', null, 1, true)->update(['terminal_reason_id' => $erro->id]);
        // Nunca conta: entra na antecedência mas não no prazo (aí o prazo não se aplica).
        $this->cancelada('Técnica doente', 'cliente', 5, true)->update(['terminal_reason_id' => $doente->id, 'incident_waived_at' => now()]);
        $pediu->update(['name' => 'A cliente pediu']);

        $c = $this->pagina()->viewData('dash')['cancelamentos'];
        $this->assertSame([
            'Agenda' => [2, ['A cliente pediu' => 1, 'Técnica doente' => 1]],
            'Sem registo' => [1, []],
        ], $this->grupos($c));
        $this->assertSame(['Erro de sistema' => 1], array_column($c['correcoes']['motivos'], 'total', 'label'));
        $this->assertSame([3, 2, 1], [$c['antecedencia_base'], $c['prazo_base'], $c['dentro_prazo']]);
        $this->assertSame($c['dentro_prazo'], $this->total('cancelamentos_prazo'));
        $this->assertSame(1, $this->total('correcoes'));
        $this->assertGruposBatemComListas($c);
    }

    /** Canal gravado no cancelamento: área de cliente e link do SMS → Booking; agenda → Agenda, mesmo com texto livre. */
    public function test_canal_gravado_separa_booking_e_agenda(): void
    {
        $this->cancelada('Estou doente, peço desculpa', 'cliente', 30, true)->update(['cancellation_channel' => 'conta']);
        $this->cancelada('Tive um imprevisto no trabalho', 'cliente', 3, false)->update(['cancellation_channel' => 'sms']);
        $this->cancelada('Ligou a dizer que tinha um funeral', 'cliente', 10, false)->update(['cancellation_channel' => 'agenda']);
        $this->cancelada(R::CLIENTE_PEDIU, 'cliente', 50, true)->update(['cancellation_channel' => 'agenda']);

        $c = $this->pagina()->assertSee('Motivo escrito pela cliente')->viewData('dash')['cancelamentos'];

        $this->assertSame([
            'Booking' => [2, ['Motivo escrito pela cliente' => 2]],
            'Agenda' => [2, ['Cliente pediu para cancelar' => 1, 'Outra razão' => 1]],
        ], $this->grupos($c));
        $this->assertSame(100.0, array_sum(array_column($c['motivos'], 'pct')));
        $this->assertGruposBatemComListas($c);
        $this->lista('cancelamentos', ['canal' => 'booking', 'motivo' => 'escrito'])
            ->assertSee('Estou doente, peço desculpa')->assertSee('Booking (link do SMS/email)')->assertSee('Booking (área de cliente)');
    }

    /** @return array<string, array{0: int, 1: array<string, int>}> */
    private function grupos(array $c): array
    {
        return collect($c['motivos'])->mapWithKeys(fn (array $g) => [$g['label'] => [$g['total'], array_column($g['motivos'], 'total', 'label')]])->all();
    }

    /** Cada linha de grupo e cada motivo dentro do grupo abrem uma lista com o mesmo número. */
    private function assertGruposBatemComListas(array $c): void
    {
        foreach ($c['motivos'] as $g) {
            $this->assertSame($g['total'], $this->total('cancelamentos', ['canal' => $g['key']]), $g['label']);
            foreach ($g['motivos'] as $m) {
                $this->assertSame($m['total'], $this->total('cancelamentos', ['canal' => $g['key'], 'motivo' => $m['key']]), $g['label'].' · '.$m['label']);
            }
        }
    }

    public function test_faltas_numeros_motivos_clientes_e_listas(): void
    {
        [$a, $b] = [$this->cliente('Alice'), $this->cliente('Beatriz')];
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, [], $a);
        $this->marcacao(CalendarEvent::STATUS_FALTOU, ['cancellation_reason' => 'O cliente esqueceu-se'], $a);
        $this->marcacao(CalendarEvent::STATUS_FALTOU, ['cancellation_reason' => 'O cliente esqueceu-se'], $a);
        $this->marcacao(CalendarEvent::STATUS_FALTOU, ['cancellation_reason' => 'Perdeu o autocarro'], $b);
        $this->marcacao(CalendarEvent::STATUS_FALTOU); // sem cliente nem motivo

        $response = $this->pagina();
        $f = $response->viewData('dash')['faltas'];
        $this->assertSame([4, 80.0, 2, 1], [$f['total'], $f['pct'], $f['clientes'], $f['repetentes']]);
        $this->assertSame(['O cliente esqueceu-se' => 2, 'Outros motivos' => 1, 'Sem motivo registado' => 1], array_column($f['motivos'], 'total', 'label'));

        $this->assertSame(4, $this->total('faltas'));
        $this->assertSame(2, $this->total('faltas_clientes'));
        $this->assertSame(1, $this->total('faltas_repetentes'));
        $this->lista('faltas_repetentes')->assertSee('Alice')->assertSee('2 faltas')->assertDontSee('Beatriz');
        foreach ($f['motivos'] as $m) {
            $this->assertSame($m['total'], $this->total('faltas', ['motivo' => $m['key']]), $m['key']);
        }
        $this->lista('faltas', ['motivo' => 'outros'])->assertSee('Motivo: Perdeu o autocarro');
        $response->assertSee('Faltas (4)')->assertSee('Clientes com faltas');
    }

    public function test_origem_do_booking_soma_o_total_e_bate_com_as_listas(): void
    {
        $online = fn (?string $link, ?Agent $agent = null, string $status = CalendarEvent::STATUS_COMPLETO) => $this->marcacao($status, [
            'marcacao_source' => 'online', 'booking_link' => $link, 'booking_link_agent_id' => $agent?->id,
        ]);
        $online('geral');
        $online('geral');
        $online('tecnica', $this->ana);
        $online('tecnica', $this->ana);
        $online('tecnica', $this->bia)->update(['user_id' => $this->ana->user_id]); // mudou de técnica: conta o link
        $online('tecnica'); // técnica entretanto removida
        $online(null);      // antiga
        $online('geral', null, CalendarEvent::STATUS_CANCELADO); // não conta
        $this->marcacao(CalendarEvent::STATUS_COMPLETO);         // agenda

        $response = $this->pagina();
        $dash = $response->viewData('dash');
        $l = $dash['canal_links'];
        $this->assertSame([2, 4, 1, 7], [$l['geral'], $l['tecnica'], $l['sem_registo'], $l['total']]);
        $this->assertSame($dash['canal']['booking'], $l['total']);
        $this->assertSame(100, array_sum($l['pct']));
        $this->assertSame(['Ana' => 2, 'Bia' => 1, 'Técnica removida' => 1], array_column($l['tecnicas'], 'total', 'nome'));

        $this->assertSame(2, $this->total('link_geral'));
        $this->assertSame(4, $this->total('link_tecnica'));
        $this->assertSame(1, $this->total('link_sem_registo'));
        foreach ($l['tecnicas'] as $t) {
            $this->assertSame($t['total'], $this->total('link_tecnica', ['agente' => $t['agent_id']]), $t['nome']);
        }
        $response->assertSee('Origem do booking')->assertSee('sem registo');
    }

    public function test_periodo_vazio_nao_falha(): void
    {
        $this->pagina()->assertSee('Nenhum cancelamento neste período.')->assertSee('Nenhuma falta neste período.');
        $this->assertSame(0, $this->total('cancelamentos'));
    }

    /** Se um texto automático do booking mudar, tem de se juntar a ONLINE_SEM_MOTIVO (e manter o antigo). */
    public function test_textos_automaticos_do_booking_estao_na_lista(): void
    {
        foreach (['pt', 'en', 'es'] as $locale) {
            foreach (['booking.sms_action_result.default_cancel_reason', 'booking.messages.cancel_default_reason_account'] as $key) {
                $text = __($key, [], $locale);
                $this->assertSame('online_sem_motivo', R::motivo(CalendarEvent::STATUS_CANCELADO, $text)['key'], "$locale: $text");
                $this->assertSame('cliente', R::quemCancelou(null, $text));
            }
        }
        foreach (R::CORRECOES as $correcao) {
            $this->assertContains($correcao, R::CANCELADO);
        }
        $this->assertContains(R::CLIENTE_PEDIU, R::CANCELADO);
    }
}

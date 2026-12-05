@extends('partials.layouts.main')
@section('title', 'Dashboard | Beauty CRM')

@section('content')
@php
    use App\Models\CalendarEvent;
    use App\Support\CrmPrivacyLock;
    use App\Support\MarcacoesReportEstadoFilter;

    $privacyLocked = app()->bound(CrmPrivacyLock::class) && app(CrmPrivacyLock::class)->isActive();
    $canLinkMarcacoesReport = ! $privacyLocked
        && (bool) (auth()->user()?->canAccessRoute('relatorios.marcacoes'));
    $reportDateToday = $reportDateToday ?? now()->toDateString();
    $reportDateWeekStart = $reportDateWeekStart ?? $reportDateToday;
    $reportDateWeekEnd = $reportDateWeekEnd ?? $reportDateToday;
    $reportDateMonthStart = $reportDateMonthStart ?? $reportDateToday;
    $reportDateMonthEnd = $reportDateMonthEnd ?? $reportDateToday;
    // Receção: os números abrem a lista no offcanvas (só as métricas rec_*; ver DashboardController::detalheMarcacoes).
    $isRececaoHome = isset($rececaoHoje);
    // Técnica: os números abrem as listas só com as marcações dela (DashboardDrilldownService::TECNICA_METRICS).
    $isTecnicaHome = isset($tecnicaHome);
    $tecDrill = fn (string $metrica, string $desde, string $ate, string $title) => $isTecnicaHome && ! $privacyLocked
        ? ['metrica' => $metrica, 'desde' => $desde, 'ate' => $ate, 'title' => $title]
        : null;
    $canDrillRec = isset($retencao) && ! $privacyLocked && (bool) auth()->user()?->isRececao();
    $recDrill = fn (string $metrica, string $desde, string $ate, string $title) => $canDrillRec
        ? ['metrica' => $metrica, 'desde' => $desde, 'ate' => $ate, 'title' => $title]
        : null;
    $marcacoesReportUrl = static function (string $desde, string $ate, string $estado): string {
        return route('relatorios.marcacoes', [
            'marcacoes_desde' => $desde,
            'marcacoes_ate' => $ate,
            'marcacoes_estado' => $estado,
        ]);
    };
@endphp
@if (session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

<div class="dash-welcome mb-4">
    <div class="d-flex align-items-center justify-content-between gap-3 w-100 flex-wrap">
        <div class="dash-welcome-content">
            <h2 class="dash-welcome-title mb-1">Olá, {{ $agentName }}</h2>
            <p class="dash-welcome-text mb-0">{{ $dashboardSubtitle }} — {{ $periodoMesLabel }}.</p>
        </div>
        <div class="dash-welcome-actions flex-shrink-0">
            <a href="{{ route('agenda.index') }}" class="btn btn-primary">
                <i class="ph ph-calendar-blank me-2"></i> Ver agenda
            </a>
        </div>
    </div>
</div>

@if ($isTecnicaHome)
@include('dashboard.partials.o-meu-dia', $tecnicaHome)

{{-- Técnica: números de hoje (pelo horário, como na receção) e do mês que ela consegue mudar. Abrem as listas só com as marcações dela. --}}
<div class="dash-kpi-strip mb-4 rec-kpi-strip">
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'primary',
        'icon' => 'ph-duotone ph-calendar-dot',
        'value' => $tecnicaHome['hoje'],
        'label' => 'Marcações hoje',
        'drill' => $tecDrill('posto_hoje', $reportDateToday, $reportDateToday, 'As minhas marcações hoje'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'info',
        'icon' => 'ph-duotone ph-hourglass-medium',
        'value' => $tecnicaHome['porChegar'],
        'label' => 'Por chegar',
        'drill' => $tecDrill('posto_por_chegar', $reportDateToday, $reportDateToday, 'Por chegar'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'success',
        'icon' => 'ph-duotone ph-check-circle',
        'value' => $tecnicaHome['concluidas'],
        'label' => 'Já feitas hoje',
        'drill' => $tecDrill('posto_concluidas', $reportDateToday, $reportDateToday, 'Já feitas hoje'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'info',
        'icon' => 'ph-duotone ph-clock',
        'valueHtml' => e(number_format($horasAgendadasHoje, 1, ',', ' ')).' h',
        'label' => 'Horas agendadas hoje',
    ])
</div>

<div class="dash-kpi-strip mb-2 rec-kpi-strip">
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'primary',
        'icon' => 'ph-duotone ph-calendar-check',
        'value' => $marcacoesEsteMes,
        'label' => 'Marcações este mês',
        'drill' => $tecDrill('rec_marcacoes', $reportDateMonthStart, $reportDateMonthEnd, 'As minhas marcações este mês'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'success',
        'icon' => 'ph-duotone ph-arrow-u-up-right',
        'valueHtml' => $tecnicaHome['rebooking']['taxa'] === null ? '—' : e($tecnicaHome['rebooking']['taxa']).'%',
        'label' => 'Saíram com a próxima marcação',
        'drill' => $tecnicaHome['rebooking']['visitas'] > 0 ? $tecDrill('rebooking_visitas', $tecnicaHome['rebooking']['desde'], $tecnicaHome['rebooking']['ate'], 'Saíram com a próxima marcação (este mês)') : null,
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'warning',
        'icon' => 'ph-duotone ph-user-plus',
        'valueHtml' => $tecnicaHome['retorno']['taxa'] === null ? '—' : e($tecnicaHome['retorno']['taxa']).'%',
        'label' => 'Clientes novas que voltaram',
        'drill' => $tecnicaHome['retorno']['novas'] > 0 ? $tecDrill('retorno_novos', $tecnicaHome['retorno']['desde'], $tecnicaHome['retorno']['ate'], 'Clientes novas (últimos 3 meses)') : null,
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'info',
        'icon' => 'ph-duotone ph-chart-pie-slice',
        'valueHtml' => $tecnicaHome['preenchimento'] === null ? '—' : e($tecnicaHome['preenchimento']).'%',
        'label' => 'Agenda preenchida esta semana',
    ])
</div>
<p class="small text-muted mb-4">
    @if ($tecnicaHome['rebooking']['visitas'] > 0)
        Este mês, {{ $tecnicaHome['rebooking']['rebooked'] }} de {{ $tecnicaHome['rebooking']['visitas'] }} {{ $tecnicaHome['rebooking']['visitas'] === 1 ? 'visita saiu' : 'visitas saíram' }} com a próxima marcação.
    @endif
    @if ($tecnicaHome['retorno']['novas'] === 0)
        Sem clientes novas nos últimos 3 meses.
    @else
        Das {{ $tecnicaHome['retorno']['novas'] }} {{ $tecnicaHome['retorno']['novas'] === 1 ? 'cliente nova' : 'clientes novas' }} dos últimos 3 meses, {{ $tecnicaHome['retorno']['voltaram'] }} {{ $tecnicaHome['retorno']['voltaram'] === 1 ? 'voltou' : 'voltaram' }}{{ $tecnicaHome['retorno']['novas'] > $tecnicaHome['retorno']['avaliadas'] ? ' ('.($tecnicaHome['retorno']['novas'] - $tecnicaHome['retorno']['avaliadas']).' ainda dentro dos 60 dias)' : '' }}.
    @endif
</p>
@include('dashboard.partials.dm-styles')
@include('dashboard.partials.drilldown-offcanvas')
<style>
    @media (max-width: 575px) { .rec-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; } }
</style>
@else
<div class="dash-kpi-strip mb-4{{ $isRececaoHome ? ' rec-kpi-strip' : '' }}">
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateToday, $reportDateToday, MarcacoesReportEstadoFilter::ATIVAS) : null,
        'iconClass' => 'primary',
        'icon' => 'ph-duotone ph-calendar-dot',
        'value' => $marcacoesHoje,
        'label' => 'Marcações hoje',
        'drill' => $recDrill('rec_marcacoes', $reportDateToday, $reportDateToday, 'Marcações hoje'),
    ])
@if ($isRececaoHome)
    {{-- Receção: por chegar / a decorrer pelo horário (como na página do posto) --}}
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'info',
        'icon' => 'ph-duotone ph-hourglass-medium',
        'value' => $rececaoHoje['porChegar'],
        'label' => 'Por chegar',
        'drill' => $recDrill('posto_por_chegar', $reportDateToday, $reportDateToday, 'Por chegar'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'warning',
        'icon' => 'ph-duotone ph-storefront',
        'value' => $rececaoHoje['aDecorrer'],
        'label' => 'A decorrer agora',
        'drill' => $recDrill('posto_na_loja', $reportDateToday, $reportDateToday, 'A decorrer agora'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'success',
        'icon' => 'ph-duotone ph-check-circle',
        'value' => $marcacoesConcluidasHoje,
        'label' => 'Já decorridas hoje',
        'drill' => $recDrill('rec_decorridas', $reportDateToday, $reportDateToday, 'Já decorridas hoje'),
    ])
@else
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateToday, $reportDateToday, CalendarEvent::STATUS_FALTOU) : null,
        'iconClass' => 'danger',
        'icon' => 'ph-duotone ph-user-minus',
        'value' => $faltasHoje,
        'label' => 'Faltas hoje',
        'drill' => $recDrill('rec_faltas', $reportDateToday, $reportDateToday, 'Faltas hoje'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'success',
        'icon' => 'ph-duotone ph-check-circle',
        'value' => $marcacoesConcluidasHoje,
        'label' => 'Já decorridas hoje',
        'drill' => $recDrill('rec_decorridas', $reportDateToday, $reportDateToday, 'Já decorridas hoje'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'info',
        'icon' => 'ph-duotone ph-clock',
        'valueHtml' => e(number_format($horasAgendadasHoje, 1, ',', ' ')).' h',
        'label' => 'Horas agendadas hoje',
    ])
@endif
</div>

<div class="dash-kpi-strip mb-4{{ $isRececaoHome ? ' rec-kpi-strip' : '' }}">
@if ($isRececaoHome)
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateToday, $reportDateToday, CalendarEvent::STATUS_FALTOU) : null,
        'iconClass' => 'danger',
        'icon' => 'ph-duotone ph-user-minus',
        'value' => $faltasHoje,
        'label' => 'Faltas hoje',
        'drill' => $recDrill('rec_faltas', $reportDateToday, $reportDateToday, 'Faltas hoje'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'warning',
        'icon' => 'ph-duotone ph-calendar-x',
        'value' => $rececaoHoje['canceladas'],
        'label' => 'Canceladas hoje',
        'drill' => $recDrill('posto_canceladas', $reportDateToday, $reportDateToday, 'Canceladas hoje'),
    ])
@endif
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateWeekStart, $reportDateWeekEnd, MarcacoesReportEstadoFilter::ATIVAS) : null,
        'iconClass' => 'primary',
        'icon' => 'ph-duotone ph-calendar-blank',
        'value' => $marcacoesEstaSemana,
        'label' => 'Marcações esta semana',
        'drill' => $recDrill('rec_marcacoes', $reportDateWeekStart, $reportDateWeekEnd, 'Marcações esta semana'),
    ])
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateMonthStart, $reportDateMonthEnd, MarcacoesReportEstadoFilter::ATIVAS) : null,
        'iconClass' => 'success',
        'icon' => 'ph-duotone ph-calendar-check',
        'value' => $marcacoesEsteMes,
        'label' => 'Marcações este mês',
        'drill' => $recDrill('rec_marcacoes', $reportDateMonthStart, $reportDateMonthEnd, 'Marcações este mês'),
    ])
@unless ($isRececaoHome)
    @include('dashboard.partials.ops-kpi-card', [
        'href' => $canLinkMarcacoesReport ? $marcacoesReportUrl($reportDateMonthStart, $reportDateMonthEnd, CalendarEvent::STATUS_FALTOU) : null,
        'iconClass' => 'danger',
        'icon' => 'ph-duotone ph-user-minus',
        'value' => $faltasEsteMes,
        'label' => 'Faltas este mês',
        'drill' => $recDrill('rec_faltas', $reportDateMonthStart, $reportDateMonthEnd, 'Faltas este mês'),
    ])
@endunless
@unless ($isRececaoHome)
    @include('dashboard.partials.ops-kpi-card', [
        'iconClass' => 'info',
        'icon' => 'ph-duotone ph-user-check',
        'value' => $clientesAtendidosMes,
        'label' => 'Clientes atendidos (mês)',
        'drill' => $recDrill('rec_atendidos', $reportDateMonthStart, $reportDateMonthEnd, 'Clientes atendidos (mês)'),
    ])
@endunless
</div>
@endif

@if (isset($retencao))
    {{-- Receção: quadro do dia e "Clientes a recuperar" (sem "Resumo do dia") --}}
    @include('dashboard.partials.dm-styles')
    @if ($isRececaoHome)
        @include('dashboard.partials.quadro-do-dia', ['quadro' => $rececaoHoje['quadro']])
    @endif
    <div class="mb-4">
        @include('dashboard.partials.retencao-card', ['retencao' => $retencao, 'canExport' => false])
    </div>
    <style>
        @media (max-width: 575px) { .rec-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; } }
    </style>
@else
@if ($isTecnicaHome)
    <div class="row g-4 mb-4 tec-plan">
        <div class="col-xl-6">@include('dashboard.partials.a-minha-semana', ['semana' => $tecnicaHome['semana']])</div>
        <div class="col-xl-6">@include('dashboard.partials.as-minhas-vagas', ['vagas' => $tecnicaHome['vagas']])</div>
    </div>
    <style>.tec-plan > [class*="col-"] > .card { height: 100%; margin-bottom: 0 !important; }</style>
@else
<div class="dash-grid dash-grid-content mb-4">
    @include('dashboard.partials.resumo-do-dia')

    <div class="card">
        <div class="card-header">
            <h5 class="card-title">Serviços mais realizados</h5>
            <div class="card-actions">
                <span class="text-muted small">Este mês</span>
            </div>
        </div>
        <div class="card-body">
            <div class="region-list">
                @php
                    $maxServico = $servicosMaisRealizados->max('total') ?: 1;
                @endphp
                @forelse($servicosMaisRealizados as $row)
                    @php $pct = $maxServico > 0 ? round(($row->total / $maxServico) * 100) : 0; @endphp
                    <div class="region-item">
                        <div class="region-info">
                            <span class="region-name">{{ $row->service_name }}</span>
                            <span class="region-count">{{ (int) $row->total }}</span>
                        </div>
                        <div class="region-bar">
                            <div class="progress-bar" style="width: {{ $pct }}%"></div>
                        </div>
                    </div>
                @empty
                    <p class="text-muted mb-0">Ainda sem serviços registados este mês.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endif
@endif

@isset($retencao)
    @include('dashboard.partials.drilldown-offcanvas')
    @include('dashboard.partials.retencao-script')
@endisset
@endsection

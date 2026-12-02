@extends('partials.layouts.main')
@section('title', 'Dashboard - Equipa | Beauty CRM')

@section('css')
@include('dashboard.partials.dm-styles')
<style>
    .dash-equipa-card {
        border-top: 3px solid var(--equipa-accent, #6c757d);
        height: 100%;
        display: flex;
        flex-direction: column;
    }
    .dash-equipa-card > .card-body {
        flex: 1 1 auto;
        display: flex;
        flex-direction: column;
    }
    .dash-equipa-card .dash-equipa-metrics {
        margin-top: auto;
    }
    .dash-equipa-card .dash-equipa-head {
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }
    .dash-equipa-card .dash-equipa-avatar {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        object-fit: cover;
        flex-shrink: 0;
        border: 2px solid rgba(0,0,0,.06);
    }
    .dash-equipa-card .dash-equipa-name {
        font-weight: 600;
        font-size: 1rem;
        margin: 0;
        line-height: 1.25;
        word-break: break-word;
    }
    .dash-equipa-card .dash-equipa-marcacoes {
        font-size: 1.75rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        line-height: 1.1;
    }
    .dash-equipa-card .dash-equipa-marcacoes-label {
        font-size: 0.75rem;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        color: var(--muted-color);
    }
    .dash-equipa-bar {
        height: 1.5rem;
        overflow: hidden;
        border: 1px solid #dee2e6;
        background-color: #fff;
    }
    .dash-equipa-bar.dash-equipa-bar--over {
        border-color: #f1aeb5;
        box-shadow: inset 0 0 0 1px rgba(220, 53, 69, 0.12);
    }
    .dash-equipa-bar .progress-bar {
        font-size: 0.65rem;
        font-weight: 600;
    }
    .dash-equipa-dot--excesso {
        background-color: var(--bs-danger, #dc3545) !important;
    }
    .dash-equipa-metric--excesso .dash-equipa-metric-value {
        color: var(--bs-danger, #dc3545);
    }
    .dash-equipa-status {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 0.35rem;
        margin-top: 0.75rem;
        padding-top: 0.75rem;
        border-top: 1px solid var(--border-color, rgba(0,0,0,.06));
        font-size: 0.875rem;
    }
    .dash-equipa-status-item {
        display: flex;
        align-items: center;
        gap: 0.4rem;
    }
    .dash-equipa-status-item strong {
        font-variant-numeric: tabular-nums;
    }
    .dash-equipa-dot--concluidas {
        background-color: var(--bs-success, #198754) !important;
    }
    .dash-equipa-dot--por-concluir {
        background-color: #ffc107 !important;
    }
    .dash-equipa-metric {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        font-size: 0.875rem;
        padding: 0.35rem 0;
    }
    .dash-equipa-metric + .dash-equipa-metric {
        border-top: 1px solid var(--border-color, rgba(0,0,0,.06));
    }
    .dash-equipa-metric-label {
        display: flex;
        align-items: center;
        gap: 0.4rem;
        color: var(--muted-color);
    }
    .dash-equipa-metric-value {
        font-weight: 600;
        font-size: 0.8125rem;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .dash-equipa-metric-pct {
        font-weight: 500;
        color: var(--muted-color);
    }
    .dash-equipa-dot {
        width: 0.55rem;
        height: 0.55rem;
        border-radius: 50%;
        flex-shrink: 0;
        display: inline-block;
    }
    /* Cinza médio-claro: distingue do verde e do branco das vagas */
    .dash-equipa-dot--pessoal {
        background-color: #d0d5de !important;
    }
    .dash-equipa-dot--vagas {
        background-color: #f8f9fa !important;
        border: 1px solid #dee2e6;
    }
    .dash-equipa-bar .progress-bar.dash-equipa-seg-pessoal {
        background-color: #d0d5de !important;
        color: #212529 !important;
    }
    .dash-equipa-bar .progress-bar.dash-equipa-seg-vagas {
        background-color: #f8f9fa !important;
        color: #6c757d !important;
        align-items: flex-end;
        text-align: right;
        padding-right: 0.35rem;
    }
</style>
@endsection

@section('content')

@include('dashboard.partials.period-filter', [
    'title' => 'Equipa',
    'action' => route('dashboard.equipa'),
    'formId' => 'dash-equipa-filters',
])

{{-- Totais da equipa no período --}}
<div class="dm-kpis">
    <div class="dash-kpi">
        <div class="dash-kpi-icon primary"><i class="ph-duotone ph-calendar-check"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ number_format($totais['marcacoes'], 0, ',', ' ') }}</div>
            <div class="dash-kpi-label">Marcações</div>
            <div class="dm-kpi-sub">{{ number_format($totais['concluidas'], 0, ',', ' ') }} concluídas · {{ $period['label'] }}</div>
        </div>
    </div>
    <div class="dash-kpi">
        <div class="dash-kpi-icon success"><i class="ph-duotone ph-chart-pie-slice"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $totais['preenchimento'] !== null ? $totais['preenchimento'].'%' : '—' }}</div>
            <div class="dash-kpi-label">Preenchimento</div>
            <div class="dm-kpi-sub">{{ $totais['horas_marcacao'] }} de {{ $totais['horas_capacidade'] }}</div>
        </div>
    </div>
    <div class="dash-kpi">
        <div class="dash-kpi-icon info"><i class="ph-duotone ph-hourglass-medium"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $totais['horas_vagas'] }}</div>
            <div class="dash-kpi-label">Horas vagas</div>
            <div class="dm-kpi-sub">por preencher na agenda</div>
        </div>
    </div>
    <div class="dash-kpi">
        <div class="dash-kpi-icon warning"><i class="ph-duotone ph-coffee"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $totais['horas_pessoal'] }}</div>
            <div class="dash-kpi-label">Tempo pessoal</div>
            <div class="dm-kpi-sub">{{ count($cards) }} {{ count($cards) === 1 ? 'técnica ativa' : 'técnicas ativas' }}</div>
        </div>
    </div>
</div>

<div>
        @if (count($cards) === 0)
            <div class="card">
                <div class="card-body text-muted">Não há técnicas activas nesta loja.</div>
            </div>
        @else
            <div class="row g-3">
                @foreach ($cards as $card)
                    <div class="col-12 col-sm-6 col-lg-3 d-flex">
                        <div class="card dash-equipa-card w-100" style="--equipa-accent: {{ $card['color'] }}">
                            <div class="card-body">
                                <div class="dash-equipa-head mb-3">
                                    <img src="{{ $card['avatar_url'] }}" alt="" class="dash-equipa-avatar">
                                    <div class="min-w-0">
                                        <h3 class="dash-equipa-name">{{ $card['name'] }}</h3>
                                        <div class="small text-muted">Preenchimento {{ number_format($card['preenchimento'], 0, ',', ' ') }}%</div>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <div class="dash-equipa-marcacoes">{{ $card['marcacoes'] }}</div>
                                    <div class="dash-equipa-marcacoes-label">Marcações</div>
                                </div>

                                <div class="progress dash-equipa-bar mb-3{{ ! empty($card['excede_capacidade']) ? ' dash-equipa-bar--over' : '' }}" style="height: 1.5rem;"@if (! empty($card['excede_capacidade'])) title="Excede a capacidade em {{ $card['horas_excesso'] }}"@endif>
                                    @if ($card['minutos_capacidade'] > 0)
                                        @if ($card['bar_pct_marcacao'] > 0)
                                            <div class="progress-bar bg-success" style="width: {{ $card['bar_pct_marcacao'] }}%" title="Horas previstas {{ $card['pct_marcacao'] }}%">{{ $card['bar_pct_marcacao'] >= 12 ? $card['pct_marcacao'].'%' : '' }}</div>
                                        @endif
                                        @if ($card['bar_pct_pessoal'] > 0)
                                            <div class="progress-bar dash-equipa-seg-pessoal" style="width: {{ $card['bar_pct_pessoal'] }}%" title="Tempo pessoal {{ $card['pct_pessoal'] }}%">{{ $card['bar_pct_pessoal'] >= 12 ? $card['pct_pessoal'].'%' : '' }}</div>
                                        @endif
                                        @if ($card['bar_pct_vagas'] > 0)
                                            <div class="progress-bar dash-equipa-seg-vagas" style="width: {{ $card['bar_pct_vagas'] }}%" title="Vagas {{ $card['pct_vagas'] }}%">{{ $card['bar_pct_vagas'] >= 12 ? $card['pct_vagas'].'%' : '' }}</div>
                                        @endif
                                    @else
                                        <div class="progress-bar bg-secondary" style="width: 100%">Loja fechada</div>
                                    @endif
                                </div>

                                <div class="dash-equipa-metrics">
                                    <div class="dash-equipa-metric">
                                        <span class="dash-equipa-metric-label">
                                            <span class="dash-equipa-dot bg-success"></span>
                                            Horas previstas
                                        </span>
                                        <span class="dash-equipa-metric-value">
                                            {{ $card['horas_marcacao'] }}
                                            @if ($card['minutos_capacidade'] > 0)
                                                <span class="dash-equipa-metric-pct">· {{ $card['pct_marcacao'] }}%</span>
                                            @endif
                                        </span>
                                    </div>
                                    <div class="dash-equipa-metric">
                                        <span class="dash-equipa-metric-label">
                                            <span class="dash-equipa-dot dash-equipa-dot--pessoal"></span>
                                            Tempo pessoal
                                        </span>
                                        <span class="dash-equipa-metric-value">
                                            {{ $card['horas_pessoal'] }}
                                            @if ($card['minutos_capacidade'] > 0)
                                                <span class="dash-equipa-metric-pct">· {{ $card['pct_pessoal'] }}%</span>
                                            @endif
                                        </span>
                                    </div>
                                    <div class="dash-equipa-metric">
                                        <span class="dash-equipa-metric-label">
                                            <span class="dash-equipa-dot dash-equipa-dot--vagas"></span>
                                            Horas vagas
                                        </span>
                                        <span class="dash-equipa-metric-value">
                                            {{ $card['horas_vagas'] }}
                                            @if ($card['minutos_capacidade'] > 0)
                                                <span class="dash-equipa-metric-pct">· {{ $card['pct_vagas'] }}%</span>
                                            @endif
                                        </span>
                                    </div>
                                    @if (! empty($card['excede_capacidade']))
                                        <div class="dash-equipa-metric dash-equipa-metric--excesso">
                                            <span class="dash-equipa-metric-label">
                                                <span class="dash-equipa-dot dash-equipa-dot--excesso"></span>
                                                Excesso
                                            </span>
                                            <span class="dash-equipa-metric-value">{{ $card['horas_excesso'] }}</span>
                                        </div>
                                    @endif
                                    <div class="dash-equipa-metric">
                                        <span class="dash-equipa-metric-label">Tempo médio</span>
                                        <span class="dash-equipa-metric-value">{{ $card['horas_medio'] }}</span>
                                    </div>
                                    <div class="dash-equipa-metric">
                                        <span class="dash-equipa-metric-label text-muted">Capacidade</span>
                                        <span class="dash-equipa-metric-value text-muted">{{ $card['horas_capacidade'] }}</span>
                                    </div>
                                </div>

                                <div class="dash-equipa-status">
                                    <div class="dash-equipa-status-item">
                                        <span class="dash-equipa-dot dash-equipa-dot--concluidas"></span>
                                        <span><strong>{{ $card['concluidas'] }}</strong> concluídas</span>
                                    </div>
                                    <div class="dash-equipa-status-item">
                                        <span class="dash-equipa-dot dash-equipa-dot--por-concluir"></span>
                                        <span><strong>{{ $card['por_concluir'] }}</strong> por concluir</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
</div>

@endsection

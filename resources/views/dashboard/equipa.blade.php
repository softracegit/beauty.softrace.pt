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
    .dash-equipa-dd[data-dd-url] { border-radius: 8px; transition: background-color .15s ease; }
    .dash-equipa-dd[data-dd-url]:hover, .dash-equipa-dd[data-dd-url]:focus-visible { background: var(--background-color, #f5f6f8); }
    .dash-equipa-dd[data-dd-url] .dash-equipa-marcacoes, .dash-equipa-dd[data-dd-url] strong { text-decoration: underline; text-decoration-color: rgba(0, 0, 0, .2); text-underline-offset: 3px; }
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
@php
    // Números clicáveis → lista no offcanvas (métricas equipa_*: mesma conta destes cartões). $tecnica: user_id ou null = equipa.
    $eqDd = fn (string $metric, string $title, $tecnica, int $n): string => $n > 0
        ? ' role="button" tabindex="0" '.\App\Services\Dashboard\DashboardDrilldownService::attrs($metric, $period['start'], $period['end'], $title.' · '.$period['label'], ['tecnica' => $tecnica])
        : '';
@endphp
<div class="dm-kpis">
    <div class="dash-kpi"{!! $eqDd('equipa_marcacoes', 'Marcações da equipa', null, (int) $totais['marcacoes']) !!}>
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

                                <div class="mb-3 dash-equipa-dd"{!! $eqDd('equipa_marcacoes', 'Marcações de '.$card['name'], $card['user_id'], (int) $card['marcacoes']) !!}>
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
                                    <div class="dash-equipa-status-item dash-equipa-dd"{!! $eqDd('equipa_concluidas', 'Concluídas de '.$card['name'], $card['user_id'], (int) $card['concluidas']) !!}>
                                        <span class="dash-equipa-dot dash-equipa-dot--concluidas"></span>
                                        <span><strong>{{ $card['concluidas'] }}</strong> concluídas</span>
                                    </div>
                                    <div class="dash-equipa-status-item dash-equipa-dd"{!! $eqDd('equipa_por_concluir', 'Por concluir de '.$card['name'], $card['user_id'], (int) $card['por_concluir']) !!}>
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

{{-- Receita por hora e rebooking por técnica (EquipaProdutividadeService) --}}
@php
    $pd = $produtividade;
    $pdEur = fn ($v, int $dec = 0) => number_format((float) $v, $dec, ',', ' ').' €';
    $pdHoras = function (int $min): string {
        $h = intdiv($min, 60);
        $m = $min % 60;

        return $m > 0 ? $h.'h'.str_pad((string) $m, 2, '0', STR_PAD_LEFT) : $h.'h';
    };
    $pdMaxHora = max(1, ...array_values(array_map(fn ($r) => (float) ($r['receita_hora'] ?? 0), $pd['rows'] ?: [['receita_hora' => 0]])));
    $pdTone = fn (?int $t) => $t === null ? '' : ($t >= 50 ? 'good' : ($t >= 30 ? 'mid' : 'low'));
    // Célula clicável → offcanvas com a lista (DashboardDrilldownService). $tecnica: user_id, 0 = sem técnica, null = todas.
    $ddCell = function (int $n, string $metric, string $title, $tecnica, string $tag = 'td', string $class = 'text-end', ?string $shown = null) use ($period): string {
        $label = e($shown ?? (string) $n);
        if ($n <= 0) {
            return '<'.$tag.' class="'.$class.'">'.$label.'</'.$tag.'>';
        }
        $attrs = \App\Services\Dashboard\DashboardDrilldownService::attrs($metric, $period['start'], $period['end'], $title.' · '.$period['label'], ['tecnica' => $tecnica]);

        return '<'.$tag.' class="'.$class.' dd-cell" role="button" tabindex="0" '.$attrs.'><span class="dd-cell-num">'.$label.'</span></'.$tag.'>';
    };
@endphp
<div class="card mt-4 mb-4">
    <div class="card-header">
        <div>
            <h5 class="card-title mb-0">Receita por hora e rebooking</h5>
            <div class="small text-muted">Por técnica · {{ $period['label'] }}</div>
        </div>
    </div>
    <div class="card-body p-0">
        @if (count($pd['rows']) === 0)
            <div class="dm-empty m-3">Sem marcações neste período.</div>
        @else
            <div class="table-responsive">
                <table class="table dash-table dm-table mb-0 er-table">
                    <thead>
                        <tr>
                            <th>Técnica</th>
                            <th class="text-end">Faturado</th>
                            <th class="text-end">Horas pagas</th>
                            <th class="er-rate-col">Receita por hora</th>
                            <th class="text-end">Visitas</th>
                            <th class="er-rate-col" title="Clientes que saíram com a próxima marcação já feita">Rebooking</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($pd['rows'] as $r)
                            <tr>
                                <td class="fw-medium">{{ $r['nome'] }}</td>
                                <td class="text-end">{{ $pdEur($r['receita']) }}</td>
                                <td class="text-end">{{ $pdHoras($r['minutos']) }}</td>
                                <td class="er-rate-col">
                                    @if ($r['receita_hora'] !== null)
                                        <div class="er-rate">
                                            <div class="er-bar"><span style="width: {{ max(2, round($r['receita_hora'] / $pdMaxHora * 100)) }}%"></span></div>
                                            <strong>{{ $pdEur($r['receita_hora']) }}</strong>
                                        </div>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                </td>
                                {!! $ddCell((int) $r['visitas'], 'rebooking_visitas', 'Visitas de '.$r['nome'], $r['user_id'] ?? 0, 'td', 'text-end', $r['visitas'] ? null : '—') !!}
                                <td class="er-rate-col">
                                    @if ($r['taxa_rebooking'] !== null)
                                        <div class="er-rate er-rate--{{ $pdTone($r['taxa_rebooking']) }}">
                                            <div class="er-bar"><span style="width: {{ max(2, $r['taxa_rebooking']) }}%"></span></div>
                                            <strong class="er-rate-n">{{ $r['rebooked'] }} <span>({{ $r['taxa_rebooking'] }}%)</span></strong>
                                        </div>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if (count($pd['rows']) > 1)
                        @php $t = $pd['total']; @endphp
                        <tfoot>
                            <tr>
                                <th>Total</th>
                                <th class="text-end">{{ $pdEur($t['receita']) }}</th>
                                <th class="text-end">{{ $pdHoras($t['minutos']) }}</th>
                                <th class="er-rate-col">{{ $t['receita_hora'] !== null ? $pdEur($t['receita_hora']) : '—' }}</th>
                                {!! $ddCell((int) $t['visitas'], 'rebooking_visitas', 'Visitas da equipa', null, 'th', 'text-end', $t['visitas'] ? null : '—') !!}
                                <th class="er-rate-col">{{ $t['taxa_rebooking'] !== null ? $t['rebooked'].' ('.$t['taxa_rebooking'].'%)' : '—' }}</th>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <div class="small text-muted px-3 py-2">
                Receita por hora = faturado das marcações pagas ÷ horas dessas marcações.
                Rebooking = visitas em que a cliente saiu com a próxima marcação já feita (criada até ao fim do dia).
                @if ($pd['rebooking_sem_dados'])
                    O rebooking só se calcula a partir de {{ $pd['rebooking_desde']?->format('d/m/Y') ?? '01/08/2026' }} (antes, as marcações foram importadas).
                @elseif ($pd['rebooking_desde'])
                    Rebooking contado desde {{ $pd['rebooking_desde']->format('d/m/Y') }} (antes, as marcações foram importadas).
                @endif
            </div>
        @endif
    </div>
</div>

{{-- Retorno dos clientes novos por técnica (EquipaRetornoService) --}}
@php
    $rt = $retorno;
    $rtDias = \App\Services\Dashboard\EquipaRetornoService::RETURN_DAYS;
    $rtTone = fn (?int $t) => $t === null ? '' : ($t >= 60 ? 'good' : ($t >= 40 ? 'mid' : 'low'));
@endphp
<div class="card mb-4">
    <div class="card-header">
        <div>
            <h5 class="card-title mb-0">Retorno dos clientes novos</h5>
            <div class="small text-muted">Clientes com a 1.ª visita no período ({{ $period['label'] }}), pela técnica dessa visita · voltaram nos {{ $rtDias }} dias seguintes</div>
        </div>
    </div>
    <div class="card-body p-0">
        @if (count($rt['rows']) === 0)
            <div class="dm-empty m-3">Sem clientes novos neste período.</div>
        @else
            <div class="table-responsive">
                <table class="table dash-table dm-table mb-0 er-table">
                    <thead>
                        <tr>
                            <th>Técnica</th>
                            <th class="text-end">Novos</th>
                            <th class="text-end">Voltaram</th>
                            <th class="er-rate-col">Taxa de retorno</th>
                            <th class="text-end">Com a mesma técnica</th>
                            <th class="text-end" title="Ainda dentro dos {{ $rtDias }} dias e sem voltar: não entram na taxa">A aguardar</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rt['rows'] as $r)
                            <tr>
                                <td class="fw-medium">{{ $r['nome'] }}</td>
                                {!! $ddCell((int) $r['novas'], 'retorno_novos', 'Clientes novos de '.$r['nome'], $r['user_id'] ?? 0) !!}
                                {!! $ddCell((int) $r['voltaram'], 'retorno_voltaram', 'Voltaram · '.$r['nome'], $r['user_id'] ?? 0) !!}
                                <td class="er-rate-col">
                                    @if ($r['taxa'] !== null)
                                        <div class="er-rate er-rate--{{ $rtTone($r['taxa']) }}">
                                            <div class="er-bar"><span style="width: {{ max(2, $r['taxa']) }}%"></span></div>
                                            <strong>{{ $r['taxa'] }}%</strong>
                                        </div>
                                    @else
                                        <span class="text-muted small">ainda sem dados</span>
                                    @endif
                                </td>
                                <td class="text-end">{{ $r['pct_mesma'] !== null ? $r['pct_mesma'].'%' : '—' }}</td>
                                {!! $ddCell((int) $r['aguardar'], 'retorno_aguardar', 'A aguardar · '.$r['nome'], $r['user_id'] ?? 0, 'td', 'text-end text-muted', $r['aguardar'] ? null : '—') !!}
                            </tr>
                        @endforeach
                    </tbody>
                    @if (count($rt['rows']) > 1)
                        @php $t = $rt['total']; @endphp
                        <tfoot>
                            <tr>
                                <th>Total</th>
                                {!! $ddCell((int) $t['novas'], 'retorno_novos', 'Clientes novos da equipa', null, 'th') !!}
                                {!! $ddCell((int) $t['voltaram'], 'retorno_voltaram', 'Voltaram · equipa', null, 'th') !!}
                                <th class="er-rate-col">{{ $t['taxa'] !== null ? $t['taxa'].'%' : '—' }}</th>
                                <th class="text-end">{{ $t['pct_mesma'] !== null ? $t['pct_mesma'].'%' : '—' }}</th>
                                {!! $ddCell((int) $t['aguardar'], 'retorno_aguardar', 'A aguardar · equipa', null, 'th', 'text-end text-muted', $t['aguardar'] ? null : '—') !!}
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <div class="small text-muted px-3 py-2">Taxa = voltaram ÷ (novos − a aguardar). "A aguardar": ainda dentro dos {{ $rtDias }} dias e sem voltar.</div>
        @endif
    </div>
</div>
<style>
    .er-rate-col { min-width: 11rem; }
    .er-rate { display: flex; align-items: center; gap: .6rem; }
    .er-bar { flex: 1; height: 8px; border-radius: 4px; background: var(--border-color, #eef0f4); overflow: hidden; max-width: 8rem; }
    .er-bar span { display: block; height: 100%; background: var(--accent-color); }
    .er-rate--good .er-bar span { background: var(--success-color, #198754); }
    .er-rate--mid .er-bar span { background: var(--warning-color, #f59f00); }
    .er-rate--low .er-bar span { background: var(--danger-color, #dc3545); }
    .er-rate strong { font-variant-numeric: tabular-nums; min-width: 2.6rem; text-align: right; }
    .er-rate strong.er-rate-n { min-width: 4.8rem; white-space: nowrap; }
    .er-rate-n span { font-weight: 500; color: var(--muted-color); }
    .er-table tfoot th { border-top: 1px solid var(--border-color); text-transform: none; }
    .er-table td:first-child, .er-table th { white-space: nowrap; }
</style>

@include('dashboard.partials.drilldown-offcanvas')
@endsection

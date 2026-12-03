@extends('partials.layouts.main')
@section('title', 'Dashboard - Ocupação | Beauty CRM')
@section('css')
@include('dashboard.partials.dm-styles')
<style>
/* Lista em grelha: nome | barra | valor, com colunas alinhadas entre linhas */
.dash-ocupacao .region-list { display: grid; grid-template-columns: max-content minmax(60px, 1fr) max-content; gap: 14px 14px; align-items: center; }
.dash-ocupacao .region-item, .dash-ocupacao .region-stats { display: contents; }
.dash-ocupacao .region-list > .text-center { grid-column: 1 / -1; }
.dash-ocupacao .region-progress { width: 100%; margin: 0; }
.dash-ocupacao .region-value { white-space: nowrap; font-size: .8rem; text-align: right; }
/* Cartão estreito (técnicos): nome + valor numa linha, barra por baixo */
.dash-ocupacao .region-list--stacked { grid-template-columns: 1fr max-content; gap: 6px 12px; }
.dash-ocupacao .region-list--stacked .region-info { grid-column: 1; }
.dash-ocupacao .region-list--stacked .region-value { grid-column: 2; grid-row: auto; }
.dash-ocupacao .region-list--stacked .region-progress { grid-column: 1 / -1; margin-bottom: 8px; }
@media (max-width: 767.98px) {
    .dash-ocupacao .region-list { grid-template-columns: 1fr; gap: 4px; }
    .dash-ocupacao .region-info { margin-top: 10px; }
    .dash-ocupacao .region-value { white-space: normal; text-align: left; }
    .dash-ocupacao .region-list--stacked { grid-template-columns: 1fr max-content; }
    .dash-ocupacao .region-list--stacked .region-value { text-align: right; margin-top: 10px; }
}
</style>
@endsection
@section('content')

@if (session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

@include('dashboard.partials.period-filter', [
    'title' => 'Ocupação',
    'action' => route('dashboard.ocupacao'),
    'formId' => 'dash-ocupacao-filters',
])

<!-- Indicadores: hoje, esta semana e este mês (sempre visíveis) + o período escolhido -->
<div class="dash-kpi-strip mb-4">
    <div class="dash-kpi">
        <div class="dash-kpi-icon success">
            <i class="ph-duotone ph-calendar-check"></i>
        </div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $taxaOcupacaoHoje ?? 0 }}%</div>
            <div class="dash-kpi-label">Hoje</div>
            <div class="dm-kpi-sub">{{ $horasOcupacaoHoje ?? '0min / 0min' }}</div>
        </div>
    </div>

    <div class="dash-kpi">
        <div class="dash-kpi-icon primary">
            <i class="ph-duotone ph-calendar-dots"></i>
        </div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $taxaOcupacaoSemana ?? 0 }}%</div>
            <div class="dash-kpi-label">Esta semana</div>
            <div class="dm-kpi-sub">{{ $horasOcupacaoSemana ?? '0min / 0min' }}</div>
        </div>
    </div>

    <div class="dash-kpi">
        <div class="dash-kpi-icon info">
            <i class="ph-duotone ph-calendar-blank"></i>
        </div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $taxaOcupacaoMes ?? 0 }}%</div>
            <div class="dash-kpi-label">Este mês</div>
            <div class="dm-kpi-sub">{{ $horasOcupacaoMes ?? '0min / 0min' }}</div>
        </div>
    </div>

    <div class="dash-kpi">
        <div class="dash-kpi-icon warning">
            <i class="ph-duotone ph-chart-pie-slice"></i>
        </div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $taxaOcupacaoPeriodo ?? 0 }}%</div>
            <div class="dash-kpi-label">{{ $periodLabel }}</div>
            <div class="dm-kpi-sub">{{ $horasOcupacaoPeriodo ?? '0min / 0min' }}</div>
        </div>
    </div>
</div>

<div class="dash-ocupacao">
<!-- Horários de pico + Dias mais ocupados -->
<div class="dash-grid dash-grid-charts mb-4">
    <div class="card dash-chart-main">
        <div class="card-header">
            <h5 class="card-title">Horários de pico (marcações por hora do dia)</h5>
        </div>
        <div class="card-body">
            <div class="chart-container dd-chart" id="picoHorasChart"></div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="card-title">Dias mais ocupados (por dia da semana)</h5>
        </div>
        <div class="card-body">
            <div class="chart-container dd-chart" id="diasOcupadosChart"></div>
        </div>
    </div>
</div>

<!-- Slots com menor ocupação -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-1">Slots com menor ocupação</h5>
        <p class="small text-muted mb-0">Horários recorrentes (dia + janela de 90 min) com mais capacidade por preencher em {{ $periodLabel ?? 'o período' }}.</p>
    </div>
    <div class="card-body">
        <div class="region-list">
            @forelse($slotsMaisVazios ?? [] as $slot)
                <div class="region-item">
                    <div class="region-info">
                        <span class="region-name">{{ $slot->slot_label }}</span>
                    </div>
                    <div class="region-stats">
                        <div class="progress region-progress">
                            <div class="progress-bar bg-warning" style="width: {{ min($slot->taxa_vazio, 100) }}%"></div>
                        </div>
                        <span class="region-value">{{ $slot->taxa_vazio }}% vazio · {{ $slot->empty_slots }}/{{ $slot->total_slots }} slots livres · {{ $slot->taxa_ocupacao }}% ocupação</span>
                    </div>
                </div>
            @empty
                <div class="text-center text-muted py-3">Sem dados de slots para o período ou sem prestadores ativos.</div>
            @endforelse
        </div>
    </div>
</div>

<!-- Duração média por serviço + Ocupação por técnico -->
<div class="dash-grid dash-grid-content mb-4">
    <div class="card">
        <div class="card-header">
            <h5 class="card-title">Duração média por serviço</h5>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table dash-table">
                    <thead>
                        <tr>
                            <th>Serviço</th>
                            <th>Marcações</th>
                            <th>Duração média</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($duracaoMediaPorServico ?? [] as $row)
                            <tr>
                                <td>{{ $row->service_name }}</td>
                                <td>{{ $row->qtd }}</td>
                                <td>{{ round($row->media_min) }} min</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="text-center text-muted py-3">Nenhum dado.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="card-title">Ocupação por técnico · {{ $periodLabel }}</h5>
        </div>
        <div class="card-body">
            <div class="region-list region-list--stacked">
                @forelse($ocupacaoPorTecnico ?? [] as $t)
                    <div class="region-item">
                        <div class="region-info">
                            <span class="region-name">{{ $t->name }}</span>
                        </div>
                        <div class="region-stats">
                            <span class="region-value">{{ $t->taxa }}% <span class="text-muted fw-normal">· {{ $t->filled_hours }}/{{ $t->total_hours }}</span></span>
                            <div class="progress region-progress">
                                <div class="progress-bar" style="width: {{ min($t->taxa, 100) }}%"></div>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="text-center text-muted py-3">Nenhum prestador de serviços ativo ou sem dados no período.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

<!-- Resumo adicional -->
<div class="dash-grid dash-grid-2x2 mb-4">
    <div class="card">
        <div class="card-header">
            <h5 class="card-title">Resumo · {{ $periodLabel }}</h5>
        </div>
        <div class="card-body">
            <div class="dash-targets">
                <div class="dash-target">
                    <div class="dash-target-header">
                        <span class="dash-target-label">Total de marcações</span>
                        <span class="dash-target-value">{{ $totalMarcacoesMes ?? 0 }}</span>
                    </div>
                </div>
                <div class="dash-target">
                    <div class="dash-target-header">
                        <span class="dash-target-label">Horas de trabalho (estimada)</span>
                        <span class="dash-target-value">{{ $horasTrabalhoMes ?? 0 }} h</span>
                    </div>
                    <p class="small text-muted mb-0">Soma das durações de todas as marcações do período.</p>
                </div>
                <div class="dash-target">
                    <div class="dash-target-header">
                        <span class="dash-target-label">Duração média por marcação</span>
                        <span class="dash-target-value">{{ $duracaoMediaGeral ? round($duracaoMediaGeral).' min' : '—' }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="card-title">Regras de slots</h5>
        </div>
        <div class="card-body">
            <ul class="list-unstyled mb-0 small">
                <li><strong>Slot:</strong> 90 min (análise de horários vazios)</li>
                <li><strong>Horário da loja:</strong> {{ $storeHoursLabel ?? '—' }}</li>
                <li><strong>Capacidade:</strong> horário de cada técnica ∩ loja</li>
                <li><strong>Pausa de almoço:</strong> −1 h / dia (só na taxa de ocupação)</li>
                <li><strong>Dias abertos (loja):</strong> {{ $storeOpenDaysLabel ?: '—' }}</li>
                <li><strong>Horas úteis médias / dia / prestador:</strong> {{ $avgUsefulHoursPerOpenDayPerTech ?? 0 }} h</li>
                <li><strong>Prestadores ativos:</strong> {{ $numTecnicos ?? 0 }}</li>
                <li><strong>Fuso horário:</strong> {{ $ocupacaoTimezoneLabel ?? '—' }}</li>
            </ul>
        </div>
    </div>
</div>

</div>
@include('dashboard.partials.drilldown-offcanvas')
@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function() {
    var accentColor = getComputedStyle(document.documentElement).getPropertyValue('--accent-color').trim() || '#6366f1';
    var successColor = getComputedStyle(document.documentElement).getPropertyValue('--success-color').trim() || '#10b981';
    var mutedColor = getComputedStyle(document.documentElement).getPropertyValue('--muted-color').trim() || '#6b7280';
    var borderColor = getComputedStyle(document.documentElement).getPropertyValue('--border-color').trim() || '#e5e7eb';

    var porHora = @json($porHora ?? array_fill(0, 24, 0));
    var categoriesHora = [];
    for (var h = 0; h < 24; h++) {
        categoriesHora.push(String(h).padStart(2, '0') + 'h');
    }
    // Clique numa barra → marcações do período nessa hora / nesse dia da semana (mesma conta do gráfico).
    var ddPeriod = { desde: @json($period['start']->toDateString()), ate: @json($period['end']->toDateString()), label: @json($periodLabel) };
    var ddEvents = function (fn) { return typeof window.dashDrillChartEvents === 'function' ? window.dashDrillChartEvents(fn) : {}; };
    var picoOptions = {
        series: [{ name: 'Marcações', data: Object.values(porHora) }],
        chart: { type: 'bar', height: 320, fontFamily: 'inherit', toolbar: { show: false }, events: ddEvents(function (s, i) {
            if (!Object.values(porHora)[i]) return;
            window.dashDrillOpen({ metrica: 'ocupacao_hora', hora: i, desde: ddPeriod.desde, ate: ddPeriod.ate }, 'Marcações às ' + categoriesHora[i] + ' · ' + ddPeriod.label);
        }) },
        states: { active: { filter: { type: 'none' } } },
        plotOptions: { bar: { borderRadius: 6, columnWidth: '85%' } },
        colors: [accentColor],
        dataLabels: { enabled: false },
        xaxis: { categories: categoriesHora, labels: { style: { colors: mutedColor } } },
        yaxis: { labels: { style: { colors: mutedColor } } },
        grid: { borderColor: borderColor, strokeDashArray: 4 }
    };
    new ApexCharts(document.querySelector('#picoHorasChart'), picoOptions).render();

    var porDiaSemana = @json($porDiaSemana ?? []);
    var orderDias = [1, 2, 3, 4, 5, 6, 0];
    var categoriesDia = [];
    var dataDia = [];
    orderDias.forEach(function(k) {
        if (porDiaSemana[k]) {
            categoriesDia.push(porDiaSemana[k].nome);
            dataDia.push(porDiaSemana[k].total);
        }
    });
    var diasKeys = orderDias.filter(function (k) { return porDiaSemana[k]; });
    var diasOptions = {
        series: [{ name: 'Marcações', data: dataDia }],
        chart: { type: 'bar', height: 280, fontFamily: 'inherit', toolbar: { show: false }, events: ddEvents(function (s, i) {
            if (!dataDia[i]) return;
            window.dashDrillOpen({ metrica: 'ocupacao_dia', dia: diasKeys[i], desde: ddPeriod.desde, ate: ddPeriod.ate }, 'Marcações · ' + categoriesDia[i] + ' · ' + ddPeriod.label);
        }) },
        states: { active: { filter: { type: 'none' } } },
        plotOptions: { bar: { borderRadius: 6, columnWidth: '65%', horizontal: false } },
        colors: [successColor],
        dataLabels: { enabled: false },
        xaxis: { categories: categoriesDia, labels: { style: { colors: mutedColor } } },
        yaxis: { labels: { style: { colors: mutedColor } } },
        grid: { borderColor: borderColor, strokeDashArray: 4 }
    };
    new ApexCharts(document.querySelector('#diasOcupadosChart'), diasOptions).render();
});
</script>
@endsection

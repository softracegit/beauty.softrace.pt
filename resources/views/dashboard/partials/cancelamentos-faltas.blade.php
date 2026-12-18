{{-- Dashboard Marcações → «Cancelamentos e Faltas» (2 tabs). Dados: MarcacoesDashboardService (cancelamentos, faltas, faltas_clientes).
     Espera: $dash, $period, $canDrill, $num, $pct. --}}
@php
    $canc = $dash['cancelamentos'];
    $falt = $dash['faltas'];
    $faltasClientes = $dash['faltas_clientes'];
    // Atributos para abrir a lista; vazio quando não há nada para mostrar.
    $abre = fn (int $n, string $metrica, string $titulo, array $extra = []): string => $canDrill && $n > 0
        ? 'role="button" tabindex="0" '.\App\Services\Dashboard\DashboardDrilldownService::attrs($metrica, $period['start'], $period['end'], $titulo.' · '.$period['label'], $extra)
        : '';
    $horas = fn (?float $h): string => $h === null ? '—' : ($h >= 48 ? number_format($h / 24, 1, ',', ' ').' dias' : number_format($h, 0, ',', ' ').' h');
    $base = fn (int $n): string => $n === 0 ? 'sem cancelamentos de clientes com este registo' : 'em '.$num($n).' '.($n === 1 ? 'cancelamento de cliente' : 'cancelamentos de clientes');
    $quem = [
        'cliente' => ['Cliente', 'var(--warning-color)'],
        'loja' => ['Loja', 'var(--accent-color, #4f6bed)'],
        'sem_registo' => ['Sem registo', '#94a3b8'],
    ];
    $tabelas = [
        'cancelamentos' => ['motivos' => $canc['motivos'], 'cor' => 'bg-warning', 'coluna' => 'Cancelamentos', 'vazio' => 'Nenhum cancelamento neste período.'],
        'faltas' => ['motivos' => $falt['motivos'], 'cor' => 'bg-danger', 'coluna' => 'Faltas', 'vazio' => 'Nenhuma falta neste período.'],
    ];
@endphp
<div class="card mb-4" id="dmCancelamentosFaltas">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h5 class="card-title mb-0">Cancelamentos e Faltas</h5>
        <div class="dash-chart-tabs" role="tablist">
            <button type="button" class="dash-chart-tab active" id="dmTabCancelamentos" data-bs-toggle="tab" data-bs-target="#dmPaneCancelamentos" role="tab" aria-controls="dmPaneCancelamentos" aria-selected="true">Cancelamentos ({{ $num($canc['total']) }})</button>
            <button type="button" class="dash-chart-tab" id="dmTabFaltas" data-bs-toggle="tab" data-bs-target="#dmPaneFaltas" role="tab" aria-controls="dmPaneFaltas" aria-selected="false">Faltas ({{ $num($falt['total']) }})</button>
        </div>
    </div>
    <div class="tab-content">
        <div class="tab-pane active" id="dmPaneCancelamentos" role="tabpanel" aria-labelledby="dmTabCancelamentos" tabindex="0">
            <div class="card-body">
                <div class="dm-stat-list dm-stat-list--4">
                    <div class="{{ $canDrill && $canc['total'] > 0 ? 'dd-cell' : '' }}" {!! $abre($canc['total'], 'cancelamentos', 'Cancelamentos') !!}>
                        <div class="value"><span class="dd-cell-num">{{ $num($canc['total']) }}</span> <small class="dm-stat-pct">{{ $pct($canc['pct']) }}</small></div>
                        <div class="label">Cancelamentos</div>
                        <div class="dm-kpi-sub">do total marcado, sem correções</div>
                    </div>
                    <div>
                        <div class="value">{{ $horas($canc['antecedencia_media_horas']) }}</div>
                        <div class="label">Antecedência média</div>
                        <div class="dm-kpi-sub">{{ $base($canc['antecedencia_base']) }}</div>
                    </div>
                    <div class="{{ $canDrill && $canc['em_cima_da_hora'] > 0 ? 'dd-cell' : '' }}" {!! $abre($canc['em_cima_da_hora'], 'cancelamentos_24h', 'Canceladas com menos de 24 h') !!}>
                        <div class="value"><span class="dd-cell-num">{{ $canc['antecedencia_base'] > 0 ? $num($canc['em_cima_da_hora']) : '—' }}</span></div>
                        <div class="label">Com menos de 24 h</div>
                        <div class="dm-kpi-sub">{{ $base($canc['antecedencia_base']) }}</div>
                    </div>
                    <div class="{{ $canDrill && $canc['dentro_prazo'] > 0 ? 'dd-cell' : '' }}" {!! $abre($canc['dentro_prazo'], 'cancelamentos_prazo', 'Avisaram dentro do prazo') !!}>
                        <div class="value"><span class="dd-cell-num">{{ $canc['pct_dentro_prazo'] === null ? '—' : $canc['pct_dentro_prazo'].'%' }}</span></div>
                        <div class="label">Avisaram dentro do prazo</div>
                        <div class="dm-kpi-sub">{{ $base($canc['prazo_base']) }}</div>
                    </div>
                </div>

                @if ($canc['total'] > 0)
                    <div class="dm-split dm-quem">
                        <h6>Quem cancelou</h6>
                        <div class="dm-split-legend dm-split-legend--row">
                            @foreach ($quem as $key => [$label, $cor])
                                <div class="d-flex align-items-center gap-2"><span class="dash-traffic-dot" style="--dot-color: {{ $cor }}"></span><span class="{{ $canDrill && $canc['quem'][$key] > 0 ? 'dd-cell' : '' }}" {!! $abre($canc['quem'][$key], 'cancelamentos', 'Cancelamentos · '.$label, ['quem' => $key]) !!}><strong class="dd-cell-num">{{ $num($canc['quem'][$key]) }}</strong> {{ $label }} ({{ $canc['quem_pct'][$key] }}%)</span></div>
                            @endforeach
                        </div>
                        <div class="progress mt-2" style="height: 0.6rem;">
                            @foreach ($quem as $key => [$label, $cor])
                                <div class="progress-bar" style="width: {{ $canc['quem_pct'][$key] }}%; background-color: {{ $cor }}"></div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
            @include('dashboard.partials.motivos-table', ['tipo' => 'cancelamentos'] + $tabelas['cancelamentos'])
            @if ($canc['correcoes']['total'] > 0)
                <div class="dm-correcoes">
                    <div class="dm-correcoes-head">
                        <h6 class="mb-0">Correções da agenda</h6>
                        <span class="dm-kpi-sub mt-0">{{ $num($canc['canceladas']) }} canceladas = {{ $num($canc['total']) }} {{ $canc['total'] === 1 ? 'cancelamento' : 'cancelamentos' }} + {{ $num($canc['correcoes']['total']) }} {{ $canc['correcoes']['total'] === 1 ? 'correção' : 'correções' }}. As correções não entram nos números acima.</span>
                    </div>
                    <div class="dm-split-legend dm-split-legend--row">
                        @foreach ($canc['correcoes']['motivos'] as $m)
                            <span class="{{ $canDrill ? 'dd-cell' : '' }}" {!! $abre($m['total'], 'correcoes', $m['label'], ['motivo' => $m['key']]) !!}><strong class="dd-cell-num">{{ $num($m['total']) }}</strong> {{ $m['label'] }}</span>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <div class="tab-pane" id="dmPaneFaltas" role="tabpanel" aria-labelledby="dmTabFaltas" tabindex="0">
            <div class="card-body">
                <div class="dm-stat-list dm-stat-list--3">
                    <div class="{{ $canDrill && $falt['total'] > 0 ? 'dd-cell' : '' }}" {!! $abre($falt['total'], 'faltas', 'Faltas') !!}>
                        <div class="value"><span class="dd-cell-num">{{ $num($falt['total']) }}</span> <small class="dm-stat-pct">{{ $pct($falt['pct']) }}</small></div>
                        <div class="label">Faltas</div>
                        <div class="dm-kpi-sub">das marcações já passadas</div>
                    </div>
                    <div class="{{ $canDrill && $falt['clientes'] > 0 ? 'dd-cell' : '' }}" {!! $abre($falt['clientes'], 'faltas_clientes', 'Clientes que faltaram') !!}>
                        <div class="value"><span class="dd-cell-num">{{ $num($falt['clientes']) }}</span></div>
                        <div class="label">Clientes que faltaram</div>
                    </div>
                    <div class="{{ $canDrill && $falt['repetentes'] > 0 ? 'dd-cell' : '' }}" {!! $abre($falt['repetentes'], 'faltas_repetentes', 'Clientes com 2 ou mais faltas') !!}>
                        <div class="value"><span class="dd-cell-num">{{ $num($falt['repetentes']) }}</span></div>
                        <div class="label">Clientes com 2 ou mais faltas</div>
                        <div class="dm-kpi-sub">neste período</div>
                    </div>
                </div>
            </div>
            @include('dashboard.partials.motivos-table', ['tipo' => 'faltas'] + $tabelas['faltas'])
            @if (count($faltasClientes) > 0)
                <div class="dm-subhead">
                    <h6 class="mb-0">Clientes com faltas</h6>
                    @if ($canDrill && $falt['clientes'] > count($faltasClientes))
                        <button type="button" class="dd-sublink" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('faltas_clientes', $period['start'], $period['end'], 'Clientes que faltaram · '.$period['label']) !!}>Ver todas ({{ $num($falt['clientes']) }})</button>
                    @endif
                </div>
                <div class="table-responsive">
                    <table class="table dm-table">
                        <thead>
                            <tr>
                                <th>Cliente</th>
                                <th class="num">Faltas</th>
                                <th class="num">Marcações</th>
                                <th class="num">Última falta</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($faltasClientes as $f)
                                <tr>
                                    <td><a href="{{ route('clientes.show', $f['client_id']) }}">{{ $f['nome'] }}</a></td>
                                    <td class="num {{ $f['faltas'] >= 2 ? 'dm-pct-warn' : '' }}">{{ $f['faltas'] }}</td>
                                    <td class="num">{{ $f['marcacoes'] }}</td>
                                    <td class="num muted">{{ $f['ultima']->format('d/m/Y') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>

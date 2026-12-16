@extends('partials.layouts.main')
@section('title', 'Dashboard - Marcações | Beauty CRM')

@section('css')
@include('dashboard.partials.dm-styles')
@endsection

@section('content')
@php
    $k = $dash['kpis'];
    $v = $dash['variacao'];
    $periodKey = $period['key'];
    $cmpLabel = $dash['comparacao'];
    $trend = function (?float $value, bool $higherIsBad = false) use ($cmpLabel) {
        if ($value === null) {
            return '';
        }
        $dir = $value > 0 ? 'up' : ($value < 0 ? 'down' : '');
        $sign = $value > 0 ? '+' : '';
        $cls = trim('dm-trend '.$dir.($higherIsBad ? ' bad' : ''));

        return '<span class="'.$cls.'" title="vs '.e((string) $cmpLabel).'">'.$sign.number_format($value, 1, ',', ' ').'%</span>';
    };
    $num = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $pct = fn ($n) => number_format((float) $n, 1, ',', ' ').'%';
    // Números clicáveis → offcanvas com a lista (dashboard.partials.drilldown-offcanvas).
    $canDrill = (bool) (auth()->user()?->canAccessRoute('dashboard.detalhe.marcacoes'));
    $dd = function (string $metrica, string $title) use ($canDrill, $period): string {
        if (! $canDrill) {
            return '';
        }

        return 'data-dd-metrica="'.e($metrica).'" data-dd-desde="'.e($period['start']->toDateString()).'"'
            .' data-dd-ate="'.e($period['end']->toDateString()).'" data-dd-title="'.e($title.' · '.$period['label']).'"';
    };
    $ddCard = fn (string $metrica, string $title): string => $canDrill
        ? 'role="button" tabindex="0" aria-label="Ver lista: '.e($title).'" '.$dd($metrica, $title)
        : '';
@endphp

@if (session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

@include('dashboard.partials.period-filter', [
    'title' => 'Marcações',
    'action' => route('dashboard.marcacoes'),
    'formId' => 'dash-marcacoes-filters',
])

{{-- Indicadores --}}
<div class="dm-kpis">
    <div class="dash-kpi" {!! $ddCard('marcacoes', 'Marcações') !!}>
        <div class="dash-kpi-icon primary"><i class="ph-duotone ph-calendar-check"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['total']) }}{!! $trend($v['total']) !!}</div>
            <div class="dash-kpi-label">Marcações</div>
            <div class="dm-kpi-sub">
                @if ($canDrill)
                    <button type="button" class="dd-sublink" {!! $dd('realizadas', 'Marcações realizadas') !!}>{{ $num($k['realizadas']) }} realizadas</button>
                    · <button type="button" class="dd-sublink" {!! $dd('futuras', 'Marcações por realizar') !!}>{{ $num($k['futuras']) }} por realizar</button>
                @else
                    {{ $num($k['realizadas']) }} realizadas · {{ $num($k['futuras']) }} por realizar
                @endif
            </div>
        </div>
    </div>
    <div class="dash-kpi" {!! $ddCard('faltas', 'Faltas') !!}>
        <div class="dash-kpi-icon danger"><i class="ph-duotone ph-user-minus"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['faltas']) }}{!! $trend($v['faltas'], true) !!}</div>
            <div class="dash-kpi-label">Faltas</div>
            <div class="dm-kpi-sub">{{ $pct($k['pct_faltas']) }} das marcações já passadas</div>
        </div>
    </div>
    <div class="dash-kpi" {!! $ddCard('canceladas', 'Canceladas') !!}>
        <div class="dash-kpi-icon warning"><i class="ph-duotone ph-calendar-x"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['canceladas']) }}{!! $trend($v['canceladas'], true) !!}</div>
            <div class="dash-kpi-label">Canceladas</div>
            <div class="dm-kpi-sub">{{ $pct($k['pct_canceladas']) }} do total marcado</div>
        </div>
    </div>
    <div class="dash-kpi" {!! $ddCard('clientes', 'Clientes') !!}>
        <div class="dash-kpi-icon success"><i class="ph-duotone ph-users-three"></i></div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{{ $num($k['clientes']) }}{!! $trend($v['clientes']) !!}</div>
            <div class="dash-kpi-label">Clientes</div>
            <div class="dm-kpi-sub">
                {{ number_format($k['horas'], 0, ',', ' ') }} h de serviço
                @if ($k['duracao_media']) · {{ $k['duracao_media'] }} min por marcação @endif
                · {{ $k['pct_online'] }}% pelo booking
            </div>
        </div>
    </div>
</div>

{{-- Evolução --}}
@php
    $series = $dash['series'];
    $groupingLabels = ['dia' => 'Por dia', 'semana' => 'Por semana', 'mes' => 'Por mês'];
@endphp
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h5 class="card-title mb-0">Evolução</h5>
        <div class="d-flex flex-wrap align-items-center gap-2 dm-series-tools">
            <div class="dash-chart-tabs" id="dmSeriesTabs" role="tablist">
                <button type="button" class="dash-chart-tab active" data-metric="total">Marcações</button>
                <button type="button" class="dash-chart-tab" data-metric="realizadas">Realizadas</button>
                <button type="button" class="dash-chart-tab" data-metric="faltas">Faltas</button>
                <button type="button" class="dash-chart-tab" data-metric="canceladas">Canceladas</button>
                <button type="button" class="dash-chart-tab" data-metric="online">Booking</button>
            </div>
            <select class="form-select form-select-sm w-auto" form="dash-marcacoes-filters" name="agrupar" aria-label="Agrupar"
                onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                <option value="" @selected($groupingRequested === 'auto')>Automático ({{ mb_strtolower($groupingLabels[$grouping]) }})</option>
                @foreach ($groupingLabels as $gKey => $gLabel)
                    <option value="{{ $gKey }}" @selected($groupingRequested === $gKey)>{{ $gLabel }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="card-body">
        <div id="dmSeriesChart" class="{{ $canDrill ? 'dd-chart' : '' }}" style="min-height: 320px;"></div>
    </div>
</div>

{{-- Proporções --}}
@php
    $c = $dash['confirmacao'];
    $cc = $dash['confirmacao_canal'];
    $ch = $dash['canal'];
    $estados = $dash['estados'];
@endphp
<div class="dm-grid-2" style="align-items: stretch;">
    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Confirmação e origem</h5></div>
        <div class="card-body">
            <div class="dm-split">
                <h6>Confirmadas vs não confirmadas</h6>
                <div class="dm-split-legend">
                    <div class="d-flex align-items-center gap-2"><span class="dash-traffic-dot" style="--dot-color: var(--success-color)"></span><span @if ($canDrill && $c['confirmadas'] > 0) class="dd-cell" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('confirmadas', $period['start'], $period['end'], 'Confirmadas · '.$period['label']) !!} @endif><strong class="dd-cell-num">{{ $num($c['confirmadas']) }}</strong> confirmadas ({{ $c['pct_confirmadas'] }}%)</span></div>
                    <div class="d-flex align-items-center gap-2"><span class="dash-traffic-dot" style="--dot-color: var(--warning-color)"></span><span @if ($canDrill && $c['nao_confirmadas'] > 0) class="dd-cell" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('nao_confirmadas', $period['start'], $period['end'], 'Não confirmadas · '.$period['label']) !!} @endif><strong class="dd-cell-num">{{ $num($c['nao_confirmadas']) }}</strong> não confirmadas ({{ $c['pct_nao_confirmadas'] }}%)</span></div>
                    <div class="total">Sem faltas nem canceladas · {{ $num($c['total']) }} marcações</div>
                </div>
                <div class="progress mt-2" style="height: 1.25rem;">
                    @if ($c['total'] > 0)
                        <div class="progress-bar bg-success" style="width: {{ $c['pct_confirmadas'] }}%">{{ $c['pct_confirmadas'] }}%</div>
                        <div class="progress-bar bg-warning text-dark" style="width: {{ $c['pct_nao_confirmadas'] }}%">{{ $c['pct_nao_confirmadas'] }}%</div>
                    @else
                        <div class="progress-bar bg-secondary" style="width: 100%">Sem marcações</div>
                    @endif
                </div>
            </div>
            <div class="dm-split">
                <h6>Confirmadas por SMS vs Email</h6>
                <div class="dm-split-legend">
                    <div class="d-flex align-items-center gap-2"><span class="dash-traffic-dot" style="--dot-color: #14b8a6"></span><span @if ($canDrill && $cc['sms'] > 0) class="dd-cell" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('confirmadas_sms', $period['start'], $period['end'], 'Confirmadas por SMS · '.$period['label']) !!} @endif><strong class="dd-cell-num">{{ $num($cc['sms']) }}</strong> por SMS ({{ $cc['pct_sms'] }}%)</span></div>
                    <div class="d-flex align-items-center gap-2"><span class="dash-traffic-dot" style="--dot-color: #8b5cf6"></span><span @if ($canDrill && $cc['email'] > 0) class="dd-cell" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('confirmadas_email', $period['start'], $period['end'], 'Confirmadas por email · '.$period['label']) !!} @endif><strong class="dd-cell-num">{{ $num($cc['email']) }}</strong> por email ({{ $cc['pct_email'] }}%)</span></div>
                    <div class="total" title="Confirmadas pela equipa, terminadas sem confirmação da cliente ou anteriores a este registo">{{ $num($cc['sem_canal']) }} {{ $cc['sem_canal'] === 1 ? 'confirmada' : 'confirmadas' }} sem canal registado</div>
                </div>
                <div class="progress mt-2" style="height: 1.25rem;">
                    @if ($cc['total'] > 0)
                        <div class="progress-bar dm-bar-sms" style="width: {{ $cc['pct_sms'] }}%">{{ $cc['pct_sms'] }}%</div>
                        <div class="progress-bar dm-bar-email" style="width: {{ $cc['pct_email'] }}%">{{ $cc['pct_email'] }}%</div>
                    @else
                        <div class="progress-bar bg-secondary" style="width: 100%">Sem confirmações por SMS ou email</div>
                    @endif
                </div>
            </div>
            <div class="dm-split">
                <h6>Agenda vs Booking</h6>
                <div class="dm-split-legend">
                    <div class="d-flex align-items-center gap-2"><span class="dash-traffic-dot" style="--dot-color: var(--accent-color, #4f6bed)"></span><span @if ($canDrill && $ch['agenda'] > 0) class="dd-cell" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('canal_agenda', $period['start'], $period['end'], 'Pela agenda · '.$period['label']) !!} @endif><strong class="dd-cell-num">{{ $num($ch['agenda']) }}</strong> pela agenda ({{ $ch['pct_agenda'] }}%)</span></div>
                    <div class="d-flex align-items-center gap-2"><span class="dash-traffic-dot" style="--dot-color: #e8559a"></span><span @if ($canDrill && $ch['booking'] > 0) class="dd-cell" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('canal_booking', $period['start'], $period['end'], 'Pelo booking · '.$period['label']) !!} @endif><strong class="dd-cell-num">{{ $num($ch['booking']) }}</strong> pelo booking ({{ $ch['pct_booking'] }}%)</span></div>
                    <div class="total">{{ $num($ch['total']) }} marcações</div>
                </div>
                <div class="progress mt-2" style="height: 1.25rem;">
                    @if ($ch['total'] > 0)
                        <div class="progress-bar dm-bar-agenda" style="width: {{ $ch['pct_agenda'] }}%">{{ $ch['pct_agenda'] }}%</div>
                        <div class="progress-bar dm-bar-booking" style="width: {{ $ch['pct_booking'] }}%">{{ $ch['pct_booking'] }}%</div>
                    @else
                        <div class="progress-bar bg-secondary" style="width: 100%">Sem marcações</div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Estado das marcações</h5></div>
        <div class="card-body">
            @if (count($estados) > 0)
                <div id="dmEstadosChart" class="{{ $canDrill ? 'dd-chart' : '' }}"></div>
            @else
                <div class="dm-empty">Sem marcações neste período.</div>
            @endif
        </div>
    </div>
</div>

{{-- Mapa de calor + cancelamentos --}}
@php
    $heat = $dash['heatmap'];
    $canc = $dash['cancelamentos'];
@endphp
<div class="dm-grid-2" style="grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);">
    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Quando há mais marcações</h5></div>
        <div class="card-body">
            @if ($heat['max'] > 0)
                <div class="dm-heat">
                    <table>
                        <thead>
                            <tr>
                                <th class="day"></th>
                                @foreach ($heat['hours'] as $h)
                                    <th>{{ $h }}h</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($heat['days'] as $d => $dayLabel)
                                <tr>
                                    <th class="day">{{ $dayLabel }}</th>
                                    @foreach ($heat['values'][$d] as $value)
                                        @php $ratio = $heat['max'] > 0 ? round($value / $heat['max'], 2) : 0; @endphp
                                        <td style="--v: {{ $ratio }}" class="{{ $ratio >= 0.55 ? 'strong' : '' }}" title="{{ $dayLabel }} · {{ $heat['hours'][$loop->index] }}h · {{ $value }} marcações">{{ $value ?: '' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="dm-heat-legend">
                    Menos
                    <span style="background: var(--background-color)"></span>
                    <span style="background: color-mix(in srgb, var(--accent-color, #4f6bed) 35%, var(--background-color))"></span>
                    <span style="background: color-mix(in srgb, var(--accent-color, #4f6bed) 70%, var(--background-color))"></span>
                    <span style="background: var(--accent-color, #4f6bed)"></span>
                    Mais · hora de início, sem canceladas
                </div>
            @else
                <div class="dm-empty">Sem marcações neste período.</div>
            @endif
        </div>
    </div>

    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Cancelamentos</h5></div>
        <div class="card-body">
            <div class="dm-stat-list">
                <div>
                    <div class="value">{{ $num($canc['total']) }}</div>
                    <div class="label">Canceladas</div>
                </div>
                <div>
                    <div class="value">
                        @if ($canc['antecedencia_media_horas'] === null)
                            —
                        @elseif ($canc['antecedencia_media_horas'] >= 48)
                            {{ number_format($canc['antecedencia_media_horas'] / 24, 1, ',', ' ') }} dias
                        @else
                            {{ number_format($canc['antecedencia_media_horas'], 0, ',', ' ') }} h
                        @endif
                    </div>
                    <div class="label">Antecedência média</div>
                </div>
                <div>
                    <div class="value">{{ $num($canc['em_cima_da_hora']) }}</div>
                    <div class="label">Com menos de 24 h</div>
                </div>
                <div>
                    <div class="value">{{ $canc['pct_dentro_prazo'] === null ? '—' : $canc['pct_dentro_prazo'].'%' }}</div>
                    <div class="label">Avisaram dentro do prazo</div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Equipa + serviços --}}
@php
    $equipa = $dash['equipa'];
    $servicos = $dash['servicos'];
    // Células clicáveis da tabela Equipa → mesmas listas do topo, só dessa técnica.
    $teamCell = function (int $n, string $metric, string $title, int $userId, string $suffix = '') use ($num, $canDrill, $period): string {
        if (! $canDrill || $n <= 0) {
            return '<td class="num">'.$num($n).$suffix.'</td>';
        }
        $attrs = \App\Services\Dashboard\DashboardDrilldownService::attrs($metric, $period['start'], $period['end'], $title.' · '.$period['label'], ['tecnica' => $userId]);

        return '<td class="num dd-cell" role="button" tabindex="0" '.$attrs.'><span class="dd-cell-num">'.$num($n).'</span>'.$suffix.'</td>';
    };
    $teamRow = function (array $t) use ($num, $teamCell) {
        $faltasCls = $t['pct_faltas'] >= 10 ? 'dm-pct-warn' : 'muted';
        $uid = (int) $t['user_id'];

        return '<tr>'
            .'<td>'.e($t['nome']).'</td>'
            .$teamCell((int) $t['total'], 'marcacoes', 'Marcações de '.$t['nome'], $uid)
            .'<td class="num">'.number_format($t['horas'], 0, ',', ' ').' h</td>'
            .$teamCell((int) $t['clientes'], 'clientes', 'Clientes de '.$t['nome'], $uid)
            .$teamCell((int) $t['faltas'], 'faltas', 'Faltas de '.$t['nome'], $uid, ' <span class="'.$faltasCls.'">('.number_format($t['pct_faltas'], 1, ',', ' ').'%)</span>')
            .$teamCell((int) $t['canceladas'], 'canceladas', 'Canceladas de '.$t['nome'], $uid, ' <span class="muted">('.number_format($t['pct_canceladas'], 1, ',', ' ').'%)</span>')
            .'</tr>';
    };
@endphp
    <div class="card mb-4">
        <div class="card-header"><h5 class="card-title mb-0">Equipa</h5></div>
        <div class="card-body p-0">
            @if (count($equipa['ativas']) > 0)
                <div class="table-responsive">
                    <table class="table dm-table">
                        <thead>
                            <tr>
                                <th>Técnica</th>
                                <th class="num">Marcações</th>
                                <th class="num">Horas</th>
                                <th class="num">Clientes</th>
                                <th class="num">Faltas</th>
                                <th class="num">Canceladas</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($equipa['ativas'] as $t)
                                {!! $teamRow($t) !!}
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="dm-empty">Sem marcações da equipa ativa neste período.</div>
            @endif
            @if (count($equipa['inativas']) > 0)
                <details class="dm-inactive">
                    <summary>Mostrar membros inativos ({{ count($equipa['inativas']) }})</summary>
                    <div class="table-responsive">
                        <table class="table dm-table">
                            <tbody>
                                @foreach ($equipa['inativas'] as $t)
                                    {!! $teamRow($t) !!}
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </div>
    </div>

{{-- Faltas por cliente + por confirmar --}}
@php
    $faltasClientes = $dash['faltas_clientes'];
    $porConfirmar = $dash['por_confirmar'];
@endphp
<div class="dm-grid-2">
    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Serviços mais marcados</h5></div>
        <div class="card-body p-0">
            @if (count($servicos) > 0)
                <div class="table-responsive">
                    <table class="table dm-table">
                        <thead>
                            <tr>
                                <th>Serviço</th>
                                <th class="num">Vezes</th>
                                <th class="num">% do total</th>
                                <th class="num">vs anterior</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($servicos as $s)
                                {{-- A linha do serviço abre as marcações com esse serviço --}}
                                <tr @if ($canDrill && $s['total'] > 0) class="dd-clickable-row" role="button" tabindex="0" {!! \App\Services\Dashboard\DashboardDrilldownService::attrs('servico', $period['start'], $period['end'], $s['servico'].' · '.$period['label'], ['servico' => $s['servico'], 'categoria' => $s['categoria']]) !!} @endif>
                                    <td>
                                        {{ $s['servico'] }}
                                        @if ($s['categoria'])<div class="muted small">{{ $s['categoria'] }}</div>@endif
                                    </td>
                                    <td class="num">{{ $num($s['total']) }}</td>
                                    <td class="num">{{ number_format($s['pct'], 1, ',', ' ') }}%</td>
                                    <td class="num">{!! $s['novo'] ? '<span class="muted">novo</span>' : ($s['variacao'] === null ? '<span class="muted">—</span>' : $trend($s['variacao'])) !!}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="dm-empty">Sem serviços marcados neste período.</div>
            @endif
        </div>
    </div>

    <div class="card mb-0">
        <div class="card-header"><h5 class="card-title mb-0">Clientes com faltas</h5></div>
        <div class="card-body p-0">
            @if (count($faltasClientes) > 0)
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
            @else
                <div class="dm-empty">Nenhuma falta neste período. 🎉</div>
            @endif
        </div>
    </div>
</div>

    <div class="card mb-4">
        <div class="card-header d-flex align-items-center justify-content-between">
            <h5 class="card-title mb-0">Por confirmar nas próximas 48 h</h5>
            <a href="{{ route('agenda.index') }}" class="small">Ver agenda</a>
        </div>
        <div class="card-body p-0">
            @if (count($porConfirmar) > 0)
                <div class="table-responsive">
                    <table class="table dm-table">
                        <thead>
                            <tr>
                                <th>Quando</th>
                                <th>Cliente</th>
                                <th>Técnica</th>
                                <th>Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (array_slice($porConfirmar, 0, 8) as $p)
                                <tr>
                                    <td class="text-nowrap">
                                        <a href="{{ route('agenda.index', ['event' => $p['id'], 'date' => $p['inicio']->format('Y-m-d')]) }}">
                                            {{ $p['inicio']->isToday() ? 'Hoje' : ($p['inicio']->isTomorrow() ? 'Amanhã' : $p['inicio']->format('d/m')) }}, {{ $p['inicio']->format('H:i') }}
                                        </a>
                                    </td>
                                    <td>
                                        {{ $p['cliente'] }}
                                        @if ($p['telefone'] !== '')<div class="small"><a class="muted" href="tel:{{ preg_replace('/\s+/', '', $p['telefone']) }}">{{ $p['telefone'] }}</a></div>@endif
                                    </td>
                                    <td>{{ $p['tecnica'] }}</td>
                                    <td class="muted">{{ $p['estado'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (count($porConfirmar) > 8)
                    <div class="small px-3 py-2 border-top"><a href="{{ route('agenda.index') }}">e mais {{ count($porConfirmar) - 8 }}{{ count($porConfirmar) >= 30 ? '+' : '' }} na agenda</a></div>
                @endif
            @else
                <div class="dm-empty">Tudo confirmado para as próximas 48 horas.</div>
            @endif
        </div>
    </div>

@if ($canDrill)
    @include('dashboard.partials.drilldown-offcanvas')
@endif
@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var css = getComputedStyle(document.documentElement);
    var color = function (name, fallback) { return (css.getPropertyValue(name) || '').trim() || fallback; };
    var accent = color('--accent-color', '#6366f1');
    var muted = color('--muted-color', '#6b7280');
    var border = color('--border-color', '#e5e7eb');

    var series = @json($dash['series']);
    var prevLabel = @json($period['prev_short']);
    var metricColors = {
        total: accent,
        realizadas: color('--success-color', '#10b981'),
        faltas: color('--danger-color', '#ef4444'),
        canceladas: color('--warning-color', '#f59e0b'),
        online: '#e8559a'
    };
    var metricNames = { total: 'Marcações', realizadas: 'Realizadas', faltas: 'Faltas', canceladas: 'Canceladas', online: 'Pelo booking' };
    // Clique numa barra → lista dessa barra (mesma conta da série): separador ativo → métrica do offcanvas.
    var drillMetric = { total: 'marcacoes', realizadas: 'ativas', faltas: 'faltas', canceladas: 'canceladas', online: 'canal_booking' };
    var currentMetric = 'total';
    var canDrill = @json((bool) $canDrill) && typeof window.dashDrillOpen === 'function';
    var fmtDay = function (d) { return d.split('-').reverse().join('/'); };

    function seriesFor(metric) {
        return [
            { name: metricNames[metric], type: 'column', data: series.data[metric] },
            { name: prevLabel, type: 'line', data: series.prev[metric] }
        ];
    }

    var chartEl = document.querySelector('#dmSeriesChart');
    if (chartEl && window.ApexCharts) {
        var chartOpts = {
            series: seriesFor('total'),
            chart: { height: 320, fontFamily: 'inherit', toolbar: { show: false }, animations: { enabled: true, speed: 350 } },
            plotOptions: { bar: { borderRadius: 5, columnWidth: series.categories.length > 40 ? '80%' : '55%' } },
            colors: [metricColors.total, muted],
            stroke: { width: [0, 2], dashArray: [0, 5], curve: 'straight' },
            dataLabels: { enabled: false },
            legend: { position: 'top', horizontalAlign: 'right', fontSize: '12px' },
            xaxis: {
                categories: series.categories,
                axisBorder: { show: false },
                axisTicks: { show: false },
                labels: { rotate: -45, hideOverlappingLabels: true, style: { colors: muted, fontSize: '11px' } },
                tickAmount: window.innerWidth < 600 ? Math.min(6, series.categories.length) : (series.categories.length > 31 ? 16 : undefined)
            },
            yaxis: { min: 0, forceNiceScale: true, labels: { style: { colors: muted, fontSize: '12px' }, formatter: function (v) { return Math.round(v); } } },
            grid: { borderColor: border, strokeDashArray: 4, xaxis: { lines: { show: false } } },
            tooltip: { shared: true, intersect: false },
            states: { active: { filter: { type: 'none' } } }
        };
        if (canDrill) {
            chartOpts.chart.events = window.dashDrillChartEvents(function (seriesIndex, i) {
                if (seriesIndex !== 0 || !series.ranges[i]) return; // a linha é o período anterior
                var r = series.ranges[i];
                window.dashDrillOpen({ metrica: drillMetric[currentMetric], desde: r[0], ate: r[1] },
                    metricNames[currentMetric] + ' · ' + (r[0] === r[1] ? fmtDay(r[0]) : fmtDay(r[0]) + ' – ' + fmtDay(r[1])));
            });
        }
        var chart = new ApexCharts(chartEl, chartOpts);
        chart.render();

        document.querySelectorAll('#dmSeriesTabs [data-metric]').forEach(function (tab) {
            tab.addEventListener('click', function () {
                var metric = this.getAttribute('data-metric');
                currentMetric = metric;
                document.querySelectorAll('#dmSeriesTabs [data-metric]').forEach(function (t) { t.classList.toggle('active', t === tab); });
                chart.updateOptions({ colors: [metricColors[metric], muted] }, false, false);
                chart.updateSeries(seriesFor(metric));
            });
        });
    }

    var estados = @json($dash['estados']);
    var estadosEl = document.querySelector('#dmEstadosChart');
    if (estadosEl && window.ApexCharts && estados.length) {
        var statusColors = {
            agendado: '#94a3b8', notificado: '#f0abfc', confirmado: color('--success-color', '#10b981'),
            chegou: '#22d3ee', iniciado: '#818cf8', terminado: '#a78bfa', completo: accent,
            faltou: color('--danger-color', '#ef4444'), cancelado: color('--warning-color', '#f59e0b')
        };
        new ApexCharts(estadosEl, {
            series: estados.map(function (e) { return e.total; }),
            labels: estados.map(function (e) { return e.label; }),
            colors: estados.map(function (e) { return statusColors[e.status] || muted; }),
            legend: { position: 'bottom', fontSize: '12px' },
            dataLabels: { enabled: false },
            plotOptions: { pie: { donut: { size: '62%', labels: { show: true, total: { show: true, label: 'Total', fontSize: '12px' } } } } },
            stroke: { width: 2 },
            states: { active: { filter: { type: 'none' } } },
            chart: { type: 'donut', height: 280, fontFamily: 'inherit', events: canDrill ? window.dashDrillChartEvents(function (s, i) {
                var e = estados[i];
                if (!e) return;
                window.dashDrillOpen({ metrica: 'marcacoes_estado', estado: e.status, desde: @json($period['start']->toDateString()), ate: @json($period['end']->toDateString()) },
                    e.label + ' · ' + @json($period['label']));
            }) : {} }
        }).render();
    }
});
</script>
@endsection

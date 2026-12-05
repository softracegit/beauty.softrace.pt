@extends('partials.layouts.main')
@section('title', 'Posto | Beauty CRM')

{{-- Página do posto (CRM bloqueado): a loja toda, hoje. PostoDashboardService. Sem €, contactos nem fichas. --}}
@section('content')
@php
    $kpiDefs = [
        'posto_hoje' => ['label' => 'Marcações hoje', 'icon' => 'ph-calendar-dot', 'tone' => 'primary', 'day' => $today],
        'posto_por_chegar' => ['label' => 'Por chegar', 'icon' => 'ph-hourglass-medium', 'tone' => 'info', 'day' => $today],
        'posto_na_loja' => ['label' => 'A decorrer agora', 'icon' => 'ph-storefront', 'tone' => 'warning', 'day' => $today],
        'posto_concluidas' => ['label' => 'Concluídas', 'icon' => 'ph-check-circle', 'tone' => 'success', 'day' => $today],
        'posto_faltas' => ['label' => 'Faltas hoje', 'icon' => 'ph-user-minus', 'tone' => 'danger', 'day' => $today],
        'posto_amanha' => ['label' => 'Amanhã por confirmar', 'icon' => 'ph-calendar-check', 'tone' => 'primary', 'day' => $tomorrow],
    ];
@endphp

@if (session('status'))
    <div class="alert alert-info alert-dismissible fade show" role="alert">
        {{ session('status') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

<div class="dash-welcome mb-4">
    <div class="d-flex align-items-center justify-content-between gap-3 w-100 flex-wrap">
        <div class="dash-welcome-content">
            <h2 class="dash-welcome-title mb-1">Olá, Receção{{ $storeName !== '' ? ' '.$storeName : '' }}</h2>
            <p class="dash-welcome-text mb-0">Resumo da loja — {{ $mesLabel }}.</p>
        </div>
        <div class="dash-welcome-actions flex-shrink-0">
            <a href="{{ route('agenda.index') }}" class="btn btn-primary">
                <i class="ph ph-calendar-blank me-2"></i> Ver agenda
            </a>
        </div>
    </div>
</div>

<div class="posto-kpis mb-4">
    @foreach ($kpiDefs as $metric => $d)
        @include('dashboard.partials.ops-kpi-card', [
            'iconClass' => $d['tone'],
            'icon' => 'ph-duotone '.$d['icon'],
            'value' => $kpis[$metric],
            'label' => $d['label'],
            'drill' => $kpis[$metric] > 0 ? ['metrica' => $metric, 'desde' => $d['day'], 'ate' => $d['day'], 'title' => $d['label']] : null,
        ])
    @endforeach
</div>

@include('dashboard.partials.quadro-do-dia', ['quadro' => $quadro])

{{-- Amanhã por confirmar --}}
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 class="card-title mb-0">Amanhã por confirmar</h5>
            <div class="small text-muted">Confirmar na agenda (os contactos não aparecem com o CRM bloqueado)</div>
        </div>
        @if ($amanhaTotal > count($amanha))
            <button type="button" class="btn btn-sm btn-outline-primary" data-dd-metrica="posto_amanha" data-dd-desde="{{ $tomorrow }}" data-dd-ate="{{ $tomorrow }}" data-dd-title="Amanhã por confirmar">Ver todas ({{ $amanhaTotal }})</button>
        @endif
    </div>
    <div class="card-body pt-2">
        @if (count($amanha) === 0)
            <div class="dm-empty">Tudo confirmado para amanhã.</div>
        @else
            <ul class="posto-next posto-next--wide">
                @foreach ($amanha as $p)
                    <li>
                        <a href="{{ $p['agenda_url'] }}">
                            <span class="posto-next-time">{{ $p['hora'] }}</span>
                            <span class="posto-next-main">
                                <span class="posto-next-name">{{ $p['cliente'] }}@if ($p['aniversario'])<span class="posto-bday"><i class="ph ph-cake"></i> {{ $p['aniversario_label'] }}</span>@endif</span>
                                <span class="posto-next-meta">{{ $p['servicos'] }} · {{ $p['tecnica'] ?? '—' }}</span>
                            </span>
                            <span class="posto-next-state dd-status dd-status--muted">{{ $p['estado'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>

@include('dashboard.partials.dm-styles')
@include('dashboard.partials.drilldown-offcanvas')
<style>
    .posto-kpis { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 1rem; }
    @media (max-width: 1699px) { .posto-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 575px) { .posto-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; } }
</style>
@endsection

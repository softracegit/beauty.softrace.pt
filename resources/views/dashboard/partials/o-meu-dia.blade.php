{{-- Página inicial da técnica: a coluna dela no quadro do dia (PostoDashboardService::tecnica), com todas as marcações seguintes.
     Cada marcação abre na agenda. --}}
@php
@endphp
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 class="card-title mb-0">O meu dia</h5>
            <div class="small text-muted">{{ $hoje }} {{ $hoje === 1 ? 'marcação' : 'marcações' }} hoje · {{ $concluidas }} {{ $concluidas === 1 ? 'feita' : 'feitas' }}</div>
        </div>
        <span class="dd-status dd-status--{{ $dia['estado']['tone'] }}">{{ $dia['estado']['label'] }}</span>
    </div>
    <div class="card-body">
        <div class="meu-dia">
            <div class="meu-dia-now">
                @if ($dia['agora'])
                    <a href="{{ $dia['agora']['agenda_url'] }}" class="posto-now {{ $dia['agora']['pausa'] ? 'is-pausa' : '' }}">
                        <span class="posto-now-label">Agora · {{ $dia['agora']['hora'] }}–{{ $dia['agora']['fim'] }}</span>
                        <span class="posto-now-title">{{ $dia['agora']['pausa'] ? ($dia['agora']['servicos'] ?: 'Pausa') : $dia['agora']['cliente'] }}@if ($dia['agora']['primeira'])<span class="posto-first"><i class="ph ph-calendar-star"></i> 1.ª visita</span>@endif @if ($dia['agora']['aniversario'])<span class="posto-bday"><i class="ph ph-cake"></i> {{ $dia['agora']['aniversario_label'] }}</span>@endif</span>
                        @unless ($dia['agora']['pausa'])
                            <span class="posto-now-meta">{{ $dia['agora']['servicos'] }} · {{ $dia['agora']['estado'] }}</span>
                        @endunless
                    </a>
                @else
                    <div class="posto-now is-pausa">
                        <span class="posto-now-label">Agora</span>
                        <span class="posto-now-title">{{ count($dia['proximas']) > 0 ? 'Livre' : 'Sem mais marcações hoje' }}</span>
                        @if (count($dia['proximas']) > 0)
                            <span class="posto-now-meta">Próxima às {{ $dia['proximas'][0]['hora'] }}</span>
                        @endif
                    </div>
                @endif
            </div>
            <div class="meu-dia-next">
                <div class="posto-next-label">A seguir</div>
                @if (count($dia['proximas']) === 0)
                    <div class="posto-empty mt-1">{{ $hoje > 0 ? 'Não há mais marcações hoje.' : 'Sem marcações hoje.' }}</div>
                @else
                    <ul class="posto-next posto-next--wide">
                        @foreach ($dia['proximas'] as $p)
                            <li>
                                <a href="{{ $p['agenda_url'] }}">
                                    <span class="posto-next-time">{{ $p['hora'] }}</span>
                                    <span class="posto-next-main">
                                        <span class="posto-next-name">{{ $p['pausa'] ? ($p['servicos'] ?: 'Pausa') : $p['cliente'] }}@if ($p['primeira'])<span class="posto-first"><i class="ph ph-calendar-star"></i> 1.ª visita</span>@endif @if ($p['aniversario'])<span class="posto-bday"><i class="ph ph-cake"></i> {{ $p['aniversario_label'] }}</span>@endif</span>
                                        @unless ($p['pausa'])
                                            <span class="posto-next-meta">{{ $p['servicos'] }}{{ $p['fim'] ? ' · até '.$p['fim'] : '' }}</span>
                                        @endunless
                                    </span>
                                    @unless ($p['pausa'])
                                        <span class="posto-next-state dd-status dd-status--{{ \App\Models\CalendarEvent::statusTone($p['status']) }}">{{ $p['estado'] }}</span>
                                    @endunless
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>
@include('dashboard.partials.quadro-styles')
@once
<style>
    .meu-dia { display: grid; grid-template-columns: minmax(220px, 1fr) minmax(0, 2fr); gap: 1.25rem; align-items: start; }
    @media (max-width: 767px) { .meu-dia { grid-template-columns: minmax(0, 1fr); gap: 1rem; } }
</style>
@endonce

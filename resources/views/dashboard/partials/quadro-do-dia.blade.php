{{-- Quadro do dia por técnica: agora, livre até e as próximas. Dados: PostoDashboardService::quadro (via build() ou rececao()).
     Usado na página do posto e na página inicial da receção. Cada marcação abre na agenda. --}}
@php
@endphp
{{-- Quadro do dia por técnica --}}
<div class="card mb-4">
    <div class="card-header">
        <div>
            <h5 class="card-title mb-0">Quadro do dia</h5>
            <div class="small text-muted">O que cada técnica está a fazer agora e o que vem a seguir</div>
        </div>
    </div>
    <div class="card-body">
        @if (count($quadro) === 0)
            <div class="dm-empty">Não há técnicas ativas nesta loja.</div>
        @else
            <div class="posto-board">
                @foreach ($quadro as $t)
                    <section class="posto-col">
                        <header class="posto-col-head">
                            <span class="posto-col-who">
                                <img src="{{ $t['foto'] }}" alt="" class="posto-col-avatar" loading="lazy">
                                <span class="posto-col-name">{{ $t['nome'] }}</span>
                            </span>
                            <span class="dd-status dd-status--{{ $t['estado']['tone'] }}">{{ $t['estado']['label'] }}</span>
                        </header>

                        @if ($t['agora'])
                            <a href="{{ $t['agora']['agenda_url'] }}" class="posto-now {{ $t['agora']['pausa'] ? 'is-pausa' : '' }}">
                                <span class="posto-now-label">Agora · {{ $t['agora']['hora'] }}–{{ $t['agora']['fim'] }}</span>
                                <span class="posto-now-title">{{ $t['agora']['pausa'] ? ($t['agora']['servicos'] ?: 'Pausa') : $t['agora']['cliente'] }}@if ($t['agora']['primeira'])<span class="posto-first"><i class="ph ph-calendar-star"></i> 1.ª visita</span>@endif @if ($t['agora']['aniversario'])<span class="posto-bday"><i class="ph ph-cake"></i> {{ $t['agora']['aniversario_label'] }}</span>@endif</span>
                                @unless ($t['agora']['pausa'])
                                    <span class="posto-now-meta">{{ $t['agora']['servicos'] }} · {{ $t['agora']['estado'] }}</span>
                                @endunless
                            </a>
                        @endif

                        @if (count($t['proximas']) > 0)
                            <div class="posto-next-label">A seguir</div>
                            <ul class="posto-next">
                                @foreach ($t['proximas'] as $p)
                                    <li>
                                        <a href="{{ $p['agenda_url'] }}">
                                            <span class="posto-next-time">{{ $p['hora'] }}</span>
                                            <span class="posto-next-main">
                                                <span class="posto-next-name"><span class="posto-next-name-txt">{{ $p['pausa'] ? ($p['servicos'] ?: 'Pausa') : $p['cliente'] }}</span>@if ($p['primeira'])<span class="posto-flag posto-flag--first" title="1.ª visita" aria-label="1.ª visita"><i class="ph ph-calendar-star"></i></span>@endif @if ($p['aniversario'])<span class="posto-flag posto-flag--bday" title="{{ $p['aniversario_label'] }}" aria-label="{{ $p['aniversario_label'] }}"><i class="ph ph-cake"></i></span>@endif</span>
                                                @unless ($p['pausa'])
                                                    <span class="posto-next-meta">{{ $p['servicos'] }}</span>
                                                @endunless
                                            </span>
                                            @unless ($p['pausa'])
                                                <span class="posto-next-state dd-status dd-status--{{ \App\Models\CalendarEvent::statusTone($p['status']) }}">{{ $p['estado'] }}</span>
                                            @endunless
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                            @if ($t['mais'] > 0)
                                <div class="posto-more">+ {{ $t['mais'] }} {{ $t['mais'] === 1 ? 'marcação' : 'marcações' }} hoje</div>
                            @endif
                        @elseif (! $t['agora'])
                            <div class="posto-empty">{{ $t['total_hoje'] > 0 ? 'Sem mais marcações hoje.' : 'Sem marcações hoje.' }}</div>
                        @else
                            <div class="posto-empty">Sem mais marcações hoje.</div>
                        @endif
                    </section>
                @endforeach
            </div>
        @endif
    </div>
</div>
@include('dashboard.partials.quadro-styles')

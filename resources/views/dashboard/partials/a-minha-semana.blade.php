{{-- Página da técnica: cada dia da semana com horas marcadas, pausas e horário (mesma conta do dashboard Equipa).
     Cada dia abre a agenda nesse dia. --}}
<div class="card mb-4">
    <div class="card-header">
        <div>
            <h5 class="card-title mb-0">A minha semana</h5>
            <div class="small text-muted">Horas marcadas face ao meu horário</div>
        </div>
    </div>
    <div class="card-body">
        <ul class="semana-list">
            @foreach ($semana as $d)
                <li>
                    <a href="{{ $d['agenda_url'] }}" class="semana-day {{ $d['hoje'] ? 'is-today' : '' }} {{ $d['passado'] ? 'is-past' : '' }}">
                        <span class="semana-label">{{ $d['label'] }}</span>
                        @if ($d['folga'])
                            <span class="semana-bar semana-bar--off"></span>
                            <span class="semana-info">Folga</span>
                        @else
                            <span class="semana-bar" title="{{ $d['horas_marcacao'] }} marcadas{{ $d['minutos_pessoal'] > 0 ? ' · '.$d['horas_pessoal'].' de pausa' : '' }} · horário {{ $d['horas_capacidade'] }}">
                                <span class="semana-bar-m" style="width: {{ $d['bar_marcacao'] }}%"></span>
                                <span class="semana-bar-p" style="width: {{ $d['bar_pessoal'] }}%"></span>
                            </span>
                            <span class="semana-info">{{ $d['horas_marcacao'] }} de {{ $d['horas_capacidade'] }} · {{ $d['preenchimento'] }}%</span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="semana-legend"><span><i class="semana-dot semana-dot--m"></i> Marcações</span><span><i class="semana-dot semana-dot--p"></i> Pausas</span><span><i class="semana-dot"></i> Livre</span></div>
    </div>
</div>
@once
<style>
    .semana-list { list-style: none; margin: 0; padding: 0; }
    .semana-day { display: grid; grid-template-columns: 5.75rem minmax(0, 1fr) auto; align-items: center; gap: .75rem; padding: .45rem .35rem; border-radius: 8px; text-decoration: none; color: inherit; }
    .semana-day:hover { background: var(--background-color, #f5f6f8); }
    .semana-day.is-today .semana-label { color: var(--accent-color); }
    .semana-day.is-past { opacity: .6; }
    .semana-label { font-weight: 600; color: var(--heading-color); font-variant-numeric: tabular-nums; white-space: nowrap; }
    .semana-bar { display: flex; height: 10px; border-radius: 999px; overflow: hidden; background: rgba(0, 0, 0, .06); }
    .semana-bar--off { background: repeating-linear-gradient(45deg, rgba(0, 0, 0, .05), rgba(0, 0, 0, .05) 4px, transparent 4px, transparent 8px); }
    .semana-bar-m { background: var(--accent-color); }
    .semana-bar-p { background: rgba(0, 0, 0, .22); }
    .semana-info { font-size: .8125rem; color: var(--muted-color); white-space: nowrap; font-variant-numeric: tabular-nums; }
    .semana-legend { display: flex; flex-wrap: wrap; gap: 1rem; margin-top: .75rem; font-size: .75rem; color: var(--muted-color); }
    .semana-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: .25rem; background: rgba(0, 0, 0, .1); }
    .semana-dot--m { background: var(--accent-color); }
    .semana-dot--p { background: rgba(0, 0, 0, .22); }
    @media (max-width: 575px) { .semana-day { grid-template-columns: 5.5rem minmax(0, 1fr); } .semana-info { grid-column: 2; } }
</style>
@endonce

{{-- Página da técnica: blocos livres no horário dela nos próximos dias (TecnicaVagasService). Cada bloco abre a agenda nesse dia e hora. --}}
<div class="card mb-4">
    <div class="card-header">
        <div>
            <h5 class="card-title mb-0">As minhas próximas vagas</h5>
            <div class="small text-muted">Para marcar a próxima com a cliente ainda aqui · próximos {{ \App\Services\Dashboard\TecnicaVagasService::DIAS }} dias</div>
        </div>
    </div>
    <div class="card-body">
        @if (count($vagas) === 0)
            <div class="dm-empty">Sem vagas de {{ \App\Services\Dashboard\TecnicaVagasService::MIN_MINUTOS }} min ou mais nos próximos {{ \App\Services\Dashboard\TecnicaVagasService::DIAS }} dias.</div>
        @else
            <ul class="vagas-list">
                @foreach ($vagas as $dia)
                    <li class="vagas-day">
                        <span class="vagas-label">{{ $dia['label'] }}</span>
                        <span class="vagas-blocks">
                            @foreach ($dia['blocos'] as $b)
                                <a href="{{ $b['agenda_url'] }}" class="vagas-chip" title="{{ $b['minutos'] }} min livres">{{ $b['inicio'] }}–{{ $b['fim'] }}</a>
                            @endforeach
                            @if ($dia['mais'] > 0)
                                <span class="vagas-more">+ {{ $dia['mais'] }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
@once
<style>
    .vagas-list { list-style: none; margin: 0; padding: 0; }
    .vagas-day { display: flex; align-items: baseline; gap: 1rem; padding: .6rem 0; }
    .vagas-day + .vagas-day { border-top: 1px solid var(--border-color); }
    .vagas-label { flex: 0 0 9.5rem; font-weight: 600; color: var(--heading-color); }
    .vagas-blocks { display: flex; flex-wrap: wrap; gap: .4rem; min-width: 0; }
    .vagas-chip { display: inline-block; padding: .25rem .65rem; border-radius: 999px; font-size: .8125rem; font-weight: 600; font-variant-numeric: tabular-nums; text-decoration: none; color: var(--accent-color); background: rgba(var(--accent-color-rgb, 99, 102, 241), .1); }
    .vagas-chip:hover { background: rgba(var(--accent-color-rgb, 99, 102, 241), .18); }
    .vagas-more { font-size: .8125rem; color: var(--muted-color); align-self: center; }
    @media (max-width: 575px) { .vagas-day { flex-direction: column; gap: .4rem; } .vagas-label { flex-basis: auto; } }
</style>
@endonce

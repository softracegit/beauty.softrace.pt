{{-- Conteúdo do offcanvas dos números clicáveis (DashboardController::detalheMarcacoes).
     Linhas genéricas (DashboardDrilldownService::row): date/time/weekday?, name + client_id, lines, pill?, amount?. --}}
@php
    $shown = $rows->count();
@endphp
<div class="dd-summary" data-dd-title="{{ $title }}">
    <div class="dd-count"><strong>{{ number_format($total, 0, ',', ' ') }}</strong> {{ $unit }}</div>
    <div class="dd-period">{{ $kind === 'missing' ? 'Todas as fichas' : $periodLabel }}</div>
</div>

@if ($total === 0)
    <div class="dd-empty">
        <i class="ph-duotone ph-tray"></i>
        <span>{{ $kind === 'missing' ? 'Todas as fichas têm este dado.' : 'Sem '.$unit.' neste período.' }}</span>
    </div>
@else
    <ul class="dd-list">
        @foreach ($rows as $r)
            <li class="dd-row">
                @if ($r['date'] !== null)
                    <div class="dd-when">
                        <span class="dd-day">{{ $r['weekday'] }} {{ $r['date'] }}</span>
                        <span class="dd-time">{{ $r['time'] }}</span>
                    </div>
                @endif
                <div class="dd-main">
                    <div class="dd-name-row">
                    @if ($r['client_id'] && $canOpenClient)
                        <a href="{{ route('clientes.show', $r['client_id']) }}" class="dd-name">{{ $r['name'] ?? '—' }}</a>
                    @elseif (($r['agenda_url'] ?? null) && ($canOpenAgenda ?? false))
                        {{-- Sem acesso à ficha (posto bloqueado): o nome abre a marcação na agenda --}}
                        <a href="{{ $r['agenda_url'] }}" class="dd-name">{{ $r['name'] ?? 'Sem cliente' }}</a>
                    @else
                        <span class="dd-name">{{ $r['name'] ?? 'Sem cliente' }}</span>
                    @endif
                    {{-- Só nas marcações de hoje (DashboardDrilldownService::marcarHoje): só o ícone, o texto fica no title --}}
                    @if (($r['primeira'] ?? false) || ($r['aniversario_label'] ?? null))
                        <span class="dd-flags">
                            @if ($r['primeira'] ?? false)
                                <span class="dd-flag dd-flag--first" title="1.ª visita" aria-label="1.ª visita"><i class="ph ph-calendar-star"></i></span>
                            @endif
                            @if ($r['aniversario_label'] ?? null)
                                <span class="dd-flag dd-flag--bday" title="{{ $r['aniversario_label'] }}" aria-label="{{ $r['aniversario_label'] }}"><i class="ph ph-cake"></i></span>
                            @endif
                        </span>
                    @endif
                    </div>
                    @foreach ($r['lines'] as $line)
                        @if ($line !== null && $line !== '')
                            <div class="dd-meta">{{ $line }}</div>
                        @endif
                    @endforeach
                </div>
                <div class="dd-side">
                    @if ($r['amount'] !== null)
                        <span class="dd-amount">{{ $r['amount'] }}</span>
                    @elseif ($r['pill'])
                        <span class="dd-status dd-status--{{ $r['pill']['tone'] }}">{{ $r['pill']['label'] }}</span>
                    @endif
                    @if (($r['agenda_url'] ?? null) && ($canOpenAgenda ?? false))
                        <a href="{{ $r['agenda_url'] }}" class="dd-agenda" title="Abrir na agenda" aria-label="Abrir na agenda"><i class="ph ph-calendar-blank"></i></a>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
@endif

@if ($total > 0 && ($reportUrl || $exportUrl || $truncated))
    <div class="dd-footer">
        @if ($truncated)
            <div class="dd-note">A mostrar {{ $shown }} de {{ number_format($total, 0, ',', ' ') }}.{{ $reportUrl ? '' : ($exportUrl ? ' A lista completa está na exportação.' : ' A lista completa está na agenda.') }}</div>
        @endif
        <div class="dd-actions">
            @if ($reportUrl)
                <a href="{{ $reportUrl }}" class="btn btn-sm {{ $truncated ? 'btn-primary' : 'btn-outline-secondary' }}">
                    <i class="ph ph-table"></i> {{ $truncated ? 'Ver tudo no relatório' : 'Abrir no relatório' }}
                </a>
            @endif
            @if ($exportUrl)
                <a href="{{ $exportUrl }}" class="btn btn-sm {{ ! $reportUrl && $truncated ? 'btn-primary' : 'btn-outline-secondary' }}">
                    <i class="ph ph-download-simple"></i> Exportar CSV
                </a>
            @endif
        </div>
    </div>
@endif

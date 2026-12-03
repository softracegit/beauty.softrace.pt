{{-- Offcanvas "Clientes a recuperar" (DashboardController::clientesRecuperar). --}}
@php
    $titles = ['em_risco' => 'Clientes em risco', 'sem_proxima' => 'Sem próxima marcação'];
    $rules = [
        'em_risco' => 'Passaram 1,5× o seu intervalo habitual sem nada marcado (mín. 3 visitas, até 12 meses).',
        'sem_proxima' => 'Vieram nos últimos 60 dias e não têm nada marcado.',
    ];
    $baseUrl = fn (array $extra = []) => route('dashboard.clientes.recuperar', array_merge(['lista' => $lista], $extra));
@endphp
<div class="dd-summary" data-dd-title="{{ $titles[$lista] }}">
    <div class="dd-count"><strong>{{ number_format($total, 0, ',', ' ') }}</strong> clientes</div>
    <div class="dd-period">Hoje</div>
</div>
<div class="rt-rule">{{ $rules[$lista] }}</div>

@if ($total === 0)
    <div class="dd-empty">
        <i class="ph-duotone ph-confetti"></i>
        <span>Ninguém nesta lista{{ $contactados > 0 && ! $withContacted ? ' por contactar' : '' }}.</span>
    </div>
@else
    @include('dashboard.partials.retencao-rows', ['rows' => $rows, 'lista' => $lista])
@endif

@if ($total > $rows->count() || $contactados > 0 || ($total > 0 && ($canExport ?? false)))
<div class="dd-footer">
    @if ($total > $rows->count())
        <div class="dd-note">A mostrar {{ $rows->count() }} de {{ number_format($total, 0, ',', ' ') }}. A lista completa está na exportação.</div>
    @endif
    @if ($contactados > 0)
        <div class="dd-note">
            @if ($withContacted)
                Inclui {{ $contactados }} já contactados nos últimos {{ \App\Services\Dashboard\ClientesRetencaoService::CONTACT_SNOOZE_DAYS }} dias.
                <button type="button" class="dd-sublink" data-dd-url="{{ $baseUrl() }}" data-dd-title="{{ $titles[$lista] }}">Esconder</button>
            @else
                {{ $contactados }} já contactados nos últimos {{ \App\Services\Dashboard\ClientesRetencaoService::CONTACT_SNOOZE_DAYS }} dias não aparecem.
                <button type="button" class="dd-sublink" data-dd-url="{{ $baseUrl(['contactados' => 1]) }}" data-dd-title="{{ $titles[$lista] }}">Mostrar</button>
            @endif
        </div>
    @endif
    @if ($total > 0 && ($canExport ?? false))
        <div class="dd-actions">
            <a href="{{ $baseUrl(array_filter(['contactados' => $withContacted ? 1 : null, 'formato' => 'csv'])) }}" class="btn btn-sm btn-outline-secondary">
                <i class="ph ph-download-simple"></i> Exportar CSV
            </a>
        </div>
    @endif
</div>
@endif

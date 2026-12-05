{{--
    Cabeçalho dos dashboards por período: título + filtro de loja, e a barra de período
    (atalhos + intervalo de datas + Filtrar). Parâmetros: title, action, formId, period, groupingRequested
    e, opcionais, extraHidden (campos escondidos a manter, ex.: ['glue_period' => 'semana'])
    e action_button (['url' => ..., 'label' => ..., 'icon' => 'ph-plus'], botão ao lado do filtro de loja).
    Com clientTabs = true (Resumo) os atalhos são tabs que trocam no browser (data-dm-tab) e só o
    intervalo personalizado é submetido; "tabs" permite outra lista de atalhos (ex.: com Ontem).
--}}
@php $periodKey = $period['key']; @endphp
<div class="dash-welcome mb-3">
    <div class="d-flex align-items-center justify-content-between gap-3 w-100 flex-wrap">
        <div class="dash-welcome-content">
            <h2 class="dash-welcome-title mb-0">{{ $title }}</h2>
        </div>
        <div class="dash-welcome-actions flex-shrink-0 d-flex align-items-center gap-2">
            @include('partials.store-context-filter', [
                'selected' => $dashStoreSelected ?? \App\Support\StoreContextPreference::SCOPE_ALL,
                'allowAll' => true,
                'allLabel' => 'Todas as lojas',
                'formId' => $formId,
                'inputId' => $formId.'-store',
            ])
            @if (! empty($action_button))
                <a href="{{ $action_button['url'] }}" class="btn btn-primary btn-sm dash-welcome-filter-btn text-nowrap">
                    <i class="ph {{ $action_button['icon'] ?? 'ph-arrow-right' }}"></i><span class="dash-welcome-filter-btn-label">{{ $action_button['label'] }}</span>
                </a>
            @endif
        </div>
    </div>
</div>

{{-- Barra de período: atalhos + intervalo de datas, numa só linha --}}
<form method="GET" action="{{ $action }}" class="dm-filterbar mb-4" id="{{ $formId }}">
    {{-- O botão clicado vem depois no formulário e substitui este valor --}}
    <input type="hidden" name="periodo" value="{{ $periodKey }}">
    @if ($groupingRequested !== 'auto')
        <input type="hidden" name="agrupar" value="{{ $groupingRequested }}">
    @endif
    @foreach (($extraHidden ?? []) as $hiddenName => $hiddenValue)
        @if ($hiddenValue !== null && $hiddenValue !== '')
            <input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">
        @endif
    @endforeach
    <div class="dm-periods" role="group" aria-label="Período">
        @foreach (($tabs ?? ['hoje' => 'Hoje', 'amanha' => 'Amanhã', 'semana' => 'Semana', 'mes' => 'Mês', 'ano' => 'Ano']) as $key => $label)
            @if (! empty($clientTabs))
                <button type="button" data-dm-tab="{{ $key }}" aria-pressed="{{ $periodKey === $key ? 'true' : 'false' }}" class="{{ $periodKey === $key ? 'active' : '' }}">{{ $label }}</button>
            @else
                <button type="submit" name="periodo" value="{{ $key }}" class="{{ $periodKey === $key ? 'active' : '' }}">{{ $label }}</button>
            @endif
        @endforeach
    </div>
    <div class="dm-range {{ $periodKey === 'intervalo' ? 'is-active' : '' }}">
        <label for="{{ $formId }}-desde" class="text-muted small mb-0">De</label>
        <input type="text" id="{{ $formId }}-desde" name="desde" class="form-control form-control-sm" value="{{ $period['start']->format('Y-m-d') }}" data-crm-datepicker autocomplete="off">
        <label for="{{ $formId }}-ate" class="text-muted small mb-0">até</label>
        <input type="text" id="{{ $formId }}-ate" name="ate" class="form-control form-control-sm" value="{{ $period['end']->format('Y-m-d') }}" data-crm-datepicker autocomplete="off">
    </div>
    <button type="submit" name="periodo" value="intervalo" class="btn btn-primary btn-sm dm-filter-btn text-nowrap">
        <i class="ph ph-funnel"></i> Filtrar
    </button>
</form>


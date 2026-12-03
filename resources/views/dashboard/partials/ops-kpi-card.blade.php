@php
    $href = $href ?? null;
    $iconClass = $iconClass ?? 'primary';
    $icon = $icon ?? 'ph-duotone ph-calendar-dot';
    $value = $value ?? 0;
    $label = $label ?? '';
    $ariaLabel = $ariaLabel ?? $label;
    // Número clicável: ['metrica' => …, 'desde' => Y-m-d, 'ate' => Y-m-d] abre o offcanvas (drilldown-offcanvas).
    $drill = $drill ?? null;
    $drillAttrs = $drill
        ? 'data-dd-metrica="'.e($drill['metrica']).'" data-dd-desde="'.e($drill['desde']).'" data-dd-ate="'.e($drill['ate']).'" data-dd-title="'.e($drill['title'] ?? $label).'"'
        : '';
@endphp
@if($href)
    <a href="{{ $href }}" class="dash-kpi dash-kpi--link" aria-label="{{ $ariaLabel }}" {!! $drillAttrs !!}>
        <div class="dash-kpi-icon {{ $iconClass }}">
            <i class="{{ $icon }}"></i>
        </div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{!! $valueHtml ?? e($value) !!}</div>
            <div class="dash-kpi-label">{{ $label }}</div>
        </div>
    </a>
@else
    <div class="dash-kpi" @if($drill) role="button" tabindex="0" aria-label="{{ $ariaLabel }}" {!! $drillAttrs !!} @endif>
        <div class="dash-kpi-icon {{ $iconClass }}">
            <i class="{{ $icon }}"></i>
        </div>
        <div class="dash-kpi-body">
            <div class="dash-kpi-value">{!! $valueHtml ?? e($value) !!}</div>
            <div class="dash-kpi-label">{{ $label }}</div>
        </div>
    </div>
@endif

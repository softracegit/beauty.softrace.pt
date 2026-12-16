@extends('partials.layouts.main')
@section('title', 'Serviços — Técnicos | Beauty CRM')

@section('css')
<style>
.service-tech-checkbox {
    width: 1.75rem !important;
    height: 1.75rem !important;
    border-color: #ccc !important;
    border-width: 2px !important;
}
.service-tech-checkbox:checked {
    background-color: var(--accent-color) !important;
    border-color: var(--accent-color) !important;
}
.service-tech-service-col {
    width: 320px;
    min-width: 320px;
}
.users-table tbody tr.table-light th {
    padding: var(--spacing-md) var(--spacing-lg);
    border-bottom: 1px solid var(--border-color-light);
    vertical-align: middle;
    background-color: #f3f4f6;
}
.service-tech-category-row th {
    background-color: #f3f4f6 !important;
}
.service-tech-select-all-wrap {
    margin-top: 0.5rem;
    display: flex;
    justify-content: center;
}
.service-tech-select-all-wrap .form-check-input {
    width: 1.75rem !important;
    height: 1.75rem !important;
    margin: 0;
    border-color: #ccc !important;
    border-width: 2px !important;
    cursor: pointer;
}
.service-tech-select-all-wrap .form-check-input:checked {
    background-color: var(--accent-color) !important;
    border-color: var(--accent-color) !important;
}
.service-tech-checkbox:indeterminate {
    background-color: var(--accent-color) !important;
    border-color: var(--accent-color) !important;
}
.service-tech-toggle {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    width: 100%;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    text-align: left;
}
.service-tech-toggle .ph {
    transition: transform 0.15s ease;
}
.service-tech-toggle[aria-expanded="true"] .ph {
    transform: rotate(90deg);
}
.service-tech-option-row[hidden] {
    display: none !important;
}
.service-tech-option-name {
    padding-left: 1.5rem;
}
.service-tech-count {
    display: block;
    min-height: 1.1rem;
    margin-top: 0.125rem;
    font-size: 0.75rem;
    line-height: 1.1rem;
}
</style>
@endsection

@section('content')

<div class="card">
    <div class="users-toolbar">
        <div class="users-toolbar-left d-flex align-items-center gap-2 flex-wrap min-w-0">
            @include('partials.store-context-filter', [
                'selected' => $matrixStoreId ?? current_store_id(),
                'allowAll' => false,
                'inputId' => 'services_tecnicos_store_filter',
            ])
            @php
                $showMatrixStoreLabel = ! (($canChooseStoreContext ?? false) && ($selectableStores ?? collect())->count() > 1);
            @endphp
            @if ($showMatrixStoreLabel && ! empty($matrixStore?->name))
                <span class="text-muted small text-nowrap">Loja: <strong class="text-body">{{ $matrixStore->name }}</strong></span>
            @endif
        </div>
    </div>
    <div class="users-table-wrap">
        @if($agents->isEmpty())
            <div class="p-4 text-center text-muted">
                <p class="mb-2">Não há técnicos ou prestadores de serviços nesta loja.</p>
                <p class="small mb-0">Adicione membros com o perfil adequado em <a href="{{ route('equipa.index') }}">Equipa</a>.</p>
            </div>
        @elseif($categories->isEmpty() || $categories->sum(fn ($c) => $c->services->count()) === 0)
            <div class="p-4 text-center text-muted">
                <p class="mb-0">Ainda não existem serviços nesta loja. Crie categorias e serviços em <a href="{{ route('services.index') }}">Serviços</a>.</p>
            </div>
        @else
            <form id="services-matrix-form" action="{{ route('services.tecnicos.sync') }}" method="post">
                @csrf
                <input type="hidden" name="{{ \App\Support\StoreContextPreference::QUERY_STORE }}" value="{{ $matrixStoreId }}">
                {{-- Tudo num só campo (preenchido no submit): as caixas não têm name por causa do max_input_vars --}}
                <input type="hidden" name="matrix" value="">
                <table class="users-table">
                    <tbody>
                        @foreach($categories as $category)
                            @if($category->services->isEmpty())
                                @continue
                            @endif
                            <tr class="table-light service-tech-category-row" data-category-id="{{ $category->id }}">
                                <th scope="col" class="service-tech-service-col">
                                    <span class="contacts-group-dot d-inline-block rounded-circle align-middle me-2" style="width:8px;height:8px;background:{{ $category->color ?? 'var(--bs-secondary)' }};"></span>
                                    <span>{{ $category->name }} ({{ $category->services->count() }})</span>
                                </th>
                                @foreach($agents as $agent)
                                    @php
                                        $nameParts = preg_split('/\s+/u', trim((string) $agent->name));
                                        $nameParts = array_values(array_filter($nameParts, fn ($part) => $part !== ''));
                                        if (count($nameParts) >= 2) {
                                            $firstInitial = mb_substr($nameParts[0], 0, 1, 'UTF-8');
                                            $lastInitial = mb_substr($nameParts[count($nameParts) - 1], 0, 1, 'UTF-8');
                                            $avatarInitial = mb_strtoupper($firstInitial . $lastInitial, 'UTF-8');
                                        } elseif (count($nameParts) === 1) {
                                            $avatarInitial = mb_strtoupper(mb_substr($nameParts[0], 0, 1, 'UTF-8'), 'UTF-8');
                                        } else {
                                            $avatarInitial = '—';
                                        }
                                        $avatarSrc = $agent->avatar ? asset('storage/' . $agent->avatar) : null;
                                    @endphp
                                    <th scope="col" class="text-center" title="{{ $agent->name }}">
                                        <span class="d-inline-flex align-items-center gap-2">
                                            @if($avatarSrc)
                                                <img src="{{ $avatarSrc }}" alt="{{ $agent->name }}" class="rounded-circle" style="width:24px;height:24px;object-fit:cover;">
                                            @else
                                                <span class="users-cell-avatar-initial" style="width:24px;height:24px;font-size:0.625rem;">{{ $avatarInitial }}</span>
                                            @endif
                                            <span>{{ $agent->name }}</span>
                                        </span>
                                        <div class="service-tech-select-all-wrap">
                                            <input
                                                type="checkbox"
                                                class="form-check-input service-tech-category-select-all"
                                                data-category-id="{{ $category->id }}"
                                                data-agent-id="{{ $agent->id }}"
                                                aria-label="Seleccionar todos os serviços de {{ $category->name }} para {{ $agent->name }}"
                                            >
                                        </div>
                                    </th>
                                @endforeach
                            </tr>
                            @foreach($category->services as $service)
                                @php
                                    $assignedIds = $service->agents->pluck('id')->all();
                                    $serviceOptions = $service->options;
                                    $hasOptions = $serviceOptions->isNotEmpty();
                                    $baseOptionIds = $hasOptions ? \App\Support\AgentServiceOptions::baseOptions($serviceOptions)->pluck('id')->all() : [];
                                @endphp
                                <tr>
                                    <td class="service-tech-service-col">
                                        @if($hasOptions)
                                            <button type="button" class="service-tech-toggle" data-service-id="{{ $service->id }}" aria-expanded="false">
                                                <i class="ph ph-caret-right" aria-hidden="true"></i>
                                                <span>
                                                    <span class="d-block fw-semibold">{{ $service->name }}</span>
                                                    <span class="text-muted small">{{ $serviceOptions->count() }} {{ $serviceOptions->count() === 1 ? 'variante' : 'variantes' }}</span>
                                                </span>
                                            </button>
                                        @else
                                            <span class="d-block fw-semibold">{{ $service->name }}</span>
                                        @endif
                                    </td>
                                    @foreach($agents as $agent)
                                        <td class="text-center">
                                            <div class="form-check d-flex justify-content-center mb-0">
                                                <input
                                                    class="form-check-input service-tech-checkbox"
                                                    type="checkbox"
                                                    id="m{{ $service->id }}a{{ $agent->id }}"
                                                    data-category-id="{{ $category->id }}"
                                                    data-service-id="{{ $service->id }}"
                                                    data-agent-id="{{ $agent->id }}"
                                                    @checked(in_array($agent->id, $assignedIds, true))
                                                    aria-label="{{ $service->name }} — {{ $agent->name }}"
                                                >
                                            </div>
                                            @if($hasOptions)
                                                <span class="service-tech-count text-muted" data-service-id="{{ $service->id }}" data-agent-id="{{ $agent->id }}"></span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                                @foreach($serviceOptions as $option)
                                    <tr class="service-tech-option-row" data-service-id="{{ $service->id }}" hidden>
                                        <td class="service-tech-service-col">
                                            <span class="d-block service-tech-option-name">
                                                {{ $option->name }}
                                                @if($option->isAddon())
                                                    <span class="text-muted small">(adicional)</span>
                                                @endif
                                            </span>
                                        </td>
                                        @foreach($agents as $agent)
                                            <td class="text-center">
                                                <div class="form-check d-flex justify-content-center mb-0">
                                                    <input
                                                        class="form-check-input service-tech-checkbox service-tech-option-checkbox"
                                                        type="checkbox"
                                                        id="o{{ $option->id }}a{{ $agent->id }}"
                                                        data-option-id="{{ $option->id }}"
                                                        data-option-service-id="{{ $service->id }}"
                                                        data-option-agent-id="{{ $agent->id }}"
                                                        @if(in_array($option->id, $baseOptionIds, true)) data-base="1" @endif
                                                        @checked(in_array($agent->id, $assignedIds, true) && ! in_array((int) $option->id, $excludedOptionsByAgent[(int) $agent->id] ?? [], true))
                                                        aria-label="{{ $option->name }} em {{ $service->name }} — {{ $agent->name }}"
                                                    >
                                                </div>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
                <div class="users-pagination">
                    <button type="submit" class="btn btn-primary">
                        <i class="ph ph-floppy-disk me-1"></i> Guardar alterações
                    </button>
                </div>
            </form>
        @endif
    </div>
</div>

@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function() {
    var form = document.getElementById('services-matrix-form');
    if (!form) {
        return;
    }

    // Chaves "categoria:técnico" e "serviço:técnico" → caixas (evita procurar no DOM a cada clique)
    var serviceBoxesByCategory = {};
    var categoryBoxes = {};
    var serviceBoxes = {};
    var optionBoxes = {};
    var countLabels = {};

    function keyOf(id, agentId) {
        return id + ':' + agentId;
    }

    function pushTo(map, key, value) {
        (map[key] = map[key] || []).push(value);
    }

    form.querySelectorAll('.service-tech-checkbox[data-service-id]').forEach(function(cb) {
        pushTo(serviceBoxesByCategory, keyOf(cb.dataset.categoryId, cb.dataset.agentId), cb);
        serviceBoxes[keyOf(cb.dataset.serviceId, cb.dataset.agentId)] = cb;
    });
    form.querySelectorAll('.service-tech-option-checkbox').forEach(function(cb) {
        pushTo(optionBoxes, keyOf(cb.dataset.optionServiceId, cb.dataset.optionAgentId), cb);
    });
    form.querySelectorAll('.service-tech-category-select-all').forEach(function(cb) {
        categoryBoxes[keyOf(cb.dataset.categoryId, cb.dataset.agentId)] = cb;
    });
    form.querySelectorAll('.service-tech-count').forEach(function(el) {
        countLabels[keyOf(el.dataset.serviceId, el.dataset.agentId)] = el;
    });

    /** O serviço reflete as variantes: todas = marcado, algumas = a meio, nenhuma variante base = desmarcado. */
    function updateServiceFromOptions(serviceBox) {
        var key = keyOf(serviceBox.dataset.serviceId, serviceBox.dataset.agentId);
        var boxes = optionBoxes[key];
        if (!boxes) {
            return;
        }
        var hasBase = boxes.some(function(cb) { return cb.dataset.base === '1' && cb.checked; });
        boxes.forEach(function(cb) {
            if (cb.dataset.base === '1') {
                return;
            }
            // Um adicional só existe com uma variante base
            if (!hasBase) {
                cb.checked = false;
            }
            cb.disabled = !hasBase;
            cb.title = hasBase ? '' : 'Marca primeiro uma variante que não seja adicional';
        });
        var checkedCount = boxes.filter(function(cb) { return cb.checked; }).length;
        serviceBox.checked = checkedCount === boxes.length;
        serviceBox.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
        if (countLabels[key]) {
            countLabels[key].textContent = serviceBox.indeterminate ? checkedCount + ' de ' + boxes.length : '';
        }
    }

    function setService(serviceBox, checked) {
        serviceBox.checked = checked;
        serviceBox.indeterminate = false;
        (optionBoxes[keyOf(serviceBox.dataset.serviceId, serviceBox.dataset.agentId)] || []).forEach(function(cb) {
            cb.checked = checked;
        });
        updateServiceFromOptions(serviceBox);
    }

    function updateCategorySelectAll(categoryId, agentId) {
        var key = keyOf(categoryId, agentId);
        var boxes = serviceBoxesByCategory[key] || [];
        var selectAll = categoryBoxes[key];
        if (!selectAll || boxes.length === 0) {
            return;
        }
        var allChecked = boxes.every(function(cb) { return cb.checked; });
        selectAll.checked = allChecked;
        selectAll.indeterminate = !allChecked && boxes.some(function(cb) { return cb.checked || cb.indeterminate; });
    }

    Object.keys(serviceBoxes).forEach(function(key) {
        var serviceBox = serviceBoxes[key];
        updateServiceFromOptions(serviceBox);
        serviceBox.addEventListener('change', function() {
            setService(serviceBox, serviceBox.checked);
            updateCategorySelectAll(serviceBox.dataset.categoryId, serviceBox.dataset.agentId);
        });
        (optionBoxes[key] || []).forEach(function(cb) {
            cb.addEventListener('change', function() {
                updateServiceFromOptions(serviceBox);
                updateCategorySelectAll(serviceBox.dataset.categoryId, serviceBox.dataset.agentId);
            });
        });
    });

    Object.keys(categoryBoxes).forEach(function(key) {
        var selectAll = categoryBoxes[key];
        updateCategorySelectAll(selectAll.dataset.categoryId, selectAll.dataset.agentId);
        selectAll.addEventListener('change', function() {
            var checked = selectAll.checked;
            (serviceBoxesByCategory[key] || []).forEach(function(cb) {
                setService(cb, checked);
            });
            updateCategorySelectAll(selectAll.dataset.categoryId, selectAll.dataset.agentId);
        });
    });

    form.querySelectorAll('.service-tech-toggle').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var open = btn.getAttribute('aria-expanded') !== 'true';
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            form.querySelectorAll('.service-tech-option-row[data-service-id="' + btn.dataset.serviceId + '"]').forEach(function(row) {
                row.hidden = !open;
            });
        });
    });

    form.addEventListener('submit', function() {
        var matrix = { services: {}, options: {} };
        Object.keys(serviceBoxes).forEach(function(key) {
            var serviceBox = serviceBoxes[key];
            var serviceId = serviceBox.dataset.serviceId;
            var agentId = Number(serviceBox.dataset.agentId);
            matrix.services[serviceId] = matrix.services[serviceId] || [];
            if (serviceBox.checked || serviceBox.indeterminate) {
                matrix.services[serviceId].push(agentId);
            }
            (optionBoxes[key] || []).forEach(function(cb) {
                var optionId = cb.dataset.optionId;
                matrix.options[optionId] = matrix.options[optionId] || [];
                if (cb.checked) {
                    matrix.options[optionId].push(agentId);
                }
            });
        });
        form.elements.matrix.value = JSON.stringify(matrix);
    });
});
</script>
@if (session('success'))
<script>
document.addEventListener('DOMContentLoaded', function() {
    if (typeof window.showToast === 'function') {
        window.showToast(@json(session('success')), 'success');
    }
});
</script>
@endif
@endsection


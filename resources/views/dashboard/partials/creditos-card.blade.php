{{-- Créditos dos clientes (situação de hoje; não depende do período nem da loja) --}}
@php
    // Vars: $creditos (ClientesCreditosService::build), $canRefundCredits (só admin), $refundMethods.
    $cr = $creditos;
    $crEur = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €';
    $crDash = fn (int $cents) => $cents > 0 ? number_format($cents / 100, 2, ',', ' ').' €' : '—';
    $crTabs = [
        'com' => ['label' => 'Com créditos', 'count' => $cr['com']->count(), 'empty' => 'Nenhuma cliente tem créditos neste momento.'],
        'tiveram' => ['label' => 'Já tiveram', 'count' => $cr['tiveram_total'], 'empty' => 'Ainda nenhuma cliente gastou, perdeu ou recebeu de volta os créditos.'],
    ];
    $crActive = $cr['com']->isNotEmpty() || $cr['tiveram_total'] === 0 ? 'com' : 'tiveram';
    $crQuery = request()->only(['periodo', 'desde', 'ate', 'agrupar']);
@endphp
<div class="card mb-4" id="creditos">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 class="card-title mb-0">Créditos dos clientes</h5>
            <div class="small text-muted">
                Situação de hoje · não depende do período
                @if ($cr['totais']['clientes_com'] > 0)
                    · <span class="fw-semibold text-body">{{ $crEur($cr['totais']['saldo_cents']) }}</span> em créditos por usar
                @endif
            </div>
        </div>
        <div class="rt-tabs" role="tablist">
            @foreach ($crTabs as $key => $tab)
                <button type="button" role="tab" class="{{ $key === $crActive ? 'active' : '' }}" data-cr-tab="{{ $key }}" aria-selected="{{ $key === $crActive ? 'true' : 'false' }}">
                    {{ $tab['label'] }}<span class="rt-count">· {{ $tab['count'] }}</span>
                </button>
            @endforeach
        </div>
    </div>
    <div class="card-body pt-2">
        @if ($errors->has('creditos'))
            <div class="alert alert-danger py-2 small mb-2" role="alert">{{ $errors->first('creditos') }}</div>
        @endif
        @foreach ($crTabs as $key => $tab)
            <div data-cr-pane="{{ $key }}" @if ($key !== $crActive) hidden @endif>
                @if ($cr[$key]->isEmpty())
                    <div class="dm-empty">{{ $tab['empty'] }}</div>
                @else
                    <div class="table-responsive cr-table-wrap">
                        <table class="table dash-table dm-table mb-0">
                            <thead>
                                <tr>
                                    <th>Cliente</th>
                                    @if ($key === 'com')<th class="text-end">Saldo</th>@endif
                                    <th class="text-end">Recebido</th>
                                    <th class="text-end">Usado</th>
                                    <th class="text-end">Expirado</th>
                                    <th class="text-end">Reembolsado</th>
                                    <th class="text-end">Último movimento</th>
                                    @if ($key === 'com' && $canRefundCredits)<th class="text-end"><span class="visually-hidden">Ações</span></th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($cr[$key] as $row)
                                    <tr>
                                        <td><a href="{{ route('clientes.show', $row->client) }}" class="fw-medium">{{ $row->client->name }}</a></td>
                                        @if ($key === 'com')
                                            <td class="text-end text-nowrap">
                                                <span class="fw-semibold">{{ $crEur($row->saldo_cents) }}</span>
                                                @if ($row->proxima_expiracao)
                                                    <div class="small text-muted">expira {{ $row->proxima_expiracao->format('d/m/Y') }}</div>
                                                @endif
                                            </td>
                                        @endif
                                        <td class="text-end text-nowrap">{{ $crDash($row->recebido_cents) }}</td>
                                        <td class="text-end text-nowrap">{{ $crDash($row->usado_cents) }}</td>
                                        <td class="text-end text-nowrap">{{ $crDash($row->expirado_cents) }}</td>
                                        <td class="text-end text-nowrap">{{ $crDash($row->reembolsado_cents) }}</td>
                                        <td class="text-end text-nowrap">{{ $row->ultimo_movimento?->format('d/m/Y') ?? '—' }}</td>
                                        @if ($key === 'com' && $canRefundCredits)
                                            <td class="text-end">
                                                <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap"
                                                    data-cr-refund
                                                    data-action="{{ route('dashboard.clientes.creditos.reembolso', array_merge(['client' => $row->client], $crQuery)) }}"
                                                    data-name="{{ $row->client->name }}"
                                                    data-balance="{{ number_format($row->saldo_cents / 100, 2, '.', '') }}"
                                                    data-balance-label="{{ $crEur($row->saldo_cents) }}">
                                                    Reembolsar
                                                </button>
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($key === 'tiveram' && $cr['tiveram_total'] > $cr['tiveram']->count())
                        <div class="small text-muted mt-2">A mostrar as {{ $cr['tiveram']->count() }} mais recentes de {{ $cr['tiveram_total'] }}.</div>
                    @endif
                @endif
            </div>
        @endforeach
    </div>
</div>

@if ($canRefundCredits)
    <div class="modal fade" id="crRefundModal" tabindex="-1" aria-labelledby="crRefundModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="#" class="modal-content" id="crRefundForm">
                @csrf
                <input type="hidden" name="token" value="">
                <div class="modal-header">
                    <h5 class="modal-title" id="crRefundModalTitle">Reembolsar créditos</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">
                        <span class="fw-semibold" data-cr-name></span> tem <span class="fw-semibold" data-cr-balance></span> em créditos.
                        O valor reembolsado sai dos créditos da cliente.
                    </p>
                    <div class="mb-3">
                        <label class="form-label" for="crRefundAmount">Valor reembolsado (€)</label>
                        <input type="number" class="form-control" id="crRefundAmount" name="amount" step="0.01" min="0.01" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="crRefundMethod">Como foi devolvido</label>
                        <select class="form-select" id="crRefundMethod" name="method" required>
                            @foreach ($refundMethods as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-1">
                        <label class="form-label" for="crRefundNote">Nota interna <span class="text-muted">(opcional)</span></label>
                        <textarea class="form-control" id="crRefundNote" name="note" rows="2" maxlength="500"></textarea>
                    </div>
                    <div class="small text-muted">Regista só o reembolso nos créditos: o dinheiro é devolvido pela loja (não passa pelo Stripe).</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-danger">Reembolsar e tirar créditos</button>
                </div>
            </form>
        </div>
    </div>
@endif

<style>
    .cr-table-wrap { max-height: 460px; overflow-y: auto; }
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var card = document.getElementById('creditos');
    if (!card) return;
    card.querySelectorAll('[data-cr-tab]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-cr-tab');
            card.querySelectorAll('[data-cr-tab]').forEach(function (b) {
                var on = b === btn;
                b.classList.toggle('active', on);
                b.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            card.querySelectorAll('[data-cr-pane]').forEach(function (p) {
                p.hidden = p.getAttribute('data-cr-pane') !== key;
            });
        });
    });

    var modalEl = document.getElementById('crRefundModal');
    var form = document.getElementById('crRefundForm');
    if (!modalEl || !form || !window.bootstrap) return;
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    var newToken = function () {
        return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2);
    };
    card.querySelectorAll('[data-cr-refund]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            form.action = btn.getAttribute('data-action');
            form.querySelector('[name="token"]').value = newToken();
            var amount = form.querySelector('[name="amount"]');
            amount.max = btn.getAttribute('data-balance');
            amount.value = btn.getAttribute('data-balance');
            form.querySelector('[name="note"]').value = '';
            modalEl.querySelector('[data-cr-name]').textContent = btn.getAttribute('data-name');
            modalEl.querySelector('[data-cr-balance]').textContent = btn.getAttribute('data-balance-label');
            modal.show();
        });
    });
    form.addEventListener('submit', function () {
        var submit = form.querySelector('[type="submit"]');
        if (submit) submit.disabled = true;
    });
});
</script>

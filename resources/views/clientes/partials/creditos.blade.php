{{-- Ficha da cliente: créditos (saldo, totais, último movimento, movimentos com a marcação de origem e reembolso).
     Vars: $cr (ClientesCreditosService::forClient), $cliente, $canRefundCredits (só admin), $refundMethods. --}}
@php
    $eur = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €';
    $signed = fn (int $cents) => ($cents > 0 ? '+' : ($cents < 0 ? '−' : '')).number_format(abs($cents) / 100, 2, ',', ' ').' €';
    $tz = $cliente->store_id ? (int) $cliente->store_id : null;
    $dia = fn ($d) => $d ? \App\Support\DateTimeDisplay::formatInstant($d, $tz, 'd/m/Y') : '—';
    $diaHora = fn ($d) => $d ? \App\Support\DateTimeDisplay::formatInstant($d, $tz, 'd/m/Y H:i') : '—';
    $temHistorico = $cr['movimentos']->isNotEmpty();
    $u = $cr['ultimo'];
@endphp
<div class="card mb-3 client-credits" id="ficha-creditos">
    <div class="card-header">
        <h5 class="card-title mb-0">Créditos</h5>
    </div>
    <div class="card-body">
        @error('creditos')
            <div class="alert alert-danger py-2 small mb-3">{{ $message }}</div>
        @enderror
        @if (! $temHistorico)
            <div class="text-muted small">Sem créditos. A cliente recebe créditos, por exemplo, quando cancela dentro do prazo uma marcação com pré-pagamento.</div>
        @else
            <div class="d-flex align-items-baseline justify-content-between gap-2 mb-2">
                <div>
                    <div class="client-credits__balance {{ $cr['saldo_cents'] > 0 ? 'text-success' : 'text-muted' }}">{{ $eur($cr['saldo_cents']) }}</div>
                    <small class="text-muted">
                        Saldo atual
                        @if ($cr['saldo_cents'] > 0 && $cr['proxima_expiracao'])
                            · expira {{ $dia($cr['proxima_expiracao']) }}
                        @endif
                    </small>
                </div>
                @if ($canRefundCredits && $cr['saldo_cents'] > 0)
                    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#fichaCrRefundModal">Reembolsar</button>
                @endif
            </div>

            <div class="client-credits__stats">
                <div><span>Recebido</span><strong>{{ $eur($cr['recebido_cents']) }}</strong></div>
                <div><span>Usado</span><strong>{{ $eur($cr['usado_cents']) }}</strong></div>
                <div><span>Reembolsado</span><strong>{{ $eur($cr['reembolsado_cents']) }}</strong></div>
                @if ($cr['expirado_cents'] > 0)
                    <div><span>Expirou</span><strong>{{ $eur($cr['expirado_cents']) }}</strong></div>
                @endif
            </div>

            @if ($u)
                <div class="client-credits__last">
                    <span class="text-muted">Último movimento</span>
                    <div class="d-flex justify-content-between gap-2">
                        <span class="text-truncate">{{ $dia($u->data) }} · {{ $u->label }}</span>
                        <span class="text-nowrap fw-semibold {{ $u->valor_cents >= 0 ? 'text-success' : 'text-danger' }}">{{ $signed($u->valor_cents) }}</span>
                    </div>
                </div>
            @endif

            <button type="button" class="btn btn-link btn-sm p-0 mt-2" data-bs-toggle="modal" data-bs-target="#fichaCrMovimentosModal">
                Ver movimentos e marcações ({{ $cr['movimentos']->count() }})
            </button>
        @endif
    </div>
</div>

@if ($temHistorico)
    <div class="modal fade" id="fichaCrMovimentosModal" tabindex="-1" aria-labelledby="fichaCrMovimentosTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="fichaCrMovimentosTitle">Créditos de {{ $cliente->name }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 client-credits__table">
                            <thead>
                                <tr>
                                    <th>Data</th>
                                    <th>Movimento</th>
                                    <th>Marcação</th>
                                    <th class="text-end">Valor</th>
                                    <th class="text-end">Saldo</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($cr['movimentos'] as $m)
                                    <tr>
                                        <td class="text-nowrap">{{ $diaHora($m->data) }}</td>
                                        <td>
                                            {{ $m->label }}
                                            @if ($m->nota && $canRefundCredits)
                                                <div class="small text-muted">{{ $m->nota }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($m->event)
                                                <a href="{{ $m->agenda_url }}" class="text-nowrap" title="Abrir a marcação na Agenda">{{ $diaHora($m->event->start_at) }}</a>
                                                @if ($m->servicos !== '')
                                                    <div class="small text-muted">{{ $m->servicos }}</div>
                                                @endif
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="text-end text-nowrap fw-semibold {{ $m->valor_cents >= 0 ? 'text-success' : 'text-danger' }}">{{ $signed($m->valor_cents) }}</td>
                                        <td class="text-end text-nowrap">{{ $eur($m->saldo_cents) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endif

@if ($canRefundCredits && $cr['saldo_cents'] > 0)
    <div class="modal fade" id="fichaCrRefundModal" tabindex="-1" aria-labelledby="fichaCrRefundTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="{{ route('dashboard.clientes.creditos.reembolso', ['client' => $cliente]) }}" class="modal-content" id="fichaCrRefundForm">
                @csrf
                <input type="hidden" name="voltar" value="ficha">
                <input type="hidden" name="token" value="">
                <div class="modal-header">
                    <h5 class="modal-title" id="fichaCrRefundTitle">Reembolsar créditos</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">
                        <span class="fw-semibold">{{ $cliente->name }}</span> tem <span class="fw-semibold">{{ $eur($cr['saldo_cents']) }}</span> em créditos.
                        O valor reembolsado sai dos créditos da cliente.
                    </p>
                    <div class="mb-3">
                        <label class="form-label" for="fichaCrRefundAmount">Valor reembolsado (€)</label>
                        <input type="number" class="form-control" id="fichaCrRefundAmount" name="amount" step="0.01" min="0.01"
                            max="{{ number_format($cr['saldo_cents'] / 100, 2, '.', '') }}" value="{{ number_format($cr['saldo_cents'] / 100, 2, '.', '') }}" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="fichaCrRefundMethod">Como foi devolvido</label>
                        <select class="form-select" id="fichaCrRefundMethod" name="method" required>
                            @foreach ($refundMethods as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-1">
                        <label class="form-label" for="fichaCrRefundNote">Nota interna <span class="text-muted">(opcional)</span></label>
                        <textarea class="form-control" id="fichaCrRefundNote" name="note" rows="2" maxlength="500"></textarea>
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
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var modalEl = document.getElementById('fichaCrRefundModal');
        var form = document.getElementById('fichaCrRefundForm');
        if (!modalEl || !form) return;
        // Um token novo por abertura: evita registar o mesmo reembolso duas vezes (duplo clique ou reenvio).
        modalEl.addEventListener('show.bs.modal', function () {
            form.querySelector('[name="token"]').value = (window.crypto && crypto.randomUUID)
                ? crypto.randomUUID()
                : String(Date.now()) + Math.random().toString(16).slice(2);
            var submit = form.querySelector('[type="submit"]');
            if (submit) submit.disabled = false;
        });
        form.addEventListener('submit', function () {
            var submit = form.querySelector('[type="submit"]');
            if (submit) submit.disabled = true;
        });
    });
    </script>
@endif

<style>
    .client-credits .card-body { font-size: .8125rem; }
    .client-credits__balance { font-size: 1.35rem; font-weight: 600; line-height: 1.2; }
    .client-credits__stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(80px, 1fr)); gap: .5rem; padding: .6rem 0; border-top: 1px solid var(--bs-border-color); border-bottom: 1px solid var(--bs-border-color); margin-bottom: .6rem; }
    .client-credits__stats span { display: block; font-size: .72rem; color: var(--bs-secondary-color); }
    .client-credits__stats strong { font-weight: 600; }
    .client-credits__last { font-size: .8rem; }
    .client-credits__last > .text-muted { font-size: .72rem; }
    .client-credits__table { font-size: .8125rem; }
    .client-credits__table th { font-size: .72rem; text-transform: uppercase; color: var(--bs-secondary-color); font-weight: 600; }
    .client-credits__table td, .client-credits__table th { padding-left: .75rem; padding-right: .75rem; }
</style>

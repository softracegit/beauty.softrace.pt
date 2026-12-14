{{-- Ficha da cliente: cartões guardados no Stripe (pela cliente, no booking). Só receção e admin. --}}
@php
    // Ícones das marcas: payment-icons (MPL-2.0), em public/template/img/payment-icons. Marca desconhecida → cartão genérico.
    $brandIcons = [
        'visa' => ['visa', 'Visa'],
        'mastercard' => ['mastercard', 'Mastercard'],
        'amex' => ['amex', 'American Express'],
        'american_express' => ['amex', 'American Express'],
        'discover' => ['discover', 'Discover'],
        'diners' => ['diners', 'Diners Club'],
        'jcb' => ['jcb', 'JCB'],
        'unionpay' => ['unionpay', 'UnionPay'],
        'maestro' => ['maestro', 'Maestro'],
    ];
    $now = now();
@endphp
<div class="card mb-3 client-pay-methods">
    <div class="card-header">
        <h5 class="card-title mb-0">Métodos de pagamento</h5>
    </div>
    <div class="card-body">
        @forelse ($cards as $card)
            @php
                $brandKey = strtolower(str_replace([' ', '-'], '_', (string) $card->brand));
                [$iconFile, $brandLabel] = $brandIcons[$brandKey] ?? ['default', $card->brand ? ucfirst((string) $card->brand) : 'Cartão'];
                $expired = $card->exp_year && $card->exp_month
                    && \Carbon\Carbon::create((int) $card->exp_year, (int) $card->exp_month, 1)->endOfMonth()->lt($now);
            @endphp
            <div class="client-pay-method d-flex align-items-start gap-2 {{ ! $loop->last ? 'mb-3' : '' }}">
                <img src="{{ asset('template/img/payment-icons/'.$iconFile.'.svg') }}" class="client-pay-method__icon" alt="{{ $brandLabel }}" title="{{ $brandLabel }}" width="34" height="21">
                <div class="flex-grow-1 min-w-0">
                    <div class="fw-semibold text-nowrap">•••• {{ $card->last4 ?: '????' }}</div>
                    <small class="text-muted">
                        Cartão
                        @if ($card->exp_month && $card->exp_year)
                            · validade {{ str_pad((string) $card->exp_month, 2, '0', STR_PAD_LEFT) }}/{{ substr((string) $card->exp_year, -2) }}
                        @endif
                    </small>
                    @if ($card->created_at)
                        <small class="text-muted d-block">Adicionado a {{ \App\Support\DateTimeDisplay::formatInstant($card->created_at, $cliente->store_id ? (int) $cliente->store_id : null, 'd/m/Y') }}</small>
                    @endif
                </div>
                @if ($expired)
                    <span class="badge bg-danger-subtle text-danger">Expirado</span>
                @elseif ($card->is_default)
                    <span class="badge bg-light text-secondary border">Predefinido</span>
                @endif
            </div>
        @empty
            <div class="text-muted small">Sem cartões guardados. A cliente pode guardar um cartão ao pagar no booking.</div>
        @endforelse
    </div>
</div>
<style>
    .client-pay-method { font-size: .8125rem; line-height: 1.35; }
    .client-pay-method small { font-size: .75rem; }
    .client-pay-method .badge { font-size: .6875rem; }
    .client-pay-method__icon { width: 34px; height: 21px; flex-shrink: 0; margin-top: 1px; border-radius: 3px; }
</style>

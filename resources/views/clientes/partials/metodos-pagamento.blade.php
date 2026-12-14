{{-- Ficha da cliente: cartões guardados no Stripe (pela cliente, no booking). Só receção e admin. --}}
@php
    // Ícones das marcas (Font Awesome, já carregado no CRM); marca desconhecida → cartão genérico.
    $brandIcons = [
        'visa' => ['fa-brands fa-cc-visa', '#1a1f71', 'Visa'],
        'mastercard' => ['fa-brands fa-cc-mastercard', '#eb001b', 'Mastercard'],
        'amex' => ['fa-brands fa-cc-amex', '#2e77bc', 'American Express'],
        'american_express' => ['fa-brands fa-cc-amex', '#2e77bc', 'American Express'],
        'discover' => ['fa-brands fa-cc-discover', '#e55c20', 'Discover'],
        'diners' => ['fa-brands fa-cc-diners-club', '#0079be', 'Diners Club'],
        'jcb' => ['fa-brands fa-cc-jcb', '#0b4ea2', 'JCB'],
    ];
    $now = now();
    $stripeTest = $cliente->store_id ? str_starts_with(\App\Support\StripeCredentials::secretKey((int) $cliente->store_id), 'sk_test') : false;
    $customerId = (string) ($cliente->stripe_customer_id ?? '');
@endphp
<div class="card mb-3 client-pay-methods">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
        <h5 class="card-title mb-0">Métodos de pagamento</h5>
        @if ($customerId !== '' && auth()->user()->isAdmin())
            <a href="https://dashboard.stripe.com/{{ $stripeTest ? 'test/' : '' }}customers/{{ $customerId }}" target="_blank" rel="noopener" class="small">Abrir no Stripe <i class="ph ph-arrow-square-out"></i></a>
        @endif
    </div>
    <div class="card-body">
        @forelse ($cards as $card)
            @php
                $brandKey = strtolower(str_replace([' ', '-'], '_', (string) $card->brand));
                [$icon, $color, $brandLabel] = $brandIcons[$brandKey] ?? ['ph-duotone ph-credit-card', '#6c757d', $card->brand ? ucfirst((string) $card->brand) : 'Cartão'];
                $expired = $card->exp_year && $card->exp_month
                    && \Carbon\Carbon::create((int) $card->exp_year, (int) $card->exp_month, 1)->endOfMonth()->lt($now);
            @endphp
            <div class="client-pay-method d-flex align-items-center gap-2 {{ ! $loop->last ? 'mb-2' : '' }}">
                <i class="{{ $icon }} client-pay-method__icon" style="color: {{ $color }}" title="{{ $brandLabel }}" aria-label="{{ $brandLabel }}"></i>
                <div class="flex-grow-1 min-w-0">
                    <div class="fw-semibold text-nowrap">{{ $brandLabel }} •••• {{ $card->last4 ?: '????' }}</div>
                    <small class="text-muted">
                        Cartão
                        @if ($card->exp_month && $card->exp_year)
                            · validade {{ str_pad((string) $card->exp_month, 2, '0', STR_PAD_LEFT) }}/{{ substr((string) $card->exp_year, -2) }}
                        @endif
                    </small>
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
    .client-pay-method__icon { font-size: 1.9rem; line-height: 1; width: 2.2rem; text-align: center; flex-shrink: 0; }
</style>

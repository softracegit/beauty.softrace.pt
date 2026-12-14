@extends('booking.layout')

@section('title', __('booking.flow.step3_page_title'))

@section('body_class', 'booking-page booking-page--step3')

@push('head')
    @php
        $bookingClientHasFullProfileAtLoad =
            ($bookingClient ?? null)
            && trim((string) (($bookingClient->name ?? ''))) !== ''
            && trim((string) (($bookingClient->email ?? ''))) !== ''
            && trim((string) (($bookingClient->phone ?? ''))) !== '';
        $bookingClientNeedsPhoneForm =
            !($bookingClient ?? null)
            || ! $bookingClientHasFullProfileAtLoad;
    @endphp
    @if($bookingClientNeedsPhoneForm)
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/css/intlTelInput.css">
    @endif
@endpush

@section('content')
    <div class="booking-app d-flex flex-column min-vh-100"
        data-booking-payment-required="{{ ($onlineBookingPaymentRequired ?? true) ? '1' : '0' }}"
        data-booking-payment-intent-url="{{ $bookingPaymentIntentUrl }}"
        data-booking-payment-complete-url="{{ $bookingPaymentCompleteUrl }}"
        data-booking-accept-terms-url="{{ $bookingAcceptTermsUrl ?? '' }}"
        data-booking-confirm-without-payment-url="{{ $bookingConfirmWithoutPaymentUrl }}"
        data-booking-stripe-methods="{{ implode(',', $bookingStripeMethods ?? []) }}"
        @php
            $bookingStoreIdForDeposit = isset($bookingStore) ? (int) $bookingStore->id : \App\Models\Store::defaultPublicBookingStoreId();
            $bookingDepositPolicy = \App\Support\DepositPolicy::forStore($bookingStoreIdForDeposit);
        @endphp
        data-booking-deposit-percent="{{ (int) (\App\Support\DepositPolicy::resolve($bookingStoreIdForDeposit, 100, \App\Support\DepositPolicy::CHANNEL_BOOKING)['percent_equivalent'] ?? 20) }}"
        data-booking-deposit-policy='@json($bookingDepositPolicy)'
    >
        @include('booking.partials.navbar')

        <div class="flex-grow-1 booking-main-body">
            <div @class(['container booking-container-wide px-3 pb-2 pt-0', 'booking-elegant-container' => ($bookingUsesRefinedLayout ?? false)])>
                <div @class(['row g-4 g-lg-5 align-items-start align-items-lg-stretch booking-services-row', 'booking-elegant-split' => ($bookingUsesRefinedLayout ?? false)])>
                    <div class="col-lg-8 booking-elegant-main">
                        <main class="pt-1">
                            @include('booking.partials.elegant-flow-header', [
                                'elegantActiveStep' => 4,
                                'elegantFlowTitle' => __('booking.flow.step3_heading'),
                            ])
                            <div @class(['d-flex align-items-center mb-3 ps-1 booking-page-main-heading', 'booking-elegant-hide-heading' => ($bookingUsesRefinedLayout ?? false)])>
                                <h1 class="booking-services-heading h6 fw-semibold text-dark mb-0 flex-grow-1 min-width-0">{{ __('booking.flow.step3_heading') }}</h1>
                            </div>

                            <section class="booking-category-section booking-step3-section">
                                <div class="card border shadow-sm rounded-3 booking-category-card">
                                    <div class="card-body">
                                        <div id="booking-checkout-error" class="alert alert-danger py-2 px-3 small mb-3 d-none" role="alert"></div>

                                        @if($bookingClient ?? null)
                                            @php
                                                $bookingClientHasFullProfile =
                                                    trim((string) ($bookingClient->name ?? '')) !== ''
                                                    && trim((string) ($bookingClient->email ?? '')) !== ''
                                                    && trim((string) ($bookingClient->phone ?? '')) !== '';
                                                $welcomeFirst = trim((string) ($bookingClient->name ?? ''));
                                                $welcomeFirst = $welcomeFirst !== '' ? explode(' ', $welcomeFirst, 2)[0] : '';
                                            @endphp
                                            <h2 class="fw-semibold text-dark mb-3 booking-step3-welcome">
                                                @if($welcomeFirst !== '')
                                                    {{ __('booking.flow.welcome_name', ['name' => $welcomeFirst]) }}
                                                @else
                                                    {{ __('booking.flow.welcome') }}
                                                @endif
                                            </h2>
                                            @if($bookingClientHasFullProfile)
                                                <form id="booking-checkout-form" novalidate>
                                                    <input type="hidden" name="name" value="{{ e($bookingClient->name) }}">
                                                    <input type="hidden" name="email" value="{{ e($bookingClient->email ?? '') }}">
                                                    <input type="hidden" name="phone" value="{{ e($bookingClient->phone ?? '') }}">
                                                    @include('booking.partials.checkout-notes-fields', [
                                                        'notesPlaceholder' => __('booking.flow.notes_placeholder_logged_in'),
                                                    ])
                                                </form>
                                            @else
                                                <form id="booking-checkout-form" novalidate>
                                                    <div class="alert alert-light border small mb-3" role="status">
                                                        {{ __('booking.flow.complete_profile_alert') }}
                                                    </div>
                                                    <div class="mb-3">
                                                        <label for="booking-contact-name" class="form-label small text-muted mb-1">{{ __('booking.flow.name_label') }}</label>
                                                        <input id="booking-contact-name" name="name" type="text" class="form-control" autocomplete="name" required value="{{ e($bookingClient->name ?? '') }}">
                                                    </div>

                                                    <div class="row g-3 mb-3">
                                                        <div class="col-12 col-md-6">
                                                            <label for="booking-contact-phone" class="form-label small text-muted mb-1">{{ __('booking.flow.phone_label') }}</label>
                                                            <input id="booking-contact-phone" name="phone_display" type="tel" class="form-control booking-phone-input" autocomplete="tel" required value="{{ e($bookingClient->formatted_phone ?? $bookingClient->phone ?? '') }}">
                                                            <input id="booking-contact-phone-e164" name="phone" type="hidden" value="{{ e($bookingClient->phone ?? '') }}">
                                                        </div>
                                                        <div class="col-12 col-md-6">
                                                            <label for="booking-contact-email" class="form-label small text-muted mb-1">{{ __('booking.flow.email_label') }}</label>
                                                            <input id="booking-contact-email" name="email" type="email" class="form-control" autocomplete="email" required value="{{ e($bookingClient->email ?? '') }}" @if(trim((string) ($bookingClient->email ?? '')) !== '') readonly @endif>
                                                        </div>
                                                    </div>

                                                    @include('booking.partials.checkout-notes-fields')
                                                </form>
                                            @endif
                                        @else
                                            <h2 class="fw-semibold text-dark mb-3 booking-step3-welcome">{{ __('booking.flow.welcome') }}</h2>
                                            <form id="booking-checkout-form" novalidate>
                                                <div class="mb-3">
                                                    <label for="booking-contact-name" class="form-label small text-muted mb-1">{{ __('booking.flow.name_label') }}</label>
                                                    <input id="booking-contact-name" name="name" type="text" class="form-control" autocomplete="name" required>
                                                </div>

                                                <div class="row g-3 mb-3">
                                                    <div class="col-12 col-md-6">
                                                        <label for="booking-contact-phone" class="form-label small text-muted mb-1">{{ __('booking.flow.phone_label') }}</label>
                                                        <input id="booking-contact-phone" name="phone_display" type="tel" class="form-control booking-phone-input" autocomplete="tel" required>
                                                        <input id="booking-contact-phone-e164" name="phone" type="hidden">
                                                    </div>
                                                    <div class="col-12 col-md-6">
                                                        <label for="booking-contact-email" class="form-label small text-muted mb-1">{{ __('booking.flow.email_label') }}</label>
                                                        <input id="booking-contact-email" name="email" type="email" class="form-control" autocomplete="email" required>
                                                    </div>
                                                </div>

                                                @include('booking.partials.checkout-notes-fields')
                                            </form>

                                            <p class="small text-muted mt-3 mb-0">
                                                {{ __('booking.flow.already_have_account') }}
                                                <button type="button" class="btn btn-link btn-sm p-0 align-baseline text-decoration-none fw-semibold js-booking-open-auth-modal">{{ __('booking.flow.login_with_code') }}</button>
                                            </p>
                                        @endif

                                        {{-- O motivo do pré-pagamento (ou da dispensa) está no modal de ajuda junto a «Hoje paga…» --}}

                                        <div id="booking-payment-panel" class="booking-step3-block booking-step3-payment d-none"@if(!($onlineBookingPaymentRequired ?? true)) hidden @endif>
                                            <header class="mb-3">
                                                <h2 class="h6 fw-semibold text-dark mb-2">{{ __('booking.flow.payment_heading') }}</h2>
                                                <p class="small text-muted mb-0">
                                                    {{ __('booking.flow.payment_intro') }}
                                                </p>
                                            </header>

                                            <div class="booking-payment-breakdown rounded-3 mb-3">
                                                <div class="booking-payment-breakdown__row">
                                                    <span class="booking-payment-breakdown__label">{{ __('booking.flow.payment_total') }}</span>
                                                    <span class="booking-payment-breakdown__value" id="booking-pay-total-amount">—</span>
                                                </div>
                                                <div class="booking-payment-breakdown__row">
                                                    <span class="booking-payment-breakdown__label">
                                                        {{ __('booking.flow.payment_deposit_label') }}<span id="booking-pay-deposit-pct-wrap" class="d-none"> (<span id="booking-pay-deposit-pct">—</span>%)</span>
                                                    </span>
                                                    <span class="booking-payment-breakdown__value" id="booking-pay-deposit-amount">—</span>
                                                </div>
                                                <div class="booking-payment-breakdown__row booking-payment-breakdown__row--muted">
                                                    <span class="booking-payment-breakdown__label">{{ __('booking.flow.payment_remaining') }}</span>
                                                    <span class="booking-payment-breakdown__value" id="booking-pay-remaining-amount">—</span>
                                                </div>
                                            </div>
                                            @if(($walletBalanceCents ?? 0) > 0)
                                                <div class="booking-payment-wallet-option rounded-3 mb-3" id="booking-wallet-apply-wrap" data-balance-cents="{{ (int) $walletBalanceCents }}">
                                                    <div class="form-check booking-payment-wallet-option__check mb-0">
                                                        <input class="form-check-input" type="checkbox" id="booking-wallet-apply" value="1" checked>
                                                        <label class="form-check-label" for="booking-wallet-apply">
                                                            <span class="booking-payment-wallet-option__title d-block fw-semibold text-dark">
                                                                {{ __('booking.flow.wallet_use_title') }}
                                                            </span>
                                                            @php
                                                                $walletHint = __('booking.flow.wallet_use_hint', ['balance' => 'WALLET_BALANCE_PLACEHOLDER']);
                                                                [$walletHintBefore, $walletHintAfter] = array_pad(explode('WALLET_BALANCE_PLACEHOLDER', $walletHint, 2), 2, '');
                                                            @endphp
                                                            <span class="booking-payment-wallet-option__hint d-block small text-muted mt-1">
                                                                {!! $walletHintBefore !!}<strong id="booking-wallet-balance-display">{{ number_format($walletBalanceCents / 100, 2, ',', ' ') }} €</strong>{!! $walletHintAfter !!}
                                                            </span>
                                                        </label>
                                                    </div>
                                                </div>
                                            @endif
                                            <div id="booking-wallet-covers-deposit-msg" class="booking-payment-credits-only rounded-3 mb-3 d-none" role="status">
                                                <div class="d-flex gap-2 align-items-start">
                                                    <i class="bi bi-check-circle-fill text-success booking-payment-credits-only__icon" aria-hidden="true"></i>
                                                    <div class="small">
                                                        <p class="fw-semibold text-dark mb-1">{{ __('booking.flow.wallet_covers_title') }}</p>
                                                        <p class="text-muted mb-0">
                                                            {{ __('booking.flow.wallet_covers_body') }}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div id="booking-stripe-payment-wrap" class="booking-payment-card-section">
                                                <p class="fw-semibold text-dark small mb-1">{{ __('booking.flow.payment_section_title') }}</p>
                                                <p id="booking-pay-wallet-used-line" class="small text-muted mb-1 d-none">
                                                    {{ __('booking.flow.wallet_used_line') }}
                                                    <strong class="text-success" id="booking-pay-wallet-used-amount">—</strong>
                                                </p>
                                                <p class="small text-muted mb-3">
                                                    {{ __('booking.flow.pay_now_line') }}
                                                    <strong id="booking-pay-card-amount">—</strong>
                                                </p>
                                                <div id="booking-stripe-mount" class="mb-2"></div>
                                                <p id="booking-stripe-error" class="small text-danger mb-0 d-none" role="alert"></p>
                                            </div>
                                            {{-- Sem cartão nem MB WAY: contacto da loja (a receção marca e decide como cobrar) --}}
                                            @php
                                                $cantPayWhatsapp = preg_replace('/\D+/', '', (string) config('booking.booking_whatsapp', ''));
                                                $cantPayPhone = (string) ($bookingStoreProfile['phone'] ?? '');
                                                $cantPayPhoneHref = (string) ($bookingStoreProfile['phone_tel_href'] ?? '');
                                            @endphp
                                            @if ($cantPayWhatsapp !== '' || ($cantPayPhone !== '' && $cantPayPhoneHref !== ''))
                                                <div class="booking-cant-pay-online mt-3" role="note">
                                                    <p class="fw-semibold text-dark small mb-1">{{ __('booking.flow.cant_pay_online_title') }}</p>
                                                    <p class="small text-muted mb-2">{{ __('booking.flow.cant_pay_online_body') }}</p>
                                                    <div class="d-flex flex-wrap gap-2">
                                                        @if ($cantPayWhatsapp !== '')
                                                            <a href="https://wa.me/{{ $cantPayWhatsapp }}" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener noreferrer">
                                                                <i class="bi bi-whatsapp me-1" aria-hidden="true"></i>{{ __('booking.flow.cant_pay_online_whatsapp') }}
                                                            </a>
                                                        @endif
                                                        @if ($cantPayPhone !== '' && $cantPayPhoneHref !== '')
                                                            <a href="{{ $cantPayPhoneHref }}" class="btn btn-sm btn-outline-secondary">
                                                                <i class="bi bi-telephone me-1" aria-hidden="true"></i>{{ $cantPayPhone }}
                                                            </a>
                                                        @endif
                                                    </div>
                                                </div>
                                            @endif
                                        </div>

                                        {{-- Fatura depois do pagamento (e do «Não consegue pagar online?»), antes da política de cancelamento --}}
                                        <div class="booking-step3-block booking-step3-invoice"@if(!($onlineBookingPaymentRequired ?? true)) hidden @endif aria-label="{{ __('booking.flow.invoice_section_aria') }}">
                                            <h2 class="h6 fw-semibold text-dark mb-2">{{ __('booking.flow.invoice_heading') }}</h2>
                                            @include('booking.partials.checkout-invoice-options', ['bookingClient' => $bookingClient ?? null])
                                        </div>

                                    </div>
                                </div>
                            </section>

                            {{-- Mobile: a nota do que paga hoje fica no conteúdo (em desktop está no resumo, junto ao botão); o JS atualiza --}}
                            <div class="booking-summary-pay-note booking-summary-pay-note--content d-lg-none{{ ! ($onlineBookingPaymentRequired ?? true) ? '' : ' booking-summary-pay-note--pending' }}" role="note" data-booking-pay-note>
                                <i class="bi {{ ! ($onlineBookingPaymentRequired ?? true) ? 'bi-check-circle' : 'bi-credit-card' }} booking-summary-pay-note__icon" aria-hidden="true" data-booking-pay-note-icon></i>
                                <div class="booking-summary-pay-note__text">
                                    <span class="booking-summary-pay-note__title-row">
                                        <span class="booking-summary-pay-note__title" data-booking-pay-note-title>{{ __('booking.partials.pay_at_store_title') }}</span>
                                        @if (! empty($depositHelp))
                                            <button type="button" class="booking-summary-pay-note__help" data-bs-toggle="modal" data-bs-target="#booking-deposit-help-modal" aria-label="{{ __('booking.deposit_help.help_aria') }}" title="{{ __('booking.deposit_help.help_aria') }}">
                                                <i class="bi bi-info-circle" aria-hidden="true"></i>
                                            </button>
                                        @endif
                                    </span>
                                    <span class="booking-summary-pay-note__body" data-booking-pay-note-body>{{ __('booking.partials.pay_at_store_body') }}</span>
                                </div>
                            </div>

                            <section class="booking-category-section booking-step3-section" aria-label="{{ __('booking.flow.cancellation_heading') }}">
                                <div class="card border shadow-sm rounded-3 booking-category-card">
                                    <div class="card-body">
                                        <h3 class="h6 fw-semibold text-dark mb-0 pb-3 border-bottom">{{ __('booking.flow.cancellation_heading') }}</h3>
                                        <div class="pt-3">
                                        @if (trim((string) ($bookingCancellationPolicyText ?? '')) !== '')
                                            {{-- Texto livre definido no CRM (Definições → Agendamentos) --}}
                                            <p class="booking-cancel-policy__text small mb-3">{!! nl2br(e($bookingCancellationPolicyText)) !!}</p>
                                        @endif
                                        @include('booking.partials.cancellation-policy-visual', [
                                            'bookingCancellationPreviewUrl' => $bookingCancellationPreviewUrl ?? null,
                                            'onlineBookingPaymentRequired' => $onlineBookingPaymentRequired ?? true,
                                        ])
                                        @php $legalLinkQuery = array_filter(['loja' => $bookingStoreSlug ?? null]); @endphp
                                        <div class="form-check booking-accept-terms mt-3 pt-3 border-top">
                                            <input class="form-check-input" type="checkbox" value="1" id="booking-accept-terms" required>
                                            <label class="form-check-label small" for="booking-accept-terms">
                                                {!! __('booking.legal.accept', [
                                                    'terms' => '<a href="'.e(route('legal.terms', $legalLinkQuery)).'" target="_blank" rel="noopener noreferrer">'.e(__('booking.legal.terms')).'</a>',
                                                    'privacy' => '<a href="'.e(route('legal.privacy', $legalLinkQuery)).'" target="_blank" rel="noopener noreferrer">'.e(__('booking.legal.privacy')).'</a>',
                                                ]) !!}
                                            </label>
                                            <p id="booking-accept-terms-error" class="booking-accept-terms__error small mb-0 mt-2 d-none" role="alert"></p>
                                        </div>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        </main>
                    </div>

                    <div @class(['col-lg-4 booking-summary-column', 'booking-elegant-summary' => ($bookingUsesRefinedLayout ?? false)])>
                        @include('booking.partials.summary-panel', [
                            'summaryTitle' => __('booking.partials.summary_title'),
                            'showNextButton' => true,
                            'nextUrl' => '#',
                            'nextRequires' => 'checkout',
                            'nextLabel' => ($onlineBookingPaymentRequired ?? true) ? __('booking.flow.confirm_button') : __('booking.flow.book_button'),
                            'nextClass' => ($onlineBookingPaymentRequired ?? true) ? 'btn-dark' : 'btn-success',
                            'showPayAtStoreNote' => ! ($onlineBookingPaymentRequired ?? true),
                            'showPayNote' => true,
                        ])
                    </div>
                </div>
            </div>
        </div>
    </div>

    @include('booking.partials.store-offcanvas')
    @if (! empty($depositHelp))
        @include('booking.partials.deposit-help-modal', ['depositHelp' => $depositHelp, 'depositExemptMessage' => $depositExemptMessage ?? null])
    @endif
@endsection

@push('scripts')
    @if($onlineBookingPaymentRequired ?? true)
        {{-- Sem defer: garante window.Stripe antes de app.js e do mount do Payment Element (evita inputs invisíveis). --}}
        <script src="https://js.stripe.com/v3/"></script>
    @endif
    @if($bookingClientNeedsPhoneForm)
        <script src="https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/intlTelInput.min.js" defer></script>
    @endif
@endpush

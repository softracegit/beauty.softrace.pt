{{-- Ajuda do pré-pagamento: o caso da cliente (o JS atualiza) e as regras da loja --}}
@php
    $dh = $depositHelp;
    $dhPeriod = trans_choice('booking.deposit_help.period', $dh['months'], ['months' => $dh['months']]);
    $dhCase = (string) ($depositExemptMessage ?? '');
@endphp
<div class="modal fade" id="booking-deposit-help-modal" tabindex="-1" aria-labelledby="booking-deposit-help-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-0 pb-1">
                <h2 class="h5 mb-0" id="booking-deposit-help-title">{{ __('booking.deposit_help.title') }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('booking.deposit_help.close') }}"></button>
            </div>
            <div class="modal-body pt-1">
                <div id="booking-deposit-help-case" class="booking-deposit-help__case{{ $dhCase === '' ? ' d-none' : '' }}" data-default-text="{{ $dhCase }}">
                    <p class="booking-deposit-help__case-heading">{{ __('booking.deposit_help.case_heading') }}</p>
                    <p class="mb-0" id="booking-deposit-help-case-text">{{ $dhCase }}</p>
                </div>

                <p class="booking-deposit-help__heading">{{ __('booking.deposit_help.rules_heading') }}</p>
                <ul class="booking-deposit-help__rules">
                    @if ($dh['who_pays'] === \App\Support\DepositPolicy::WHO_ALL)
                        <li><strong>{{ __('booking.deposit_help.all_title') }}</strong> {{ __('booking.deposit_help.all_body') }}</li>
                    @else
                        <li><strong>{{ __('booking.deposit_help.first_visit_title') }}</strong> {{ __('booking.deposit_help.first_visit_body') }}</li>
                        <li><strong>{{ __('booking.deposit_help.regular_title') }}</strong> {{ __('booking.deposit_help.regular_body') }}</li>
                        <li><strong>{{ __('booking.deposit_help.incidents_title') }}</strong> {{ trans_choice('booking.deposit_help.incidents_body', $dh['deposit_after'], ['count' => $dh['deposit_after'], 'period' => $dhPeriod]) }}</li>
                    @endif
                    @if ($dh['full_after'] > 0)
                        <li><strong>{{ __('booking.deposit_help.full_title') }}</strong> {{ trans_choice('booking.deposit_help.full_body', $dh['full_after'], ['count' => $dh['full_after'], 'period' => $dhPeriod]) }}</li>
                    @endif
                    @if ($dh['reset_after_full_paid'] && $dh['full_after'] > 0)
                        <li><strong>{{ __('booking.deposit_help.reset_title') }}</strong> {{ __('booking.deposit_help.reset_body') }}</li>
                    @endif
                </ul>
                <p class="small text-muted mb-0">{{ __('booking.deposit_help.remaining_note') }}</p>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-dark" data-bs-dismiss="modal">{{ __('booking.deposit_help.close') }}</button>
            </div>
        </div>
    </div>
</div>

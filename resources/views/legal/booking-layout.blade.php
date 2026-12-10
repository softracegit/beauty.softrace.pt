{{-- Páginas legais com loja: navbar e rodapé do Booking (sem resumo). --}}
@extends('booking.layout')

@section('title', $pageTitle)

@section('body_class', 'booking-page booking-page--legal')

@push('head')
    @include('legal.partials.document-styles')
    <style>
        .booking-page--legal .legal-page {
            max-width: 48rem;
            padding: 1.5rem 0 3rem;
        }
        /* Temas refinados: o contentor não tem margens próprias; segue as da navbar. */
        .booking-theme--refined.booking-page--legal .legal-booking-wrap {
            padding-left: clamp(1rem, 3vw, 2rem) !important;
            padding-right: clamp(1rem, 3vw, 2rem) !important;
        }
        @media (min-width: 992px) {
            body[data-booking-theme="minimal"].booking-page--legal .legal-booking-wrap {
                padding-left: var(--booking-elegant-main-padding-x) !important;
                padding-right: var(--booking-elegant-main-padding-x) !important;
            }
        }
        /* Largura "Estreito" (CRM): mesma coluna centrada da navbar. */
        body[data-booking-theme="minimal"][data-booking-width="narrow"].booking-page--legal .legal-booking-wrap {
            max-width: var(--booking-min-max-width) !important;
            margin-left: auto;
            margin-right: auto;
        }
    </style>
@endpush

@section('content')
    <div class="booking-app d-flex flex-column min-vh-100">
        @include('booking.partials.navbar')

        <div class="flex-grow-1 booking-main-body">
            <div @class(['container booking-container-wide legal-booking-wrap px-3 pb-4 pt-0', 'booking-elegant-container' => ($bookingUsesRefinedLayout ?? false)])>
                <main class="legal-page">
                    @yield('legal_content')
                </main>
            </div>
        </div>
    </div>

    @include('booking.partials.store-offcanvas')
@endsection

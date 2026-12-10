<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $pageTitle }} — {{ $legalBrandName ?? $companyName }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('template/vendor/bootstrap/css/bootstrap.min.css') }}">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
            background: #f8f9fa;
            color: #212529;
        }
        .legal-page {
            max-width: 48rem;
            margin: 0 auto;
            padding: 2rem 1rem 3rem;
        }
        .legal-nav {
            font-size: 0.875rem;
            border-top: 1px solid #dee2e6;
            margin-top: 2.5rem;
            padding-top: 1.25rem;
        }
        .legal-nav a {
            color: #212529;
            text-decoration: none;
        }
        .legal-nav a:hover {
            text-decoration: underline;
        }
    </style>
    @include('legal.partials.document-styles')
</head>
<body>
    <main class="legal-page">
        @yield('legal_content')

        <nav class="legal-nav d-flex flex-wrap gap-3" aria-label="Documentos legais">
            @php $legalQuery = ! empty($legalStoreSlug) ? ['loja' => $legalStoreSlug] : []; @endphp
            <a href="{{ route('legal.terms', $legalQuery) }}">Termos e Condições</a>
            <a href="{{ route('legal.privacy', $legalQuery) }}">Política de Privacidade</a>
            <a href="{{ route('legal.cookies', $legalQuery) }}">Política de Cookies</a>
        </nav>
    </main>
</body>
</html>

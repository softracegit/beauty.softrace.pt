@extends($legalLayout ?? 'legal.layout')

@section('legal_content')
    <h1>{{ $document->typeLabel() }}</h1>
    <p class="legal-meta">{{ $legalBrandName }} · {{ $document->versionLabel() }}</p>
    <div class="legal-document">
        {!! $document->html() !!}
    </div>
@endsection

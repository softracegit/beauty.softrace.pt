@extends('partials.layouts.main')

@section('title', ($pageTitle ?? 'Ajuda').' | '.config('app.name'))

@section('content')
<div class="ajuda-pagina">
    @yield('ajuda_content')
</div>
@endsection

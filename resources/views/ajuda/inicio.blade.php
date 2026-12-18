@extends('ajuda.layout')

@section('ajuda_content')
<header class="ajuda-hero">
    <h1>Como podemos ajudar?</h1>
    @include('ajuda.partials.pesquisa')
</header>

<div>
    <div class="ajuda-cards ajuda-cards--destaque">
        @foreach ($destaques as $d)
            @include('ajuda.partials.card-tema', ['tema' => $d['tema'], 'titulo' => $d['titulo'], 'resumo' => $d['resumo']])
        @endforeach
    </div>

    @if ($duvidas !== [])
        <section class="ajuda-bloco">
            <h2>Dúvidas frequentes</h2>
            <ul class="ajuda-duvidas">
                @foreach ($duvidas as $d)
                    <li><a href="{{ $d['url'] }}"><span>{{ $d['pergunta'] }}</span><i class="ph ph-caret-right" aria-hidden="true"></i></a></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="ajuda-bloco">
        <h2>Base de conhecimento</h2>
        <p class="ajuda-bloco__nota">Escolha um tema para ver os artigos.</p>
        <div class="ajuda-cards">
            @foreach ($modulos as $m)
                @include('ajuda.partials.card-tema', ['tema' => $m, 'titulo' => $m['titulo'], 'resumo' => $m['resumo']])
            @endforeach
        </div>
    </section>
</div>
@endsection

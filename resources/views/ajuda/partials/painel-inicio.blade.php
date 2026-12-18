@if ($daPagina !== [])
    <section class="ajuda-bloco">
        <h2>Nesta página</h2>
        @include('ajuda.partials.lista-artigos', ['artigos' => $daPagina])
    </section>
@endif
@if ($duvidas !== [])
    <section class="ajuda-bloco">
        <h2>Dúvidas comuns</h2>
        @include('ajuda.partials.duvidas')
    </section>
@endif

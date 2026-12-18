<article class="ajuda-artigo">
    <h1 class="ajuda-titulo">{{ $artigo['titulo'] }}</h1>
    <div class="ajuda-texto">
        {!! $html !!}
    </div>
    <section class="ajuda-voto" data-ajuda-voto="{{ route('ajuda.votar', [$artigo['modulo'], $artigo['slug']]) }}">
        <h2>Este artigo foi útil?</h2>
        <div class="ajuda-voto__botoes">
            <button type="button" data-util="1" aria-pressed="{{ $voto === true ? 'true' : 'false' }}">Sim <i class="ph ph-thumbs-up" aria-hidden="true"></i></button>
            <button type="button" data-util="0" aria-pressed="{{ $voto === false ? 'true' : 'false' }}">Não <i class="ph ph-thumbs-down" aria-hidden="true"></i></button>
        </div>
        <form class="ajuda-voto__comentario" hidden>
            <label>
                <span>O que faltou? (opcional)</span>
                <textarea rows="3" maxlength="500" placeholder="Sem nomes nem contactos de clientes."></textarea>
            </label>
            <button type="submit" class="btn btn-primary btn-sm">Enviar</button>
        </form>
        <p class="ajuda-voto__estado" role="status"></p>
    </section>
    @if ($relacionados !== [])
        <section class="ajuda-relacionados">
            <h2>Ver também</h2>
            @include('ajuda.partials.lista-artigos', ['artigos' => $relacionados])
        </section>
    @endif
    <p class="ajuda-revisto">Revisto em {{ \Illuminate\Support\Carbon::parse($artigo['revisto_em'])->format('d/m/Y') }}</p>
</article>

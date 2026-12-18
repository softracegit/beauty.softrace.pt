{{-- Painel lateral «?»: ajuda da página aberta, sem sair dela. Conteúdo carregado por ajuda.js. --}}
<aside class="ajuda-painel" id="ajudaPainel" role="dialog" aria-labelledby="ajudaPainelTitulo" tabindex="-1" hidden
       data-url="{{ route('ajuda.painel', ['rota' => request()->route()?->getName()]) }}">
    <header class="ajuda-painel__topo">
        <button type="button" class="ajuda-painel__botao" data-ajuda-voltar aria-label="Voltar" hidden><i class="ph ph-arrow-left" aria-hidden="true"></i></button>
        <h2 id="ajudaPainelTitulo">Ajuda</h2>
        <button type="button" class="ajuda-painel__botao" data-ajuda-fechar aria-label="Fechar ajuda"><i class="ph ph-x" aria-hidden="true"></i></button>
    </header>
    <div class="ajuda-painel__corpo">
        @include('ajuda.partials.pesquisa')
        <div data-ajuda-conteudo aria-live="polite"></div>
    </div>
    <footer class="ajuda-painel__fundo">
        <a href="{{ route('ajuda.index') }}" target="_blank" rel="noopener" data-ajuda-abrir>Abrir noutro separador <i class="ph ph-arrow-square-out" aria-hidden="true"></i></a>
    </footer>
</aside>

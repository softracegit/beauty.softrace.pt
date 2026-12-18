<a class="ajuda-card" href="{{ route('ajuda.modulo', $tema['chave']) }}" style="--ajuda-cor: {{ $tema['cor'] }}">
    <span class="ajuda-icone" aria-hidden="true"><i class="ph-duotone {{ $tema['icone'] }}"></i></span>
    <strong>{{ $titulo }}</strong>
    <span class="ajuda-card__resumo">{{ $resumo }}</span>
    @if ($tema['artigos'] === [])
        <span class="ajuda-breve">Em breve</span>
    @endif
</a>

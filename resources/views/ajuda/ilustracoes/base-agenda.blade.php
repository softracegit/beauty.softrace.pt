{{-- Base das ilustrações da agenda (320×180): horas à esquerda e três profissionais. O conteúdo de cada artigo vai no slot «cena». --}}
<svg viewBox="0 0 320 180" aria-hidden="true" focusable="false">
    <rect class="ai-papel" x="22" y="20" width="276" height="180" rx="10" />
    <path class="ai-linha" d="M60 20V180M139 20V180M218 20V180M22 54H298M60 84H298M60 114H298M60 144H298" />
    @foreach ([99, 178, 257] as $x)
        <circle class="ai-pessoa" cx="{{ $x - 18 }}" cy="37" r="7" />
        <rect class="ai-texto" x="{{ $x - 5 }}" y="34.5" width="{{ $loop->iteration === 2 ? 32 : 25 }}" height="5" rx="2.5" />
    @endforeach
    @foreach ([54, 84, 114, 144] as $y)
        <rect class="ai-texto" x="33" y="{{ $y + 5 }}" width="17" height="4" rx="2" />
    @endforeach
    {!! $cena !!}
</svg>

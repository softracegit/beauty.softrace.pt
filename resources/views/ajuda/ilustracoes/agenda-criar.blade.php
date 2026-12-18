{{-- Marcação nova a aparecer num horário vazio --}}
@php(ob_start())
<rect class="ai-bloco" x="64" y="88" width="71" height="52" rx="5" />
<rect class="ai-bloco" x="222" y="58" width="72" height="37" rx="5" />
<rect class="ai-novo" x="143" y="72" width="71" height="68" rx="6" />
<rect class="ai-cor" x="152" y="82" width="40" height="6" rx="3" />
<rect class="ai-cor ai-cor--leve" x="152" y="93" width="28" height="5" rx="2.5" />
<circle class="ai-selo" cx="211" cy="137" r="15" />
<path class="ai-traco" d="M211 130V144M204 137H218" />
@php($cena = ob_get_clean())
@include('ajuda.ilustracoes.base-agenda', ['cena' => $cena])

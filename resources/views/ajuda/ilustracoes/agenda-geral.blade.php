{{-- Um dia normal: várias marcações, um tempo pessoal e a linha da hora atual --}}
@php(ob_start())
<rect class="ai-cheio" x="64" y="58" width="71" height="37" rx="5" />
<rect class="ai-branco" x="72" y="66" width="38" height="5" rx="2.5" />
<rect class="ai-branco ai-branco--leve" x="72" y="76" width="26" height="4" rx="2" />
<rect class="ai-medio" x="143" y="73" width="71" height="52" rx="5" />
<rect class="ai-cor" x="151" y="81" width="42" height="5" rx="2.5" />
<rect class="ai-cor ai-cor--leve" x="151" y="91" width="28" height="4" rx="2" />
<rect class="ai-bloco" x="222" y="58" width="72" height="52" rx="5" />
<rect class="ai-texto" x="230" y="66" width="34" height="5" rx="2.5" />
<rect class="ai-medio" x="64" y="133" width="71" height="60" rx="5" />
<rect class="ai-cor" x="72" y="141" width="34" height="5" rx="2.5" />
<rect class="ai-cheio" x="222" y="133" width="72" height="60" rx="5" />
<rect class="ai-branco" x="230" y="141" width="40" height="5" rx="2.5" />
<rect class="ai-branco ai-branco--leve" x="230" y="151" width="26" height="4" rx="2" />
<path class="ai-agora" d="M60 121H298" />
<circle class="ai-cor" cx="60" cy="121" r="4" />
@php($cena = ob_get_clean())
@include('ajuda.ilustracoes.base-agenda', ['cena' => $cena])

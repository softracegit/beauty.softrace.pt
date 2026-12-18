{{-- Marcação com a lista de estados aberta e um deles escolhido --}}
@php(ob_start())
<rect class="ai-bloco" x="222" y="88" width="72" height="52" rx="5" />
<rect class="ai-cheio" x="64" y="64" width="71" height="70" rx="6" />
<circle class="ai-branco" cx="77" cy="77" r="7" />
<circle class="ai-cor" cx="77" cy="77" r="3.5" />
<rect class="ai-branco" x="89" y="74" width="34" height="6" rx="3" />
<rect class="ai-menu" x="96" y="88" width="112" height="84" rx="8" />
<rect class="ai-escolhido" x="101" y="117" width="102" height="25" rx="5" />
<circle class="ai-ponto" cx="114" cy="104" r="5" />
<rect class="ai-texto" x="126" y="101" width="46" height="6" rx="3" />
<circle class="ai-cor" cx="114" cy="129.5" r="5" />
<rect class="ai-cor" x="126" y="126.5" width="38" height="6" rx="3" />
<path class="ai-traco ai-traco--cor" d="M185 130L189 134L196 125.5" />
<circle class="ai-ponto" cx="114" cy="155" r="5" />
<rect class="ai-texto" x="126" y="152" width="52" height="6" rx="3" />
@php($cena = ob_get_clean())
@include('ajuda.ilustracoes.base-agenda', ['cena' => $cena])

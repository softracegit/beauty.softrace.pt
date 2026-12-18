{{-- Marcação riscada, com um × --}}
@php(ob_start())
<rect class="ai-bloco" x="64" y="58" width="71" height="52" rx="5" />
<rect class="ai-bloco" x="222" y="103" width="72" height="37" rx="5" />
<rect class="ai-anulado" x="143" y="72" width="71" height="68" rx="6" />
<rect class="ai-texto ai-texto--forte" x="152" y="84" width="42" height="6" rx="3" />
<rect class="ai-texto" x="152" y="96" width="28" height="5" rx="2.5" />
<path class="ai-risco" d="M148 87H199" />
<circle class="ai-selo" cx="211" cy="137" r="15" />
<path class="ai-traco" d="M206 132L216 142M216 132L206 142" />
@php($cena = ob_get_clean())
@include('ajuda.ilustracoes.base-agenda', ['cena' => $cena])

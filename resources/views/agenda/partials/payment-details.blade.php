{{-- Agenda → «Pago» → «Ver pagamento». Vars: $event, $total, $pago, $falta, $vendas, $booking, $historico (MarcacaoPaymentDetailsService). --}}
@php
    $eur = fn ($v) => number_format((float) $v, 2, ',', ' ').' €';
    $tz = (int) $event->store_id;
    $dt = fn ($d) => $d ? \App\Support\DateTimeDisplay::formatInstant($d, $tz, 'd/m/Y H:i') : '—';
@endphp
<div class="epd">
    <div class="epd-summary">
        <div><span>Total da marcação</span><strong>{{ $eur($total) }}</strong></div>
        <div><span>Pago</span><strong class="text-success">{{ $eur($pago) }}</strong></div>
        <div><span>Falta pagar</span><strong class="{{ $falta > 0 ? 'text-danger' : '' }}">{{ $eur($falta) }}</strong></div>
    </div>

    @if ($booking)
        <div class="epd-section-title">Pago no booking online</div>
        <div class="epd-item">
            <div class="d-flex justify-content-between gap-2">
                <div>
                    <div class="fw-semibold">{{ $eur($booking->pago) }}</div>
                    <small class="text-muted">
                        {{ $dt($booking->data) }}
                        @if ($booking->creditos > 0)
                            · {{ $eur($booking->stripe) }} no Stripe + {{ $eur($booking->creditos) }} em créditos
                        @endif
                    </small>
                </div>
                @if ($booking->stripe_url)
                    <a href="{{ $booking->stripe_url }}" target="_blank" rel="noopener" class="small text-nowrap">Stripe <i class="ph ph-arrow-square-out"></i></a>
                @endif
            </div>
        </div>
    @endif

    <div class="epd-section-title">Pagamentos e faturas</div>
    @forelse ($vendas as $v)
        <div class="epd-item {{ $v->anulada ? 'epd-item--annulled' : '' }}">
            <div class="d-flex justify-content-between gap-2">
                <div class="min-w-0">
                    <div class="fw-semibold">
                        {{ $v->tipo }} · {{ $v->metodo }}
                        @if ($v->pagamento_anulado)
                            <span class="badge bg-danger-subtle text-danger ms-1">Pagamento anulado</span>
                        @elseif ($v->anulada)
                            <span class="badge bg-danger-subtle text-danger ms-1">Fatura anulada</span>
                        @elseif ($v->rascunho)
                            <span class="badge bg-warning-subtle text-warning ms-1">Rascunho</span>
                        @endif
                    </div>
                    <small class="text-muted d-block">
                        {{ $dt($v->data) }}
                        @if ($v->fatura)
                            · Fatura
                            @if ($v->pdf_url)
                                <a href="{{ $v->pdf_url }}" target="_blank" rel="noopener">{{ $v->fatura }}</a>
                            @else
                                {{ $v->fatura }}
                            @endif
                        @endif
                        @if ($v->cobrado_por)
                            · cobrado por {{ $v->cobrado_por }}
                        @endif
                    </small>
                    @if ($v->gorjeta > 0)
                        <small class="text-muted d-block">Inclui {{ $eur($v->gorjeta) }} de gorjeta</small>
                    @endif
                    @if ($v->outras_marcacoes > 0)
                        <small class="text-muted d-block">Este pagamento inclui {{ $v->outras_marcacoes === 1 ? 'mais 1 marcação' : 'mais '.$v->outras_marcacoes.' marcações' }}.</small>
                    @endif
                    @if ($v->anulada)
                        <small class="text-danger d-block">
                            Anulada {{ $v->anulada_em ? 'a '.$dt($v->anulada_em) : '' }}{{ $v->motivo_anulacao ? ' · '.$v->motivo_anulacao : '' }}
                        </small>
                    @endif
                </div>
                <div class="text-end text-nowrap">
                    <div class="fw-semibold {{ $v->anulada ? 'text-decoration-line-through text-muted' : '' }}">{{ $eur($v->valor) }}</div>
                    @if ($v->stripe_url)
                        <a href="{{ $v->stripe_url }}" target="_blank" rel="noopener" class="small">Stripe <i class="ph ph-arrow-square-out"></i></a>
                    @endif
                </div>
            </div>
        </div>
    @empty
        <div class="text-muted small">Sem pagamentos registados na loja.</div>
    @endforelse

    @if ($historico->isNotEmpty())
        <div class="epd-section-title">Histórico</div>
        <ul class="epd-history">
            @foreach ($historico as $h)
                <li>
                    <div class="d-flex justify-content-between gap-2">
                        <span class="fw-semibold">{{ $h->titulo }}</span>
                        <small class="text-muted text-nowrap">{{ $dt($h->data) }}</small>
                    </div>
                    @if ($h->quem)
                        <small class="text-muted d-block">{{ $h->quem }}</small>
                    @endif
                    @foreach ($h->linhas as $linha)
                        <small class="d-block">{{ $linha }}</small>
                    @endforeach
                </li>
            @endforeach
        </ul>
    @endif
</div>

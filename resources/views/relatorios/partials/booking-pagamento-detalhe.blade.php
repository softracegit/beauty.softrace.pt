{{-- Conteúdo do painel lateral de um pagamento (Relatórios → Pagamentos Stripe): booking ou Agenda --}}
@php
    $r = $row;
    $b = $r->booking;
    $eur = fn ($v) => number_format((float) $v, 2, ',', ' ').' €';
    $dt = fn ($d, string $f = 'd/m/Y H:i') => $d ? \App\Support\DateTimeDisplay::formatInstant($d, $displayStoreId, $f) : '—';
    $estadoBadge = [
        'pago' => 'bg-success-subtle text-success',
        'falhado' => 'bg-danger-subtle text-danger',
        'incompleto' => 'bg-secondary-subtle text-secondary',
        'atencao' => 'bg-warning-subtle text-warning',
    ];
    $tentativaLabel = [
        \App\Models\Payment::STATUS_SUCCEEDED => ['Paga', 'text-success'],
        \App\Models\Payment::STATUS_FAILED => ['Falhou', 'text-danger'],
        \App\Models\Payment::STATUS_CANCELED => ['Cancelada', 'text-secondary'],
        \App\Models\Payment::STATUS_PENDING => ['Não concluída', 'text-secondary'],
    ];
    $eventoEstado = match ($r->event?->status) {
        \App\Models\CalendarEvent::STATUS_COMPLETO => 'Concluída',
        \App\Models\CalendarEvent::STATUS_FALTOU => 'A cliente faltou',
        \App\Models\CalendarEvent::STATUS_CANCELADO => 'Cancelada',
        \App\Models\CalendarEvent::STATUS_ANULADO => 'Anulada',
        null => null,
        default => $r->event->start_at && $r->event->start_at->isFuture() ? 'Por acontecer' : 'Por concluir',
    };
    $sale = $r->sale;
    $isDraft = $sale && $sale->invoice_status === \App\Models\Sale::INVOICE_STATUS_RASCUNHO;
    $pdfUrl = $sale ? (! $isDraft && $sale->vendus_document_id ? route('sales.vendus.pdf', $sale) : route('sales.pdf', $sale)) : null;
@endphp

<div class="bpd">
    <div class="bpd-head">
        <div>
            <div class="bpd-amount">{{ $eur($r->valor) }}</div>
            <div class="bpd-muted">{{ $r->tipo_label }} · {{ $r->origem_label }} · {{ $dt($r->created_at) }}</div>
        </div>
        <span class="badge {{ $estadoBadge[$r->estado] ?? 'bg-secondary-subtle text-secondary' }}">{{ $r->estado_label }}</span>
    </div>
    @if ($r->estado_nota)
        <div class="bpd-note">{{ $r->estado_nota }}</div>
    @endif
    @if ($r->estado === 'atencao')
        <form method="POST" action="{{ route('relatorios.booking-pagamentos.resolver', ['booking' => $b->id]) }}" class="mt-2"
            onsubmit="return confirm('Marcar como resolvido? Confirme que criou a marcação na Agenda ou devolveu o valor à cliente.');">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-secondary">Marcar como resolvido</button>
        </form>
    @endif

    <h6 class="bpd-h">Cliente</h6>
    @if ($r->client)
        <div class="bpd-row"><span>Nome</span><a href="{{ route('clientes.show', $r->client) }}">{{ $r->client->name }}</a></div>
        @if ($r->client->phone)
            <div class="bpd-row"><span>Telemóvel</span><span>{{ \App\Support\PhoneDisplay::formatInternational($r->client->phone) ?? $r->client->phone }}</span></div>
        @endif
        <div class="bpd-row"><span>Pré-pagamento</span>
            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" data-faltas-historico-url="{{ route('clientes.faltas-historico', $r->client) }}" data-client-name="{{ $r->client->name }}">Situação no booking</button>
        </div>
    @else
        <div class="bpd-muted">—</div>
    @endif

    <h6 class="bpd-h">Marcação</h6>
    @if ($r->event)
        <div class="bpd-row"><span>Data</span><span>{{ $dt($r->event->start_at) }}</span></div>
        @if ($r->servicos !== '')
            <div class="bpd-row"><span>Serviços</span><span class="text-end">{{ $r->servicos }}</span></div>
        @endif
        @if ($loja)
            <div class="bpd-row"><span>Loja</span><span>{{ $loja }}</span></div>
        @endif
        <div class="bpd-row"><span>Estado</span><span>{{ $eventoEstado }}</span></div>
        <a class="btn btn-sm btn-light mt-2" href="{{ route('agenda.index', ['event' => $r->event->id]) }}"><i class="ph ph-calendar-blank me-1"></i>Abrir na Agenda</a>
    @else
        <div class="bpd-muted">Ainda sem marcação.</div>
    @endif

    <h6 class="bpd-h">Pagamento</h6>
    <div class="bpd-row"><span>{{ $r->tipo === 'caixa' ? 'Total da venda' : 'Total da marcação' }}</span><span>{{ $eur($r->total) }}</span></div>
    <div class="bpd-row"><span>{{ $r->origem === 'agenda' ? ($r->tipo === 'caixa' ? 'Pago na caixa' : 'Pago na receção') : 'Pago no booking' }}</span><strong>{{ $eur($r->valor) }}</strong></div>
    @if ($r->carteira > 0)
        <div class="bpd-row"><span>· com créditos</span><span>{{ $eur($r->carteira) }}</span></div>
        <div class="bpd-row"><span>· no Stripe</span><span>{{ $eur($r->stripe_valor) }}</span></div>
    @endif
    <div class="bpd-row"><span>Método</span><span>{{ $r->metodo }}</span></div>
    @if ($r->staff)
        <div class="bpd-row"><span>Cobrado por</span><span>{{ $r->staff }}</span></div>
    @endif
    <div class="bpd-row"><span>Comissão Stripe</span>
        <span>
            @if ($r->comissao !== null)
                − {{ $eur($r->comissao) }} · líquido {{ $eur($r->liquido ?? 0) }}
            @elseif ($r->comissao_pendente)
                por obter
            @elseif ($r->comissao_falhou)
                não obtida
            @else
                —
            @endif
        </span>
    </div>
    @if ($r->tipo === 'pre' && $r->estado === 'pago')
        <div class="bpd-row"><span>Falta pagar na loja</span><span>{{ $eur(max(0, $r->total - $r->valor)) }}</span></div>
    @endif

    @if ($tentativas->isNotEmpty())
        <h6 class="bpd-h">Tentativas no Stripe</h6>
        <ol class="bpd-attempts">
            @foreach ($tentativas as $p)
                @php [$tl, $tc] = $tentativaLabel[$p->status] ?? [$p->status, 'text-secondary']; @endphp
                <li>
                    <span class="bpd-muted">{{ $dt($p->created_at) }}</span>
                    <span class="{{ $tc }} fw-semibold">{{ $tl }}</span>
                    <span>{{ $eur($p->amount) }}</span>
                    @if ($p->failure_message && $p->failure_message !== 'payment_failed')
                        <div class="bpd-muted">{{ $p->failure_message }}</div>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif

    <h6 class="bpd-h">Fatura</h6>
    @if ($sale)
        <div class="bpd-row"><span>Número</span><span>{{ $sale->numero_fatura ?: '—' }}</span></div>
        @if ($sale->status === \App\Models\Sale::STATUS_ANULADO)
            <div class="bpd-row"><span>Estado</span><span class="text-danger">Anulada</span></div>
        @elseif ($isDraft)
            <div class="bpd-row"><span>Estado</span><span class="text-warning">Rascunho</span></div>
        @endif
        <a class="btn btn-sm btn-light mt-2" href="{{ $pdfUrl }}" target="_blank" rel="noopener"><i class="ph ph-file-pdf me-1"></i>Ver PDF</a>
    @else
        <div class="bpd-muted">Sem fatura.</div>
    @endif

    @if ($r->stripe_url)
        <div class="mt-4">
            <a class="btn btn-sm btn-outline-primary" href="{{ $r->stripe_url }}" target="_blank" rel="noopener noreferrer"><i class="ph ph-arrow-square-out me-1"></i>Abrir no Stripe</a>
            <div class="bpd-muted mt-1 bp-pi">{{ $r->payment_intent }}</div>
        </div>
    @endif
</div>

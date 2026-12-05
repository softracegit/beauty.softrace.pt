{{-- Linhas de "Clientes a recuperar" com ações de contacto (ver retencao-script). Vars: $rows, $lista --}}
@php
    $channels = \App\Models\ClientContact::channels();
    $dias = fn (int $n) => $n === 1 ? '1 dia' : $n.' dias';
@endphp
<ul class="dd-list rt-list">
    @foreach ($rows as $r)
        <li class="dd-row rt-row" data-rt-row
            data-rt-url="{{ route('dashboard.clientes.contacto', $r->client_id) }}"
            data-rt-reason="{{ $lista }}">
            <div class="dd-main">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="{{ route('clientes.show', $r->client_id) }}" class="dd-name">{{ $r->client->name }}</a>
                    @if ($lista === 'sem_proxima' && $r->em_risco)
                        <span class="dd-status dd-status--danger">Em risco</span>
                    @endif
                </div>
                <div class="dd-meta">
                    Última visita {{ $r->last_at->format('d/m/Y') }} · <strong>há {{ $dias($r->days_since) }}</strong>
                    @if ($r->last_service && $r->last_service !== '—') · {{ $r->last_service }} @endif
                </div>
                <div class="dd-meta">
                    @if ($r->median)
                        Costuma vir de {{ $r->median }} em {{ $r->median }} dias · {{ $r->visits }} visitas
                    @else
                        {{ $r->visits }} {{ $r->visits === 1 ? 'visita' : 'visitas' }}
                    @endif
                    @if ($r->last_user) · {{ $r->last_user }} @endif
                </div>
                @if ($r->last_contact)
                    <div class="dd-meta rt-last-contact">
                        <i class="ph ph-check-circle"></i>
                        Contactado a {{ $r->last_contact->contacted_at->copy()->setTimezone($r->last_at->getTimezone())->format('d/m/Y') }} ({{ $channels[$r->last_contact->channel] ?? $r->last_contact->channel }})@if ($r->last_contact->note) — {{ \Illuminate\Support\Str::limit($r->last_contact->note, 60) }}@endif
                    </div>
                @endif
                @if (! $r->phone_label)
                    <div class="dd-meta text-warning">Sem telefone na ficha</div>
                @endif
            </div>
            <div class="rt-actions">
                @if ($r->tel_href)
                    <a href="{{ $r->tel_href }}" class="rt-btn" data-rt-channel="telefone" title="Ligar {{ $r->phone_label }}" aria-label="Ligar"><i class="ph ph-phone"></i></a>
                @endif
                @if ($r->whatsapp_url)
                    <a href="{{ $r->whatsapp_url }}" target="_blank" rel="noopener" class="rt-btn rt-btn--wa" data-rt-channel="whatsapp" title="WhatsApp (mensagem já escrita)" aria-label="WhatsApp"><i class="ph ph-whatsapp-logo"></i></a>
                @endif
                <button type="button" class="rt-btn rt-btn--done" data-rt-contacted title="Marcar como contactado" aria-label="Marcar como contactado"><i class="ph ph-check"></i></button>
            </div>
        </li>
    @endforeach
</ul>

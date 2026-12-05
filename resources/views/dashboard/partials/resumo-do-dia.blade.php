{{-- "Resumo do dia" (página inicial da técnica e da receção). Vars: $proximasMarcacoesHoje, $storeScope --}}
<div class="card">
    <div class="card-header">
        <h5 class="card-title">Resumo do dia</h5>
        <div class="card-actions">
            <span class="text-muted small">Próximas marcações por realizar</span>
        </div>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table dash-table mb-0">
                <thead>
                    <tr>
                        <th>Hora</th>
                        @if($storeScope ?? false)
                        <th>Prestador</th>
                        @endif
                        <th>Cliente</th>
                        <th>Serviço</th>
                        <th>Estado</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($proximasMarcacoesHoje as $ev)
                        @php
                            $statusLabels = \App\Models\CalendarEvent::statuses();
                        @endphp
                        <tr>
                            <td>
                                <span class="fw-medium">{{ \App\Support\DateTimeDisplay::marcacao($ev->start_at, $ev->store_id, 'H:i') }}</span>
                                @if($ev->end_at)
                                    <span class="text-muted small">– {{ \App\Support\DateTimeDisplay::marcacao($ev->end_at, $ev->store_id, 'H:i') }}</span>
                                @endif
                            </td>
                            @if($storeScope ?? false)
                            <td>{{ $ev->user?->agent?->name ?? $ev->user?->name ?? '—' }}</td>
                            @endif
                            <td>{{ $ev->client?->name ?? '—' }}</td>
                            <td>{{ $ev->eventServices->map(fn ($s) => \App\Models\CalendarEventService::formatLineLabel($s->name, $s->pivot->option_name ?? null, $s->category?->name))->filter()->join(', ') ?: '—' }}</td>
                            <td>
                                <span class="badge bg-light text-dark border">
                                    {{ $statusLabels[$ev->status] ?? $ev->status }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ ($storeScope ?? false) ? 5 : 4 }}" class="text-center text-muted py-4">Sem marcações por realizar hoje.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

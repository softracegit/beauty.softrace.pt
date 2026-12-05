<?php

namespace App\Support;

use App\Models\CalendarEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MarcacoesReportEstadoFilter
{
    public const TUDO = 'tudo';

    public const ATIVAS = 'ativas';

    public const NAO_REALIZADAS = 'nao_realizadas';

    public const TEMPO_PESSOAL = 'tempo_pessoal';

    /** Todas as marcações exceto anuladas (inclui faltas e canceladas) — "Total marcações" do Resumo. */
    public const SEM_ANULADAS = 'marcacoes';

    /** Marcações válidas: realizadas / por realizar + faltas (sem canceladas nem anuladas) — dashboard Marcações. */
    public const VALIDAS = 'validas';

    public static function default(): string
    {
        return self::ATIVAS;
    }

    public static function resolve(?string $value): string
    {
        if ($value === null || $value === '') {
            return self::default();
        }

        if (self::isValid($value)) {
            return $value;
        }

        return self::default();
    }

    public static function isValid(string $value): bool
    {
        return in_array($value, self::allValues(), true);
    }

    /** @return list<string> */
    public static function allValues(): array
    {
        return array_merge(
            [self::TUDO, self::ATIVAS, self::NAO_REALIZADAS, self::TEMPO_PESSOAL, self::SEM_ANULADAS, self::VALIDAS],
            array_keys(self::ativasIndividualOptions()),
            array_keys(self::naoRealizadasIndividualOptions()),
        );
    }

    /** @return list<string> */
    public static function ativasStatuses(): array
    {
        return [
            CalendarEvent::STATUS_AGENDADO,
            CalendarEvent::STATUS_NOTIFICADO,
            CalendarEvent::STATUS_CONFIRMADO,
            CalendarEvent::STATUS_CHEGOU,
            CalendarEvent::STATUS_INICIADO,
            CalendarEvent::STATUS_TERMINADO,
            CalendarEvent::STATUS_COMPLETO,
        ];
    }

    /** @return list<string> */
    public static function naoRealizadasStatuses(): array
    {
        return [
            CalendarEvent::STATUS_CANCELADO,
            CalendarEvent::STATUS_FALTOU,
            CalendarEvent::STATUS_ANULADO,
        ];
    }

    /** @return array<string, string> */
    public static function ativasIndividualOptions(): array
    {
        return [
            CalendarEvent::STATUS_AGENDADO => 'Agendado',
            CalendarEvent::STATUS_CONFIRMADO => 'Confirmado',
            CalendarEvent::STATUS_CHEGOU => 'Chegou',
            CalendarEvent::STATUS_INICIADO => 'Iniciado',
            CalendarEvent::STATUS_COMPLETO => 'Pago',
        ];
    }

    /** @return array<string, string> */
    public static function naoRealizadasIndividualOptions(): array
    {
        return [
            CalendarEvent::STATUS_CANCELADO => 'Cancelado',
            CalendarEvent::STATUS_FALTOU => 'Faltou',
        ];
    }

    public static function label(string $filter): string
    {
        return match ($filter) {
            self::TUDO => 'Ver tudo',
            self::ATIVAS => 'Marcações realizadas / por realizar',
            self::NAO_REALIZADAS => 'Marcações não realizadas',
            self::TEMPO_PESSOAL => 'Tempos pessoais',
            self::SEM_ANULADAS => 'Todas as marcações (sem anuladas)',
            self::VALIDAS => 'Marcações com faltas (sem canceladas)',
            default => CalendarEvent::statuses()[$filter] ?? $filter,
        };
    }

    public static function eventRowStatusLabel(CalendarEvent $event): string
    {
        if ($event->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL) {
            return 'Tempo pessoal';
        }

        return CalendarEvent::statuses()[$event->status] ?? (string) $event->status;
    }

    /** Cancelado ou Faltou — estados em que se mostra a data de cancelamento/falta. */
    public static function eventShowsCancellationDate(CalendarEvent $event): bool
    {
        return ($event->event_type ?? '') === CalendarEvent::TYPE_MARCACAO
            && in_array($event->status ?? '', [
                CalendarEvent::STATUS_CANCELADO,
                CalendarEvent::STATUS_FALTOU,
            ], true);
    }

    /**
     * Data/hora de cancelamento ou falta (fuso da loja), ou null se não aplicável / sem data.
     */
    public static function eventRowCancellationDateLabel(CalendarEvent $event): ?string
    {
        if (! self::eventShowsCancellationDate($event)) {
            return null;
        }

        $raw = $event->cancellation_evaluated_at ?? $event->updated_at;
        if ($raw === null) {
            return null;
        }

        $formatted = DateTimeDisplay::formatInstant($raw, $event->store_id, 'd/m/Y H:i');

        return $formatted !== '' ? $formatted : null;
    }

    public static function eventRowServicesLabel(CalendarEvent $event): string
    {
        if ($event->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL) {
            $name = trim((string) ($event->personalTimeType?->name ?? ''));

            return $name !== '' ? $name : (trim((string) ($event->title ?? '')) ?: '—');
        }

        return $event->eventServiceItems
            ->map(fn ($es) => $es->lineLabel())
            ->filter()
            ->implode(', ') ?: '—';
    }

    public static function eventRowCategoriasLabel(CalendarEvent $event): string
    {
        if ($event->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL) {
            return '';
        }

        $names = $event->eventServiceItems
            ->map(fn ($es) => trim((string) ($es->service?->category?->name ?? '')))
            ->filter(fn (string $name): bool => $name !== '')
            ->unique()
            ->values();

        return $names->isNotEmpty() ? $names->implode(', ') : '';
    }

    public static function eventRowOrigemLabel(CalendarEvent $event): string
    {
        if ($event->event_type !== CalendarEvent::TYPE_MARCACAO) {
            return '—';
        }

        return $event->marcacaoSourceLabel() ?? '—';
    }

    public static function eventRowServicoExportCell(CalendarEvent $event): string
    {
        $nomes = self::eventRowServicesLabel($event);
        $categoria = self::eventRowCategoriasLabel($event);

        if ($categoria !== '') {
            return $categoria."\n".$nomes;
        }

        return $nomes;
    }

    public static function eventRowDataExportCell(CalendarEvent $event): string
    {
        $local = DateTimeDisplay::inBusiness($event->start_at, $event->store_id);
        if ($local === null) {
            return '—';
        }

        return $local->format('d/m/Y')."\n".$local->format('H:i');
    }

    /**
     * @param  Collection<int, CalendarEvent>  $events
     * @return array{preco_total: float, servicos_count: int, marcacoes_count: int}
     */
    public static function totaisFromEvents(Collection $events): array
    {
        $preco = 0.0;
        $count = 0;
        $marcacoes = 0;
        foreach ($events as $ev) {
            if (($ev->event_type ?? '') === CalendarEvent::TYPE_MARCACAO) {
                $marcacoes++;
            }
            foreach ($ev->eventServiceItems as $es) {
                $count++;
                $preco += (float) $es->price + $es->extras->sum(fn ($x) => (float) $x->price);
            }
        }

        return [
            'preco_total' => $preco,
            'servicos_count' => $count,
            'marcacoes_count' => $marcacoes,
        ];
    }

    /** Rodapé dos totais: "1 marcação" / "N marcações". */
    public static function marcacoesCountLabel(int $count): string
    {
        return $count.' '.($count === 1 ? 'marcação' : 'marcações');
    }

    /**
     * @param  Builder<CalendarEvent>  $query
     * @return Builder<CalendarEvent>
     */
    public static function apply(Builder $query, string $filter): Builder
    {
        return match ($filter) {
            self::TUDO => $query->whereIn('event_type', [
                CalendarEvent::TYPE_MARCACAO,
                CalendarEvent::TYPE_TEMPO_PESSOAL,
            ]),
            self::TEMPO_PESSOAL => $query->where('event_type', CalendarEvent::TYPE_TEMPO_PESSOAL),
            self::ATIVAS => $query
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->whereIn('status', self::ativasStatuses()),
            self::NAO_REALIZADAS => $query
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->whereIn('status', self::naoRealizadasStatuses()),
            self::SEM_ANULADAS => $query
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', CalendarEvent::STATUS_ANULADO)),
            self::VALIDAS => $query
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO])),
            default => $query
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->where('status', $filter),
        };
    }
}

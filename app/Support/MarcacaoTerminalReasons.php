<?php

namespace App\Support;

use App\Models\CalendarEvent;
use Illuminate\Support\Str;

/**
 * Motivos para registar falta ou cancelamento na agenda.
 * São geridos nas Definições (`TerminalReason`, por organização); as listas abaixo são os predefinidos de uma
 * organização nova e servem quando não há organização (testes unitários). «Outra razão» é sempre a última e pede texto.
 */
final class MarcacaoTerminalReasons
{
    public const OUTRA = 'outra';

    /** @var list<string> Predefinidos. */
    public const FALTOU = [
        'O cliente não forneceu razão',
        'O cliente esqueceu-se',
        'O cliente teve um imprevisto pessoal',
        'Cliente não disponível',
        'Outra razão',
    ];

    /** @var list<string> Predefinidos. */
    public const CANCELADO = [
        'Marcação inserida por engano',
        'Marcação inserida para testes',
        'Marcação duplicada',
        'Cliente pediu para cancelar',
        'Outra razão',
    ];

    /**
     * Predefinidos que são acertos da agenda (correções): nunca contam como falta e ficam à parte nos dashboards.
     *
     * @var list<string>
     */
    public const CORRECOES = [
        'Marcação inserida por engano',
        'Marcação inserida para testes',
        'Marcação duplicada',
    ];

    public const CLIENTE_PEDIU = 'Cliente pediu para cancelar';

    /**
     * Textos gravados pelo booking / SMS quando a cliente cancela sem escrever o motivo (lang/<locale>/booking.php).
     * Lista fixa: se um texto mudar, juntar o novo e manter o antigo, que continua na BD.
     *
     * @var list<string>
     */
    public const ONLINE_SEM_MOTIVO = [
        'Cancelado pelo cliente via link SMS.',
        'Cancelado pelo cliente na área reservada.',
        'Cancelled by the customer via SMS link.',
        'Cancelled by the customer in the account area.',
        'Cancelada por el cliente mediante enlace SMS.',
        'Cancelada por el cliente en el área de cuenta.',
    ];

    /** Texto posto pela importação quando não havia motivo. */
    private const IMPORT_SEM_MOTIVO = 'Importado Zappy';

    public const MOTIVO_VAZIO = 'sem_motivo';

    public const MOTIVO_ONLINE = 'online_sem_motivo';

    public const MOTIVO_OUTROS = 'outros';

    /**
     * Agrupa o motivo gravado para as tabelas dos dashboards. Só lê: a BD não muda.
     * Motivo das Definições (pelo id ou pelo texto) → esse motivo, com o nome atual; vazio / importado → sem motivo;
     * texto automático do booking → online; resto (escrito pela equipa ou pela cliente) → outros.
     *
     * @return array{key: string, label: string, correction: bool}
     */
    public static function motivo(string $status, ?string $reason, ?int $reasonId = null, ?TerminalReasonCatalog $catalog = null): array
    {
        $text = TerminalReasonCatalog::normalize($reason);
        $found = $catalog?->resolve($status, $reasonId, $reason);
        if ($found !== null) {
            return ['key' => 'm'.$found->id, 'label' => $found->name, 'correction' => (bool) $found->is_correction];
        }
        if ($text === '' || $text === TerminalReasonCatalog::normalize(self::IMPORT_SEM_MOTIVO)) {
            return ['key' => self::MOTIVO_VAZIO, 'label' => 'Sem motivo registado', 'correction' => false];
        }
        if ($catalog === null) {
            foreach (self::defaults($status) as $preset) {
                if ($text === TerminalReasonCatalog::normalize($preset)) {
                    return ['key' => Str::slug($preset, '_'), 'label' => $preset, 'correction' => in_array($preset, self::CORRECOES, true)];
                }
            }
        }
        if (self::isOnlineSemMotivo($reason)) {
            return ['key' => self::MOTIVO_ONLINE, 'label' => 'Cancelado online, sem motivo', 'correction' => false];
        }

        return ['key' => self::MOTIVO_OUTROS, 'label' => 'Outros motivos', 'correction' => false];
    }

    public const CANAL_BOOKING = 'booking';

    public const CANAL_AGENDA = 'agenda';

    public const CANAL_SEM_REGISTO = 'sem_registo';

    /** @var array<string, string> */
    public const CANAIS = [
        self::CANAL_BOOKING => 'Booking',
        self::CANAL_AGENDA => 'Agenda',
        self::CANAL_SEM_REGISTO => 'Sem registo',
    ];

    /**
     * Onde foi feito um cancelamento: o canal gravado (`cancellation_channel`); nas antigas, só quando não há dúvida
     * (texto automático do booking → booking; motivo das Definições ou «loja» → agenda). Texto livre antigo: sem registo.
     */
    public static function canalCancelamento(?string $channel, ?string $cancelledBy, ?string $reason, ?int $reasonId = null, ?TerminalReasonCatalog $catalog = null): string
    {
        return match (true) {
            in_array($channel, [CalendarEvent::CANCEL_CHANNEL_CONTA, CalendarEvent::CANCEL_CHANNEL_SMS], true) => self::CANAL_BOOKING,
            $channel === CalendarEvent::CANCEL_CHANNEL_AGENDA => self::CANAL_AGENDA,
            self::isOnlineSemMotivo($reason) => self::CANAL_BOOKING,
            $cancelledBy === CalendarEvent::CANCELLED_BY_STORE,
            $catalog?->resolve(CalendarEvent::STATUS_CANCELADO, $reasonId, $reason) !== null => self::CANAL_AGENDA,
            default => self::CANAL_SEM_REGISTO,
        };
    }

    /**
     * Linha da tabela de cancelamentos: canal e motivo dentro do canal. Booking: o texto é da cliente, por isso não
     * se agrupa (motivo escrito / sem motivo). Agenda: os motivos das Definições, «Outra razão» e sem motivo.
     *
     * @return array{canal: string, key: string, label: string}
     */
    public static function linhaCancelamento(?string $channel, ?string $cancelledBy, ?string $reason, ?int $reasonId = null, ?TerminalReasonCatalog $catalog = null): array
    {
        $canal = self::canalCancelamento($channel, $cancelledBy, $reason, $reasonId, $catalog);
        if ($canal === self::CANAL_BOOKING) {
            return TerminalReasonCatalog::normalize($reason) === '' || self::isOnlineSemMotivo($reason)
                ? ['canal' => $canal, 'key' => 'sem_motivo', 'label' => 'Sem motivo (antigas)']
                : ['canal' => $canal, 'key' => 'escrito', 'label' => 'Motivo escrito pela cliente'];
        }
        if ($canal === self::CANAL_SEM_REGISTO) {
            return ['canal' => $canal, 'key' => self::CANAL_SEM_REGISTO, 'label' => 'Sem registo'];
        }
        $motivo = self::motivo(CalendarEvent::STATUS_CANCELADO, $reason, $reasonId, $catalog);
        if ($motivo['key'] === self::MOTIVO_OUTROS) {
            $motivo['label'] = 'Outra razão';
        }

        return ['canal' => $canal, 'key' => $motivo['key'], 'label' => $motivo['label']];
    }

    public static function isCorrecao(?string $reason, ?int $reasonId = null, ?TerminalReasonCatalog $catalog = null): bool
    {
        return self::motivo(CalendarEvent::STATUS_CANCELADO, $reason, $reasonId, $catalog)['correction'];
    }

    /**
     * Quem cancelou: o valor gravado; nas antigas (sem valor) só quando o motivo não deixa dúvidas. Null = sem registo.
     */
    public static function quemCancelou(?string $cancelledBy, ?string $reason): ?string
    {
        if (in_array($cancelledBy, [CalendarEvent::CANCELLED_BY_CLIENT, CalendarEvent::CANCELLED_BY_STORE], true)) {
            return $cancelledBy;
        }

        return self::isOnlineSemMotivo($reason) || TerminalReasonCatalog::normalize($reason) === TerminalReasonCatalog::normalize(self::CLIENTE_PEDIU)
            ? CalendarEvent::CANCELLED_BY_CLIENT
            : null;
    }

    private static function isOnlineSemMotivo(?string $reason): bool
    {
        return in_array(TerminalReasonCatalog::normalize($reason), array_map(TerminalReasonCatalog::normalize(...), self::ONLINE_SEM_MOTIVO), true);
    }

    /** @return list<string> Predefinidos, com «Outra razão». */
    private static function defaults(string $status): array
    {
        return match ($status) {
            CalendarEvent::STATUS_FALTOU => self::FALTOU,
            CalendarEvent::STATUS_CANCELADO => self::CANCELADO,
            default => [],
        };
    }

    /**
     * Nomes que a agenda mostra (ativos, por ordem, e «Outra razão» no fim). Sem organização: os predefinidos.
     *
     * @return list<string>
     */
    public static function forStatus(string $status, ?int $organizationId = null): array
    {
        if ($organizationId === null) {
            return self::defaults($status);
        }
        $names = TerminalReasonCatalog::forOrganization($organizationId)->active($status)->pluck('name')->all();

        return in_array($status, [CalendarEvent::STATUS_FALTOU, CalendarEvent::STATUS_CANCELADO], true)
            ? [...$names, 'Outra razão']
            : [];
    }

    /**
     * Opções para o modal da agenda: nome, se não conta como falta (cancelamento) e se é correção.
     *
     * @return array{faltou: list<array{label: string, waives: bool, correction: bool}>, cancelado: list<array{label: string, waives: bool, correction: bool}>}
     */
    public static function agendaOptions(int $organizationId): array
    {
        $catalog = TerminalReasonCatalog::forOrganization($organizationId);
        $out = [];
        foreach ([CalendarEvent::STATUS_FALTOU, CalendarEvent::STATUS_CANCELADO] as $status) {
            $out[$status] = $catalog->active($status)
                ->map(fn ($r) => ['label' => $r->name, 'waives' => $r->waivesIncident(), 'correction' => (bool) $r->is_correction])
                ->push(['label' => 'Outra razão', 'waives' => false, 'correction' => false])
                ->values()->all();
        }

        return $out;
    }

    public static function isPresetReason(string $status, string $reason, ?int $organizationId = null): bool
    {
        $reason = trim($reason);

        return $reason !== '' && in_array($reason, self::forStatus($status, $organizationId), true);
    }

    public static function isOutraReason(string $reason): bool
    {
        return trim($reason) === 'Outra razão';
    }

    /**
     * Valida o motivo escolhido na agenda (faltou ou cancelado). Com organização, só aceita os motivos ativos dela.
     *
     * @return array{reason: string, notes: ?string, reason_id: ?int, waives: bool, correction: bool}|null null = inválido
     */
    public static function resolveStoredReason(
        string $status,
        ?string $cancellationReason,
        ?string $outraText,
        ?string $notes,
        ?int $organizationId = null,
    ): ?array {
        $preset = trim((string) ($cancellationReason ?? ''));
        $outra = trim((string) ($outraText ?? ''));
        $notesTrim = trim((string) ($notes ?? ''));

        if ($preset === '' || ! self::isPresetReason($status, $preset, $organizationId)) {
            return null;
        }

        $out = ['reason' => $preset, 'notes' => $notesTrim !== '' ? $notesTrim : null, 'reason_id' => null, 'waives' => false, 'correction' => false];
        if (self::isOutraReason($preset)) {
            if ($outra === '') {
                return null;
            }

            return ['reason' => $outra] + $out;
        }
        if ($organizationId === null) {
            return $out;
        }
        $reason = TerminalReasonCatalog::forOrganization($organizationId)->active($status)->first(fn ($r) => $r->name === $preset);

        return ['reason_id' => (int) $reason->id, 'waives' => $reason->waivesIncident(), 'correction' => (bool) $reason->is_correction] + $out;
    }
}

<?php

namespace App\Support;

use App\Models\Agent;

/**
 * Por que link a cliente chegou ao booking: link geral (/booking/{loja}) ou link de uma técnica
 * (/booking/{loja}/{tecnica}). Conta o último link aberto.
 *
 * Fica na sessão (por loja) e é gravado na marcação em `booking_link` + `booking_link_agent_id`.
 * Com pré-pagamento vai no Booking (`request_payload.link_origin`): a marcação pode ser criada depois, sem a sessão.
 * Sem informação = null («Sem registo»), nunca «link geral».
 * Não confundir com a chave `booking.preset_agent_id.*`, que comanda o fluxo e se apaga a meio.
 */
final class BookingLinkOrigin
{
    public const GERAL = 'geral';

    public const TECNICA = 'tecnica';

    public const PAYLOAD_KEY = 'link_origin';

    public static function rememberGeral(int $storeId): void
    {
        session([self::sessionKey($storeId) => ['link' => self::GERAL, 'agent_id' => null]]);
    }

    public static function rememberTecnica(int $storeId, int $agentId): void
    {
        session([self::sessionKey($storeId) => ['link' => self::TECNICA, 'agent_id' => $agentId]]);
    }

    /** @return array{link: string, agent_id: ?int}|null */
    public static function fromSession(int $storeId): ?array
    {
        return self::normalize(session(self::sessionKey($storeId)));
    }

    /** @return array{link: string, agent_id: ?int}|null */
    public static function normalize(mixed $raw): ?array
    {
        $link = is_array($raw) ? ($raw['link'] ?? null) : null;
        if (! in_array($link, [self::GERAL, self::TECNICA], true)) {
            return null;
        }
        $agentId = $link === self::TECNICA ? (int) ($raw['agent_id'] ?? 0) : 0;

        return ['link' => $link, 'agent_id' => $agentId > 0 ? $agentId : null];
    }

    /**
     * Colunas a gravar na marcação. Se a técnica foi apagada entretanto, fica só o tipo de link
     * (uma marcação já paga nunca pode falhar por causa disto).
     *
     * @return array{booking_link: ?string, booking_link_agent_id: ?int}
     */
    public static function eventAttributes(mixed $raw): array
    {
        $origin = self::normalize($raw);
        $agentId = $origin['agent_id'] ?? null;
        if ($agentId !== null && ! Agent::query()->whereKey($agentId)->exists()) {
            $agentId = null;
        }

        return ['booking_link' => $origin['link'] ?? null, 'booking_link_agent_id' => $agentId];
    }

    private static function sessionKey(int $storeId): string
    {
        return 'booking.link_origin.'.$storeId;
    }
}

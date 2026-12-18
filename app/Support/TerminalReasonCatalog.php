<?php

namespace App\Support;

use App\Models\Store;
use App\Models\TerminalReason;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Motivos de uma ou mais organizações, lidos uma vez (por pedido ou por dashboard). Inclui os desativados:
 * as marcações antigas continuam a mostrar o seu motivo.
 */
final class TerminalReasonCatalog
{
    /** @param  Collection<int, TerminalReason>  $reasons */
    private function __construct(private readonly Collection $reasons) {}

    public static function forOrganization(?int $organizationId): self
    {
        $organizationId = (int) $organizationId;
        TerminalReason::ensureDefaultsForOrganization($organizationId);

        return new self(TerminalReason::query()->where('organization_id', $organizationId)
            ->orderBy('sort_order')->orderBy('id')->get()->keyBy('id'));
    }

    /** @param  list<int>  $storeIds */
    public static function forStores(array $storeIds): self
    {
        $orgIds = Store::query()->whereIn('id', $storeIds === [] ? [0] : $storeIds)->distinct()->pluck('organization_id')->filter()->all();
        foreach ($orgIds as $orgId) {
            TerminalReason::ensureDefaultsForOrganization((int) $orgId);
        }

        return new self(TerminalReason::query()->whereIn('organization_id', $orgIds ?: [0])
            ->orderBy('sort_order')->orderBy('id')->get()->keyBy('id'));
    }

    public function find(?int $id): ?TerminalReason
    {
        return $id ? $this->reasons->get($id) : null;
    }

    /** Pelo texto gravado (marcações sem `terminal_reason_id`). */
    public function matchText(string $status, ?string $text): ?TerminalReason
    {
        $needle = self::normalize($text);
        if ($needle === '') {
            return null;
        }

        return $this->reasons->first(fn (TerminalReason $r) => $r->status === $status && self::normalize($r->name) === $needle);
    }

    /** O motivo da marcação: pelo id; sem id, pelo texto. */
    public function resolve(string $status, ?int $id, ?string $text): ?TerminalReason
    {
        $reason = $this->find($id);

        return $reason !== null && $reason->status === $status ? $reason : $this->matchText($status, $text);
    }

    /** @return Collection<int, TerminalReason> */
    public function active(string $status): Collection
    {
        return $this->reasons->filter(fn (TerminalReason $r) => $r->status === $status && $r->is_active)->values();
    }

    /** Sem diferenças de maiúsculas, espaços a mais nem ponto final. */
    public static function normalize(?string $text): string
    {
        return rtrim(mb_strtolower(Str::squish((string) $text), 'UTF-8'), '. ');
    }
}

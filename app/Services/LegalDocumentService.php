<?php

namespace App\Services;

use App\Models\LegalDocument;
use App\Models\Store;
use App\Support\BookingPublicUrl;
use Illuminate\Support\Facades\DB;

/**
 * Rascunho e publicação dos textos legais por organização, e qual o texto em vigor para uma loja.
 */
class LegalDocumentService
{
    public function saveDraft(int $organizationId, string $type, string $content, ?int $userId): LegalDocument
    {
        $draft = LegalDocument::draft($organizationId, $type) ?? new LegalDocument([
            'organization_id' => $organizationId,
            'type' => $type,
        ]);
        $draft->content = $content;
        $draft->created_by_user_id = $userId;
        $draft->save();

        return $draft;
    }

    /**
     * Publica uma versão nova (imutável) com o conteúdo dado e apaga o rascunho.
     */
    public function publish(int $organizationId, string $type, string $content, ?int $userId): LegalDocument
    {
        return DB::transaction(function () use ($organizationId, $type, $content, $userId): LegalDocument {
            $last = (int) LegalDocument::query()
                ->where('organization_id', $organizationId)
                ->where('type', $type)
                ->lockForUpdate()
                ->max('version');

            $doc = LegalDocument::query()->create([
                'organization_id' => $organizationId,
                'type' => $type,
                'version' => $last + 1,
                'content' => $content,
                'published_at' => now(),
                'created_by_user_id' => $userId,
            ]);

            LegalDocument::query()
                ->where('organization_id', $organizationId)
                ->where('type', $type)
                ->whereNull('published_at')
                ->delete();

            return $doc;
        });
    }

    /**
     * Loja a que pertence uma página legal pública: `?loja=<slug>` ou o domínio próprio do booking.
     */
    public function storeForPublicRequest(?string $storeSlug, string $host): ?Store
    {
        $storeSlug = trim((string) $storeSlug);
        if ($storeSlug !== '') {
            $store = Store::query()->where('slug', $storeSlug)->first();
            if ($store) {
                return $store;
            }
        }

        $host = BookingPublicUrl::normalizeHost($host);
        if ($host === '' || ! in_array($host, BookingPublicUrl::hosts(), true)) {
            return null;
        }

        return Store::query()
            ->whereNotNull('booking_domain')
            ->get(['id', 'slug', 'organization_id', 'booking_domain'])
            ->first(fn (Store $s) => BookingPublicUrl::normalizeHost((string) $s->booking_domain) === $host);
    }

    /**
     * Versões em vigor de Termos e Privacidade para a loja (null quando a organização ainda não publicou).
     *
     * @return array{terms: ?LegalDocument, privacy: ?LegalDocument}
     */
    public function currentForStore(?int $storeId): array
    {
        $orgId = $storeId ? (int) Store::query()->whereKey($storeId)->value('organization_id') : 0;
        if ($orgId <= 0) {
            return ['terms' => null, 'privacy' => null];
        }

        return [
            'terms' => LegalDocument::current($orgId, LegalDocument::TYPE_TERMS),
            'privacy' => LegalDocument::current($orgId, LegalDocument::TYPE_PRIVACY),
        ];
    }

    /**
     * Atributos de aceitação para gravar na marcação ou no Booking (versões em vigor nesse momento).
     *
     * @return array{legal_accepted_at: \Illuminate\Support\Carbon, legal_accepted_ip: ?string, legal_terms_document_id: ?int, legal_privacy_document_id: ?int}
     */
    public function acceptanceAttributes(?int $storeId, ?string $ip): array
    {
        $docs = $this->currentForStore($storeId);

        return [
            'legal_accepted_at' => now(),
            'legal_accepted_ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
            'legal_terms_document_id' => $docs['terms']?->id,
            'legal_privacy_document_id' => $docs['privacy']?->id,
        ];
    }

    /**
     * Copia a aceitação registada (ex.: no Booking antes do pagamento) para a marcação.
     *
     * @param  array<string, mixed>  $source
     */
    public static function copyAcceptance(array $source): array
    {
        return [
            'legal_accepted_at' => $source['legal_accepted_at'] ?? null,
            'legal_accepted_ip' => $source['legal_accepted_ip'] ?? null,
            'legal_terms_document_id' => $source['legal_terms_document_id'] ?? null,
            'legal_privacy_document_id' => $source['legal_privacy_document_id'] ?? null,
        ];
    }
}

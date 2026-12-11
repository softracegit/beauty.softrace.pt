<?php

namespace App\Http\Controllers;

use App\Models\LegalDocument;
use App\Models\Store;
use App\Services\LegalDocumentService;
use App\Support\CurrentStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * Páginas legais públicas. Com loja (`?loja=` ou domínio do booking) mostra o texto publicado pela
 * organização dessa loja; sem loja, ou se a organização ainda não publicou, mostra o texto genérico da plataforma.
 */
class LegalController extends Controller
{
    public function __construct(private LegalDocumentService $legalDocuments) {}

    public function terms(Request $request): View
    {
        return $this->show($request, LegalDocument::TYPE_TERMS, 'legal.terms');
    }

    public function privacy(Request $request): View
    {
        return $this->show($request, LegalDocument::TYPE_PRIVACY, 'legal.privacy');
    }

    public function cookies(Request $request): View
    {
        return $this->show($request, LegalDocument::TYPE_COOKIES, 'legal.cookies');
    }

    private function show(Request $request, string $type, string $genericView): View
    {
        $store = $this->legalDocuments->storeForPublicRequest($request->query('loja'), $request->getHost());
        $data = $this->legalViewData(LegalDocument::TYPE_LABELS[$type], $store);
        if ($store) {
            $this->useBookingContext($store);
            $data['legalLayout'] = 'legal.booking-layout';
        }

        $document = $store?->organization_id ? LegalDocument::current((int) $store->organization_id, $type) : null;
        if ($document) {
            return view('legal.document', $data + ['document' => $document]);
        }

        return view($genericView, $data);
    }

    /**
     * Mesmo contexto que o middleware do booking (loja actual e rotas com {store}), para a navbar e o rodapé.
     */
    private function useBookingContext(Store $store): void
    {
        app(CurrentStore::class)->set($store);
        URL::defaults(['store' => $store->slug]);
    }

    /**
     * @return array<string, mixed>
     */
    private function legalViewData(string $pageTitle, ?Store $store): array
    {
        $orgName = $store?->organizationOrNull()?->name;

        return [
            'pageTitle' => $pageTitle,
            'companyName' => (string) config('legal.company_name'),
            'companyNif' => trim((string) config('legal.company_nif')),
            'companyAddress' => trim((string) config('legal.company_address')),
            'contactEmail' => (string) config('legal.contact_email'),
            'privacyVersion' => (string) config('legal.privacy_version'),
            'legalStoreSlug' => $store?->slug,
            'legalBrandName' => $orgName ?: (string) config('legal.company_name'),
        ];
    }
}

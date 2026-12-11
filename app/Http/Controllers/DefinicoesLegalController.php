<?php

namespace App\Http\Controllers;

use App\Models\LegalDocument;
use App\Models\User;
use App\Services\LegalDocumentService;
use App\Services\StoreSettingsActivityLogger;
use App\Support\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Definições › Textos legais: Termos, Privacidade e Cookies da organização (Markdown, com versões).
 */
class DefinicoesLegalController extends Controller
{
    public function __construct(
        private readonly LegalDocumentService $legalDocuments,
        private readonly StoreSettingsActivityLogger $settingsActivityLogger,
    ) {}

    public function index(Request $request): View
    {
        $store = app(CurrentStore::class)->get();
        $orgId = (int) $store->organization_id;
        $type = (string) $request->query('tipo', LegalDocument::TYPE_TERMS);
        if (! LegalDocument::isValidType($type)) {
            $type = LegalDocument::TYPE_TERMS;
        }

        $current = LegalDocument::current($orgId, $type);
        $draft = LegalDocument::draft($orgId, $type);
        $versions = LegalDocument::query()
            ->where('organization_id', $orgId)
            ->where('type', $type)
            ->published()
            ->with('createdBy:id,name')
            ->orderByDesc('version')
            ->get();

        return view('definicoes.textos-legais', [
            'pageTitle' => 'Textos legais',
            'type' => $type,
            'typeLabels' => LegalDocument::TYPE_LABELS,
            'current' => $current,
            'draft' => $draft,
            'versions' => $versions,
            'content' => (string) old('content', $draft?->content ?? $current?->content ?? ''),
            'publicUrl' => route(match ($type) {
                LegalDocument::TYPE_PRIVACY => 'legal.privacy',
                LegalDocument::TYPE_COOKIES => 'legal.cookies',
                default => 'legal.terms',
            }, ['loja' => $store->slug]),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(LegalDocument::TYPE_LABELS))],
            'content' => ['required', 'string', 'max:200000'],
            'action' => ['required', Rule::in(['draft', 'publish'])],
        ], [
            'content.required' => 'O texto não pode ficar vazio.',
        ]);

        $store = app(CurrentStore::class)->get();
        $orgId = (int) $store->organization_id;
        $user = $request->user();
        $userId = $user instanceof User ? (int) $user->id : null;
        $label = LegalDocument::TYPE_LABELS[$validated['type']];

        if ($validated['action'] === 'publish') {
            $doc = $this->legalDocuments->publish($orgId, $validated['type'], $validated['content'], $userId);
            $this->settingsActivityLogger->logSection($store, 'textos-legais', 'Texto legal publicado', [
                $label.': versão '.$doc->version,
            ]);
            $message = $label.' publicados: versão '.$doc->version.'. As marcações novas passam a registar esta versão.';
        } else {
            $this->legalDocuments->saveDraft($orgId, $validated['type'], $validated['content'], $userId);
            $message = 'Rascunho guardado. O booking continua a mostrar a versão publicada.';
        }

        return redirect()
            ->route('definicoes.textos-legais', ['tipo' => $validated['type']])
            ->with('success', $message);
    }

    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate(['content' => ['nullable', 'string', 'max:200000']]);

        return response()->json(['html' => LegalDocument::renderMarkdown((string) ($validated['content'] ?? ''))]);
    }

    public function version(LegalDocument $legalDocument): View
    {
        $store = app(CurrentStore::class)->get();
        abort_unless((int) $legalDocument->organization_id === (int) $store->organization_id, 404);
        abort_if($legalDocument->published_at === null, 404);

        return view('definicoes.textos-legais-versao', [
            'pageTitle' => 'Textos legais',
            'document' => $legalDocument,
        ]);
    }
}

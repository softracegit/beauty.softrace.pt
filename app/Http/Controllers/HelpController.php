<?php

namespace App\Http\Controllers;

use App\Models\HelpArticleVote;
use App\Support\HelpCenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HelpController extends Controller
{
    public function __construct(
        private readonly HelpCenter $help,
    ) {}

    public function index(Request $request): View
    {
        return view('ajuda.inicio', [
            'modulos' => $this->help->visibleModules($request->user()),
            'destaques' => $this->help->highlights($request->user()),
            'duvidas' => $this->help->commonQuestions($request->user()),
        ]);
    }

    public function modulo(Request $request, string $modulo): View
    {
        $found = $this->help->visibleModules($request->user())[$modulo] ?? null;
        abort_if($found === null, 404);

        return view('ajuda.modulo', ['modulo' => $found]);
    }

    /** Página do artigo; com ?painel=1 devolve só o conteúdo, para o painel lateral. */
    public function artigo(Request $request, string $modulo, string $artigo): View
    {
        $user = $request->user();
        $found = $this->help->findVisible($user, $modulo, $artigo);
        abort_if($found === null, 404);

        $painel = $request->boolean('painel');
        $related = array_intersect_key($this->help->visibleArticles($user), array_flip($found['relacionados']));
        if (! $painel) {
            // Na página, os artigos do mesmo tema já estão no menu ao lado.
            $related = array_filter($related, fn (array $a) => $a['modulo'] !== $modulo);
        }

        return view($painel ? 'ajuda.partials.artigo' : 'ajuda.artigo', [
            'artigo' => $found,
            'modulo' => $this->help->visibleModules($user)[$modulo] ?? abort(404),
            'html' => $this->help->html($found, $user),
            'relacionados' => array_values($related),
            'voto' => HelpArticleVote::currentFor($user, $found),
        ]);
    }

    /** «Este artigo foi útil?». O comentário só se guarda com um «Não». */
    public function votar(Request $request, string $modulo, string $artigo): JsonResponse
    {
        $found = $this->help->findVisible($request->user(), $modulo, $artigo);
        abort_if($found === null, 404);

        $data = $request->validate([
            'util' => ['required', 'boolean'],
            'comentario' => ['nullable', 'string', 'max:500'],
        ]);
        $useful = $request->boolean('util');
        $vote = HelpArticleVote::query()->firstOrNew(['user_id' => $request->user()->id, 'article' => $found['chave']]);
        $vote->fill(['useful' => $useful, 'comment' => $useful ? null : ($data['comentario'] ?? null)]);
        $vote->updated_at = now(); // repetir o mesmo voto depois de uma revisão volta a contar
        $vote->save();

        return response()->json(['success' => true]);
    }

    /** Índice da pesquisa, já filtrado pelo perfil. */
    public function pesquisa(Request $request): JsonResponse
    {
        return response()
            ->json([
                'artigos' => $this->help->searchIndex($request->user()),
                'mais_pesquisados' => $this->help->mostSearched($request->user()),
            ])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Conteúdo inicial do painel «?» para a página aberta. */
    public function painel(Request $request): View
    {
        $user = $request->user();

        return view('ajuda.partials.painel-inicio', [
            'daPagina' => $this->help->articlesForRoute($user, (string) $request->query('rota', '')),
            'duvidas' => $this->help->commonQuestions($user),
        ]);
    }
}

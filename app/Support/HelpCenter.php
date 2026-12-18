<?php

namespace App\Support;

use App\Models\CrmSetting;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Base de conhecimento do CRM (área de Ajuda).
 *
 * Textos em resources/ajuda/<tema>/<artigo>.md; tudo o resto (perfis, pesquisa, páginas) em resources/ajuda/indice.php.
 * Como escrever e manter artigos: docs/dev/ajuda.md.
 */
class HelpCenter
{
    /** @var array<string, mixed>|null */
    private ?array $index = null;

    public function __construct(
        private readonly CrmPrivacyLock $privacyLock,
    ) {}

    public static function basePath(string $path = ''): string
    {
        return resource_path('ajuda'.($path !== '' ? '/'.$path : ''));
    }

    /** @return array<string, mixed> */
    public function index(): array
    {
        return $this->index ??= require self::basePath('indice.php');
    }

    /**
     * Todos os artigos, sem filtro de perfil.
     *
     * @return array<string, array<string, mixed>>
     */
    public function articles(): array
    {
        $out = [];
        foreach ($this->index()['artigos'] as $key => $article) {
            [$module, $slug] = explode('/', $key, 2);
            $out[$key] = $article + [
                'chave' => $key,
                'modulo' => $module,
                'slug' => $slug,
                'posto' => false,
                'sinonimos' => [],
                'rotas' => [],
                'depende_de' => [],
                'relacionados' => [],
                'ilustracao' => null,
            ];
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public function visibleArticles(User $user): array
    {
        $profile = $this->profileOf($user);
        $locked = $this->privacyLock->isActive();

        return array_filter(
            $this->articles(),
            fn (array $a) => $profile !== null
                && in_array($profile, $a['perfis'], true)
                && (! $locked || $a['posto']),
        );
    }

    /** @return array<string, mixed>|null */
    public function findVisible(User $user, string $module, string $slug): ?array
    {
        return $this->visibleArticles($user)[$module.'/'.$slug] ?? null;
    }

    /**
     * Temas que este utilizador pode ver, também os que ainda não têm artigos («Em breve»).
     *
     * @return array<string, array<string, mixed>>
     */
    public function visibleModules(User $user): array
    {
        $profile = $this->profileOf($user);
        $locked = $this->privacyLock->isActive();
        $articles = $this->visibleArticles($user);
        $out = [];
        foreach ($this->index()['modulos'] as $key => $module) {
            if (! in_array($profile, $module['perfis'], true) || ($locked && ! ($module['posto'] ?? false))) {
                continue;
            }
            $module += ['chave' => $key, 'subtemas' => []];
            $module['artigos'] = array_filter($articles, fn (array $a) => $a['modulo'] === $key);
            $module['grupos'] = $this->groups($module);
            $out[$key] = $module;
        }

        return $out;
    }

    /**
     * Cards por baixo da pesquisa: os 3 primeiros que este utilizador pode abrir.
     *
     * @return list<array<string, mixed>>
     */
    public function highlights(User $user): array
    {
        $modules = $this->visibleModules($user);
        $visible = array_filter($this->index()['destaques'], fn (array $d) => isset($modules[$d['modulo']]));

        return array_map(
            fn (array $d) => $d + ['tema' => $modules[$d['modulo']]],
            array_slice(array_values($visible), 0, 3),
        );
    }

    /**
     * Artigos ligados à página aberta (ajuda no contexto).
     *
     * @return array<string, array<string, mixed>>
     */
    public function articlesForRoute(User $user, string $routeName): array
    {
        if ($routeName === '') {
            return [];
        }

        return array_filter(
            $this->visibleArticles($user),
            fn (array $a) => in_array($routeName, $a['rotas'], true),
        );
    }

    /**
     * Dúvidas comuns que este utilizador pode abrir.
     *
     * @return list<array{pergunta: string, url: string}>
     */
    public function commonQuestions(User $user): array
    {
        $profile = $this->profileOf($user);
        $articles = $this->visibleArticles($user);
        $out = [];
        foreach ($this->index()['duvidas'] as $question) {
            [$key, $section] = array_pad(explode('#', $question['artigo'], 2), 2, null);
            if (! isset($articles[$key]) || ! in_array($profile, $question['perfis'] ?? $articles[$key]['perfis'], true)) {
                continue;
            }
            $out[] = [
                'pergunta' => $question['pergunta'],
                'url' => $this->url($articles[$key], $section),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $article */
    public function url(array $article, ?string $section = null): string
    {
        return route('ajuda.artigo', ['modulo' => $article['modulo'], 'artigo' => $article['slug']])
            .($section ? '#'.$section : '');
    }

    /** @param array<string, mixed> $article */
    public function markdown(array $article): string
    {
        return str_replace("\r\n", "\n", File::get(self::basePath($article['chave'].'.md')));
    }

    /**
     * HTML do artigo. As ligações a artigos que o utilizador não pode ver ficam só em texto.
     *
     * @param  array<string, mixed>  $article
     */
    public function html(array $article, User $user): string
    {
        if (isset($article['vista'])) {
            return view($article['vista'])->render();
        }

        $html = Str::markdown($this->withStoreValues($this->markdown($article)), [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);

        $html = (string) preg_replace_callback(
            '/<h([23])>(.*?)<\/h\1>/s',
            fn (array $m) => '<h'.$m[1].' id="'.self::sectionId($m[2]).'">'.$m[2].'</h'.$m[1].'>',
            $html,
        );

        $html = (string) preg_replace_callback(
            '/<p><img src="print:([a-z0-9-]+)" alt="([^"]*)"(?: title="([^"]*)")? \/><\/p>/',
            fn (array $m) => $this->printFigure($m[1], $m[2], $m[3] ?? ''),
            $html,
        );

        $visible = $this->visibleArticles($user);
        $html = (string) preg_replace_callback(
            '/<a href="ajuda:([a-z0-9\/-]+)(?:#([a-z0-9-]+))?">(.*?)<\/a>/s',
            fn (array $m) => isset($visible[$m[1]])
                ? '<a href="'.e($this->url($visible[$m[1]], ($m[2] ?? '') ?: null)).'">'.$m[3].'</a>'
                : $m[3],
            $html,
        );

        return (string) preg_replace_callback(
            '/<a href="rota:([a-z0-9._-]+)">(.*?)<\/a>/s',
            fn (array $m) => $user->canAccessRoute($m[1])
                ? '<a href="'.e(route($m[1])).'">'.$m[2].'</a>'
                : $m[2],
            $html,
        );
    }

    /**
     * Índice para a pesquisa no browser: só os artigos que este utilizador pode ver.
     *
     * @return list<array<string, mixed>>
     */
    public function searchIndex(User $user): array
    {
        $modules = $this->index()['modulos'];
        $out = [];
        foreach ($this->visibleArticles($user) as $article) {
            $out[] = [
                'titulo' => $article['titulo'],
                'resumo' => $article['resumo'],
                'modulo' => $modules[$article['modulo']]['titulo'],
                'url' => $this->url($article),
                'sinonimos' => $article['sinonimos'],
                'seccoes' => $this->sections($this->html($article, $user)),
            ];
        }

        return $out;
    }

    /**
     * Sugestões ao entrar na pesquisa, antes de escrever.
     *
     * @return list<array{titulo: string, resumo: string, modulo: string, url: string}>
     */
    public function mostSearched(User $user): array
    {
        $articles = $this->visibleArticles($user);
        $keys = array_filter($this->index()['mais_pesquisados'] ?? [], fn (string $key) => isset($articles[$key]));

        return array_map(fn (string $key) => [
            'titulo' => $articles[$key]['titulo'],
            'resumo' => $articles[$key]['resumo'],
            'modulo' => $this->index()['modulos'][$articles[$key]['modulo']]['titulo'],
            'url' => $this->url($articles[$key]),
        ], array_slice(array_values($keys), 0, 3));
    }

    /**
     * Artigos a rever quando estes ficheiros mudam (comando ajuda:rever).
     *
     * @param  list<string>  $files
     * @return array<string, list<string>> artigo => ficheiros que o afetam
     */
    public function affectedBy(array $files): array
    {
        $out = [];
        foreach ($this->articles() as $key => $article) {
            foreach ($files as $file) {
                $file = ltrim(str_replace('\\', '/', $file), './');
                foreach ($article['depende_de'] as $pattern) {
                    if (Str::is($pattern, $file)) {
                        $out[$key][] = $file;
                        break;
                    }
                }
            }
        }

        return $out;
    }

    /** {{loja:nome}} → valor das definições da loja aberta, para o artigo nunca ficar com um número antigo. */
    private function withStoreValues(string $markdown): string
    {
        return (string) preg_replace_callback('/\{\{loja:([a-z-]+)\}\}/', function (array $m): string {
            $storeId = app(CurrentStore::class)->tryId();

            return match ($m[1]) {
                'prazo-cancelamento' => ($hours = CrmSetting::bookingCancellationNoticeHours($storeId)) > 0
                    ? CrmSetting::bookingCancellationNoticeHoursLabel($hours).' antes da marcação'
                    : CrmSetting::bookingCancellationNoticeHoursLabel($hours),
                'validade-creditos' => ($months = (int) config('booking.wallet_credit_validity_months', 12)) === 1
                    ? '1 mês'
                    : $months.' meses',
                default => $m[0], // HelpContentTest falha se sobrar algum
            };
        }, $markdown);
    }

    public static function sectionId(string $heading): string
    {
        return Str::slug(html_entity_decode(strip_tags($heading), ENT_QUOTES | ENT_HTML5));
    }

    public static function printImagePath(string $name): string
    {
        return 'template/img/ajuda/'.$name.'.webp';
    }

    /**
     * Artigos do tema juntos por subtema. Sem subtemas, é um só grupo sem título.
     *
     * @param  array<string, mixed>  $module
     * @return list<array{id: string, titulo: string, artigos: array<string, array<string, mixed>>}>
     */
    private function groups(array $module): array
    {
        $out = [];
        foreach ($module['subtemas'] + ['' => ''] as $id => $title) {
            $own = array_filter($module['artigos'], fn (array $a) => ($a['subtema'] ?? '') === (string) $id);
            if ($own !== []) {
                $out[] = ['id' => (string) $id, 'titulo' => $title, 'artigos' => $own];
            }
        }

        return $out;
    }

    private function profileOf(User $user): ?string
    {
        return match (true) {
            $user->isAdmin() => User::ROLE_ADMIN,
            $user->isRececao() => User::ROLE_RECECAO,
            $user->isPrestador() => User::ROLE_PRESTADOR,
            default => null,
        };
    }

    /**
     * Print com os números dos passos por cima. O .json ao lado é escrito pela receita do print
     * (tamanho e posição de cada número, em percentagem).
     */
    private function printFigure(string $name, string $alt, string $caption): string
    {
        $metaPath = self::basePath('prints/'.$name.'.json');
        $meta = is_file($metaPath) ? (array) json_decode(File::get($metaPath), true) : [];
        $src = static_asset(self::printImagePath($name));

        $marks = '';
        foreach ($meta['marcas'] ?? [] as $mark) {
            $marks .= sprintf(
                '<span class="ajuda-print__marca" style="left:%s%%;top:%s%%" aria-hidden="true">%s</span>',
                (float) $mark['x'], (float) $mark['y'], e((string) $mark['n']),
            );
        }

        // Os prints são tirados ao dobro: metade da largura é o tamanho real no ecrã, e nunca se amplia mais do que isso.
        $width = (int) ($meta['largura'] ?? 0);
        $style = $width > 0 ? ' style="max-width:'.intdiv($width, 2).'px"' : '';

        return '<figure class="ajuda-print"'.$style.'><a class="ajuda-print__imagem" href="'.e($src).'" target="_blank" rel="noopener">'
            .'<img src="'.e($src).'" alt="'.$alt.'" width="'.$width.'" height="'.(int) ($meta['altura'] ?? 0).'" loading="lazy">'
            .$marks.'</a>'
            .($caption !== '' ? '<figcaption>'.$caption.'</figcaption>' : '')
            .'</figure>';
    }

    /**
     * Divide o HTML por títulos, para a pesquisa abrir logo na secção certa.
     *
     * @return list<array{id: string, titulo: string, texto: string}>
     */
    private function sections(string $html): array
    {
        $parts = preg_split('/(?=<h[23] id=)/', $html) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $id = $title = '';
            if (preg_match('/^<h[23] id="([^"]+)">(.*?)<\/h[23]>/s', $part, $m)) {
                [$id, $title] = [$m[1], $this->plainText($m[2])];
                $part = substr($part, strlen($m[0]));
            }
            $text = $this->plainText((string) preg_replace('/<figure.*?<\/figure>/s', ' ', $part));
            if ($text !== '') {
                $out[] = ['id' => $id, 'titulo' => $title, 'texto' => $text];
            }
        }

        return $out;
    }

    private function plainText(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return (string) preg_replace('/ ([.,;:!?)»])/u', '$1', $text);
    }
}

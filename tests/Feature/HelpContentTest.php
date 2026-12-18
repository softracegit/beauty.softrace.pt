<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CrmPrivacyLock;
use App\Support\HelpCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Mantém a ajuda ligada ao CRM: falha quando um botão muda de nome, uma página nova fica sem artigo
 * ou uma ligação, imagem ou ficheiro deixa de existir. O que fazer em cada caso: docs/dev/ajuda.md.
 */
class HelpContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Sem pedido HTTP não há loja atual: o modo posto conta como desligado.
        $this->mock(CrmPrivacyLock::class)->shouldReceive('isActive')->andReturnFalse();
    }

    private function help(): HelpCenter
    {
        return app(HelpCenter::class);
    }

    /** @return array<string, array<string, mixed>> */
    private function markdownArticles(): array
    {
        return array_filter($this->help()->articles(), fn (array $a) => ! isset($a['vista']));
    }

    public function test_indice_e_ficheiros_batem_certo(): void
    {
        $articles = $this->help()->articles();
        $modules = $this->help()->index()['modulos'];

        foreach ($articles as $key => $article) {
            $this->assertArrayHasKey($article['modulo'], $modules, $key.': módulo desconhecido');
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $article['revisto_em'], $key.': revisto_em');
            $this->assertNotEmpty($article['perfis'], $key.': sem perfis');
            $module = $modules[$article['modulo']];
            $this->assertSame([], array_values(array_diff($article['perfis'], $module['perfis'])), $key.': há perfis que veem o artigo mas não o tema');
            $this->assertTrue(! $article['posto'] || ($module['posto'] ?? false), $key.': visível no modo posto, mas o tema não');
            if (($module['subtemas'] ?? []) !== []) {
                $this->assertArrayHasKey($article['subtema'] ?? '', $module['subtemas'], $key.': indicar um subtema do tema');
            }
            isset($article['vista'])
                ? $this->assertTrue(view()->exists($article['vista']), $key.': a vista não existe')
                : $this->assertFileExists(HelpCenter::basePath($key.'.md'));
            if ($article['ilustracao'] !== null) {
                $this->assertTrue(view()->exists('ajuda.ilustracoes.'.$article['ilustracao']), $key.': falta a ilustração '.$article['ilustracao']);
            }
            foreach ($article['relacionados'] as $related) {
                $this->assertArrayHasKey($related, $articles, $key.': relacionado inexistente');
            }
            foreach ($article['rotas'] as $route) {
                $this->assertTrue(Route::has($route), $key.': a rota '.$route.' não existe');
            }
            foreach ($article['depende_de'] as $path) {
                $this->assertNotEmpty(File::glob(base_path($path)), $key.': depende de '.$path.', que não existe');
            }
        }

        foreach ($this->help()->index()['destaques'] as $highlight) {
            $this->assertArrayHasKey($highlight['modulo'], $modules, 'Destaque para um tema desconhecido');
        }

        foreach (File::allFiles(HelpCenter::basePath()) as $file) {
            if ($file->getExtension() === 'md') {
                $key = str_replace('\\', '/', substr($file->getRelativePathname(), 0, -3));
                $this->assertArrayHasKey($key, $articles, 'Artigo fora do índice');
            }
        }
    }

    public function test_nomes_do_ecra_entre_aspas_existem_no_crm(): void
    {
        $screens = '';
        foreach (['resources/views', 'public/template/js', 'app', 'lang'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                $path = str_replace('\\', '/', $file->getRelativePathname());
                if (in_array($file->getExtension(), ['php', 'js'], true) && ! str_contains($path, 'ajuda')) {
                    $screens .= "\n".$file->getContents();
                }
            }
        }

        foreach ($this->markdownArticles() as $key => $article) {
            preg_match_all('/«([^»]+)»/u', $this->help()->markdown($article), $m);
            foreach (array_unique($m[1]) as $label) {
                $this->assertMatchesRegularExpression(
                    '/(?<![\p{L}\d])'.preg_quote($label, '/').'(?![\p{L}\d])/u',
                    $screens,
                    $key.': «'.$label.'» já não existe no CRM. Corrigir o artigo (e rever o print).',
                );
            }
        }
    }

    public function test_ligacoes_seccoes_e_prints_existem(): void
    {
        $articles = $this->help()->articles();
        $admin = new User(['role' => User::ROLE_ADMIN]);
        $targets = [...array_column($this->help()->index()['duvidas'], 'artigo'), ...$this->help()->index()['mais_pesquisados']];

        foreach ($this->markdownArticles() as $key => $article) {
            $markdown = $this->help()->markdown($article);

            preg_match_all('/\(ajuda:([^)\s]+)/', $markdown, $links);
            array_push($targets, ...$links[1]);

            preg_match_all('/\(rota:([^)\s]+)/', $markdown, $routes);
            foreach ($routes[1] as $route) {
                $this->assertTrue(Route::has($route), $key.': a rota '.$route.' não existe');
            }

            preg_match_all('/!\[([^\]]*)\]\(([^)\s]+)/', $markdown, $images, PREG_SET_ORDER);
            foreach ($images as [, $alt, $src]) {
                $this->assertStringStartsWith('print:', $src, $key.': usar print:<nome>');
                $this->assertNotSame('', $alt, $key.': '.$src.' sem descrição');
                $name = substr($src, 6);
                $this->assertFileExists(public_path(HelpCenter::printImagePath($name)));
                $this->assertFileExists(HelpCenter::basePath('prints/'.$name.'.json'));
            }

            $this->assertStringNotContainsString('{{', $this->help()->html($article, $admin), $key.': valor da loja desconhecido');
            $this->assertStringNotContainsString('print:', $this->help()->html($article, $admin), $key.': print por converter');
        }

        foreach ($targets as $target) {
            [$key, $section] = array_pad(explode('#', $target, 2), 2, null);
            $this->assertArrayHasKey($key, $articles, 'Ligação para um artigo inexistente');
            if ($section !== null) {
                $this->assertStringContainsString('id="'.$section.'"', $this->help()->html($articles[$key], $admin), $target.': secção inexistente');
            }
        }
    }

    public function test_paginas_do_menu_tem_artigo_ou_estao_na_lista_sem_artigo(): void
    {
        preg_match_all("/href=\"\{\{ route\('([a-z0-9._-]+)'/", File::get(resource_path('views/partials/sidebar.blade.php')), $m);
        $menu = array_filter(array_unique($m[1]), fn (string $r) => ! str_starts_with($r, 'ajuda.'));
        $this->assertContains('agenda.index', $menu);

        $covered = array_merge(...array_values(array_column($this->help()->articles(), 'rotas')));
        $pending = $this->help()->index()['sem_artigo'];

        $this->assertSame([], array_values(array_diff($menu, $covered, $pending)), 'Página do menu sem artigo: criar um ou juntar a sem_artigo');
        $this->assertSame([], array_values(array_intersect($pending, $covered)), 'Já tem artigo: tirar de sem_artigo');
        foreach ($pending as $route) {
            $this->assertTrue(Route::has($route), 'sem_artigo: a rota '.$route.' não existe');
        }
    }

    public function test_comando_lista_os_artigos_a_rever(): void
    {
        $this->artisan('ajuda:rever', ['ficheiros' => ['public\\template\\js\\agenda.js']])
            ->expectsOutputToContain('agenda/criar-marcacao')
            ->expectsOutputToContain('Prints: nova-marcacao')
            ->assertSuccessful();

        $this->artisan('ajuda:rever', ['ficheiros' => ['config/app.php']])
            ->expectsOutputToContain('Nenhum artigo depende destes ficheiros.')
            ->assertSuccessful();
    }
}

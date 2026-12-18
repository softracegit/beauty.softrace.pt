<?php

namespace App\Console\Commands;

use App\Support\HelpCenter;
use Illuminate\Console\Command;

class HelpReviewCommand extends Command
{
    protected $signature = 'ajuda:rever {ficheiros* : Ficheiros alterados, a partir da raiz do projeto}';

    protected $description = 'Lista os artigos da ajuda (e os seus prints) a rever quando estes ficheiros mudam';

    public function handle(HelpCenter $help): int
    {
        $affected = $help->affectedBy((array) $this->argument('ficheiros'));

        if ($affected === []) {
            $this->info('Nenhum artigo depende destes ficheiros.');

            return self::SUCCESS;
        }

        $articles = $help->articles();
        foreach ($affected as $key => $files) {
            $article = $articles[$key];
            $this->line('');
            $this->info($article['titulo'].'  ('.$key.', revisto em '.$article['revisto_em'].')');
            $this->line('  Por causa de: '.implode(', ', $files));

            if (! isset($article['vista']) && preg_match_all('/\(print:([a-z0-9-]+)/', $help->markdown($article), $m)) {
                $this->line('  Prints: '.implode(', ', array_unique($m[1])));
            }
        }

        return self::SUCCESS;
    }
}

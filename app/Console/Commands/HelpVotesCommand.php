<?php

namespace App\Console\Commands;

use App\Models\HelpArticleVote;
use App\Support\HelpCenter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class HelpVotesCommand extends Command
{
    protected $signature = 'ajuda:votos';

    protected $description = 'Votos «Este artigo foi útil?» desde a última revisão de cada artigo, com os comentários';

    public function handle(HelpCenter $help): int
    {
        $rows = [];
        $comments = [];
        foreach ($help->articles() as $key => $article) {
            $votes = HelpArticleVote::query()->where('article', $key)
                ->where('updated_at', '>=', Carbon::parse($article['revisto_em']))
                ->latest('updated_at')->get();
            $no = $votes->where('useful', false);
            $rows[] = [$article['titulo'], $votes->where('useful', true)->count(), $no->count(), $article['revisto_em']];
            foreach ($no->whereNotNull('comment') as $vote) {
                $comments[] = $article['titulo'].' ('.$vote->updated_at->format('d/m/Y').'): '.$vote->comment;
            }
        }

        usort($rows, fn (array $a, array $b) => $b[2] <=> $a[2]);
        $this->table(['Artigo', 'Sim', 'Não', 'Revisto em'], $rows);
        if ($comments !== []) {
            $this->info('O que faltou:');
            foreach ($comments as $comment) {
                $this->line('- '.$comment);
            }
        }

        return self::SUCCESS;
    }
}

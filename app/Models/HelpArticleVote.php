<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class HelpArticleVote extends Model
{
    protected $fillable = ['user_id', 'article', 'useful', 'comment'];

    protected $casts = ['useful' => 'boolean'];

    /**
     * Voto desta pessoa na versão atual do artigo; votos anteriores à última revisão não contam.
     *
     * @param  array<string, mixed>  $article
     */
    public static function currentFor(User $user, array $article): ?bool
    {
        // Entre o deploy e o migrate a tabela ainda não existe: o artigo tem de abrir na mesma.
        return rescue(fn () => static::query()
            ->where('user_id', $user->id)
            ->where('article', $article['chave'])
            ->where('updated_at', '>=', Carbon::parse($article['revisto_em']))
            ->first()?->useful, null, false);
    }
}

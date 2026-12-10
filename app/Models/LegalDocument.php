<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Texto legal de uma organização (Termos, Privacidade, Cookies), em Markdown.
 * Cada publicação cria uma versão nova e imutável; as marcações guardam a versão aceite.
 */
class LegalDocument extends Model
{
    public const TYPE_TERMS = 'terms';

    public const TYPE_PRIVACY = 'privacy';

    public const TYPE_COOKIES = 'cookies';

    /** @var array<string, string> */
    public const TYPE_LABELS = [
        self::TYPE_TERMS => 'Termos e Condições',
        self::TYPE_PRIVACY => 'Política de Privacidade',
        self::TYPE_COOKIES => 'Política de Cookies',
    ];

    protected $fillable = [
        'organization_id',
        'type',
        'version',
        'content',
        'published_at',
        'created_by_user_id',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'version' => 'integer',
        'published_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at');
    }

    public static function isValidType(string $type): bool
    {
        return array_key_exists($type, self::TYPE_LABELS);
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }

    /** Versão publicada em vigor da organização (a mais recente). */
    public static function current(int $organizationId, string $type): ?self
    {
        return self::query()
            ->where('organization_id', $organizationId)
            ->where('type', $type)
            ->published()
            ->orderByDesc('version')
            ->first();
    }

    public static function draft(int $organizationId, string $type): ?self
    {
        return self::query()
            ->where('organization_id', $organizationId)
            ->where('type', $type)
            ->whereNull('published_at')
            ->first();
    }

    /** Markdown → HTML seguro (sem HTML embutido nem links perigosos). */
    public static function renderMarkdown(string $markdown): string
    {
        return Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    public function html(): string
    {
        return self::renderMarkdown((string) $this->content);
    }

    /** Ex.: «Versão 3 · 7 dez. 2026». */
    public function versionLabel(): string
    {
        if ($this->published_at === null) {
            return 'Rascunho';
        }

        return 'Versão '.$this->version.' · '.$this->published_at->locale('pt')->translatedFormat('j M Y');
    }
}

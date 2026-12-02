<?php

namespace App\Support;

use App\Models\User;
use App\Services\YearRecap\RecapContext;

/**
 * Aviso "novidade" do Year Recap: aparece uma única vez a cada utilizador do CRM
 * (em qualquer página), até o fechar ou abrir o recap. Depois fica só no menu lateral.
 *
 * O ano anunciado vem de config('year-recap.announce_year'); 0/null desliga o aviso
 * e esconde o ícone do menu (o endereço /year-recap continua a abrir, para testes).
 */
final class YearRecapAnnouncement
{
    public static function year(): ?int
    {
        $year = (int) config('year-recap.announce_year', 0);

        return $year > 0 ? $year : null;
    }

    /** O utilizador tem recap (admin, gerente, receção ou prestadora). */
    public static function availableFor(?User $user): bool
    {
        return $user !== null && RecapContext::audienceFor($user) !== null;
    }

    /** Ícone no menu lateral: só com um ano anunciado (0 esconde). */
    public static function showInMenu(?User $user): bool
    {
        return self::year() !== null && self::availableFor($user);
    }

    public static function shouldShow(?User $user): bool
    {
        $year = self::year();
        if ($year === null || ! self::availableFor($user) || request()->routeIs('year-recap.*')) {
            return false;
        }

        return (int) ($user->year_recap_seen_year ?? 0) < $year;
    }

    public static function markSeen(User $user): void
    {
        $year = self::year();
        if ($year === null || (int) ($user->year_recap_seen_year ?? 0) >= $year) {
            return;
        }

        $user->forceFill(['year_recap_seen_year' => $year])->saveQuietly();
    }
}

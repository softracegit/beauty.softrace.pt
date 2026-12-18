<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Texto escrito por uma pessoa, não para despachar: pelo menos N palavras a sério e um mínimo de letras.
 * Uma palavra a sério tem 2+ letras, uma vogal e não é a mesma letra repetida («xxx», «aaaa»).
 * Recusa «xxx xx xxxxxxx xx», «teste teste», «ok ok» e «.». Não apanha tudo (ex.: «asdf qwerty uiop»).
 * Usado no motivo de cancelamento do booking (área de cliente e link do SMS/email).
 */
class MeaningfulText implements ValidationRule
{
    private const VOGAIS = '/[aeiouyàáâãäåèéêëìíîïòóôõöùúûüý]/u';

    public function __construct(
        private readonly int $minWords = 2,
        private readonly int $minLetters = 10,
        private readonly ?string $message = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::passes($value, $this->minWords, $this->minLetters)) {
            $fail($this->message ?? __('booking.validation.cancel_reason_too_short'));
        }
    }

    public static function passes(string $text, int $minWords = 2, int $minLetters = 10): bool
    {
        $lower = mb_strtolower($text, 'UTF-8');
        preg_match_all('/\p{L}+/u', $lower, $m);
        $words = $m[0];
        $letters = implode('', $words);
        if (mb_strlen($letters, 'UTF-8') < $minLetters) {
            return false;
        }
        // Pelo menos 4 letras diferentes no texto todo.
        if (count(array_unique(mb_str_split($letters, 1, 'UTF-8'))) < 4) {
            return false;
        }
        $real = array_filter($words, fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 2
            && preg_match(self::VOGAIS, $w) === 1
            && count(array_unique(mb_str_split($w, 1, 'UTF-8'))) > 1);

        return count(array_unique($real)) >= $minWords;
    }
}

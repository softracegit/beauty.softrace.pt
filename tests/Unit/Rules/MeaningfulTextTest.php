<?php

namespace Tests\Unit\Rules;

use App\Rules\MeaningfulText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MeaningfulTextTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function textos(): array
    {
        return [
            'imprevisto' => ['Tive um imprevisto no trabalho', true],
            'doente' => ['Estou doente', true],
            'com acentos' => ['Não consigo ir, peço desculpa', true],
            'inglês' => ['I am sick today', true],
            'xxx' => ['xxx xx xxxxxxx xx', false],
            'letra repetida com vogal' => ['aaaa eeee iiii oooo', false],
            'palavra repetida' => ['teste teste teste', false],
            'uma palavra' => ['Doentíssima', false],
            'curto' => ['vou sair', false],
            'só pontuação' => ['....... !!!!', false],
            'números' => ['12345 67890 123', false],
            'vazio' => ['', false],
            'ok ok' => ['ok ok ok ok ok ok', false],
        ];
    }

    #[DataProvider('textos')]
    public function test_texto(string $texto, bool $aceita): void
    {
        $this->assertSame($aceita, MeaningfulText::passes($texto), $texto);
    }
}

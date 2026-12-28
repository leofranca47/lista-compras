<?php

namespace App\Services\Alexa;

use Illuminate\Support\Str;

class QuantityUnitExtractor
{
    /**
     * Números por extenso de 1 a 19 (com formas femininas).
     *
     * @var array<string, int>
     */
    private const UNITS = [
        'um' => 1, 'uma' => 1,
        'dois' => 2, 'duas' => 2,
        'tres' => 3,
        'quatro' => 4,
        'cinco' => 5,
        'seis' => 6,
        'sete' => 7,
        'oito' => 8,
        'nove' => 9,
        'dez' => 10,
        'onze' => 11,
        'doze' => 12,
        'treze' => 13,
        'catorze' => 14, 'quatorze' => 14,
        'quinze' => 15,
        'dezesseis' => 16,
        'dezessete' => 17,
        'dezoito' => 18,
        'dezenove' => 19,
    ];

    /**
     * Dezenas e cem.
     *
     * @var array<string, int>
     */
    private const TENS = [
        'vinte' => 20,
        'trinta' => 30,
        'quarenta' => 40,
        'cinquenta' => 50,
        'sessenta' => 60,
        'setenta' => 70,
        'oitenta' => 80,
        'noventa' => 90,
        'cem' => 100,
        'cento' => 100,
    ];

    /**
     * Vocabulário fixo de unidades (formas aceitas já normalizadas → canônica).
     *
     * @var array<string, string>
     */
    private const UNIT_WORDS = [
        'quilo' => 'kg', 'quilos' => 'kg', 'kg' => 'kg', 'kgs' => 'kg',
        'pacote' => 'pacote', 'pacotes' => 'pacote',
        'caixa' => 'caixa', 'caixas' => 'caixa',
        'litro' => 'litro', 'litros' => 'litro',
        'duzia' => 'dúzia', 'duzias' => 'dúzia',
        'garrafa' => 'garrafa', 'garrafas' => 'garrafa',
        'lata' => 'lata', 'latas' => 'lata',
        'saco' => 'saco', 'sacos' => 'saco',
        'bandeja' => 'bandeja', 'bandejas' => 'bandeja',
        'unidade' => 'unidade', 'unidades' => 'unidade',
    ];

    /**
     * @return array{quantity: ?int, unit: ?string, product: string}
     */
    public function extract(string $text): array
    {
        $original = trim($text);

        if ($original === '') {
            return ['quantity' => null, 'unit' => null, 'product' => ''];
        }

        $tokens = preg_split('/\s+/u', $original) ?: [$original];
        $normalized = array_map(fn (string $token): string => $this->normalize($token), $tokens);

        $quantityResult = $this->matchQuantity($normalized, 0);

        if ($quantityResult === null) {
            return ['quantity' => null, 'unit' => null, 'product' => $original];
        }

        [$quantity, $index] = $quantityResult;

        $unit = null;
        $unitTokenIndex = null;

        if (isset($normalized[$index]) && isset(self::UNIT_WORDS[$normalized[$index]])) {
            $unit = self::UNIT_WORDS[$normalized[$index]];
            $unitTokenIndex = $index;
            $index++;
        }

        if (isset($normalized[$index]) && $normalized[$index] === 'de') {
            $index++;
        }

        $productTokens = array_slice($tokens, $index);

        if ($productTokens === []) {
            if ($unitTokenIndex !== null) {
                return [
                    'quantity' => 1,
                    'unit' => null,
                    'product' => $tokens[$unitTokenIndex],
                ];
            }

            return ['quantity' => null, 'unit' => null, 'product' => $original];
        }

        return [
            'quantity' => $quantity,
            'unit' => $unit,
            'product' => implode(' ', $productTokens),
        ];
    }

    /**
     * @param  list<string>  $tokens
     * @return array{0: int, 1: int}|null
     */
    private function matchQuantity(array $tokens, int $start): ?array
    {
        $token = $tokens[$start] ?? null;

        if ($token === null) {
            return null;
        }

        if (preg_match('/^\d+(?:[.,]\d+)?$/', $token) === 1) {
            $value = (float) str_replace(',', '.', $token);

            return [$this->normalizeQuantityValue($value), $start + 1];
        }

        if ($token === 'meio' || $token === 'meia') {
            return [1, $start + 1];
        }

        if (isset(self::UNITS[$token])) {
            return [self::UNITS[$token], $start + 1];
        }

        if (isset(self::TENS[$token])) {
            $base = self::TENS[$token];
            $next = $start + 1;

            if ($base < 100 && ($tokens[$next] ?? null) === 'e' && isset($tokens[$next + 1])) {
                $remaining = $tokens[$next + 1];

                if (isset(self::UNITS[$remaining]) && self::UNITS[$remaining] <= 9) {
                    return [$base + self::UNITS[$remaining], $next + 2];
                }
            }

            return [$base, $next];
        }

        return null;
    }

    private function normalizeQuantityValue(float $value): int
    {
        if ($value < 1) {
            return 1;
        }

        return max(1, (int) round($value));
    }

    private function normalize(string $token): string
    {
        return mb_strtolower(Str::ascii($token));
    }
}

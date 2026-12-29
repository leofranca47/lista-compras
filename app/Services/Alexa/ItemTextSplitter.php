<?php

namespace App\Services\Alexa;

class ItemTextSplitter
{
    public function __construct(
        private readonly QuantityUnitExtractor $extractor,
    ) {
    }

    /**
     * @return list<string>
     */
    public function split(string $text): array
    {
        $parts = preg_split('/(?<!\d),|,(?!\d)| e /iu', $text) ?: [];

        $result = [];
        $seen = [];

        foreach ($parts as $part) {
            $trimmed = trim($part);

            if ($trimmed === '' || mb_strtolower($trimmed) === 'e') {
                continue;
            }

            $product = $this->extractor->extract($trimmed)['product'];
            $key = mb_strtoupper(trim($product));

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $result[] = $trimmed;
        }

        return $result;
    }
}

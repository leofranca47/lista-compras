<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Events\ListItemMutated;
use App\Models\Item;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\ItemTextSplitter;
use App\Services\Alexa\QuantityUnitExtractor;
use App\Services\Alexa\Speech;
use App\Services\Items\UpsertItem;
use Illuminate\Support\Collection;

class AdicionarItem
{
    public function __construct(
        private readonly UpsertItem $upsertItem,
        private readonly QuantityUnitExtractor $extractor,
        private readonly ItemTextSplitter $splitter,
    ) {
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload, User $user): array
    {
        $slots = data_get($payload, 'request.intent.slots', []);
        $slots = is_array($slots) ? $slots : [];

        $itemText = $this->slotValue($slots, 'item');

        if ($itemText === null) {
            return $this->missingItemResponse();
        }

        $parts = $this->splitter->split($itemText);

        if ($parts === []) {
            return $this->missingItemResponse();
        }

        $extractedParts = array_map(function (string $part): array {
            $extracted = $this->extractor->extract($part);

            return [
                'text' => $part,
                'product' => $extracted['product'],
                'quantity' => $extracted['quantity'],
                'unit' => $extracted['unit'],
            ];
        }, $parts);

        $lookupKeys = [];

        foreach ($extractedParts as $part) {
            foreach ($this->candidateKeys($part['product']) as $candidate) {
                $lookupKeys[$candidate] = true;
            }
        }

        $existing = Item::whereUserId($user->id)
            ->whereIn('product', array_keys($lookupKeys))
            ->get()
            ->keyBy('product');

        $added = [];
        $already = [];
        $updated = [];

        foreach ($extractedParts as $part) {
            $product = $part['product'];
            $key = $this->normalizeProduct($product);
            $spokenQuantity = $part['quantity'];
            $unit = $part['unit'];
            $existingItem = $this->findExisting($existing, $product);

            if ($existingItem === null) {
                $result = $this->upsertItem->handle(
                    user: $user,
                    product: $product,
                    quantity: $spokenQuantity ?? 1,
                    source: 'alexa',
                    originalText: $part['text'],
                    unit: $unit,
                    mode: 'set',
                );

                $this->broadcast($result['item'], $user);
                $added[] = $this->displayName($product, $spokenQuantity, $unit);
                $existing->put($key, $result['item']);

                continue;
            }

            $resolvedProduct = $existingItem->product;

            if ($spokenQuantity === null || $spokenQuantity === (int) $existingItem->quantity) {
                $already[] = $resolvedProduct;

                continue;
            }

            $result = $this->upsertItem->handle(
                user: $user,
                product: $resolvedProduct,
                quantity: $spokenQuantity,
                source: 'alexa',
                originalText: $part['text'],
                unit: $unit,
                mode: 'set',
            );

            $this->broadcast($result['item'], $user);
            $updated[] = ['product' => $resolvedProduct, 'quantity' => $spokenQuantity];
            $existing->put($key, $result['item']);
        }

        $sentences = [];

        if ($added !== []) {
            $sentences[] = Speech::addedList($added);
        }

        if ($already !== []) {
            $sentences[] = Speech::alreadyOnList($already);
        }

        foreach ($updated as $entry) {
            $sentences[] = Speech::itemUpdated($entry['product'], $entry['quantity']);
        }

        return AlexaResponse::make(
            text: implode(' ', $sentences),
            shouldEndSession: true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function missingItemResponse(): array
    {
        return AlexaResponse::make(
            text: Speech::missingItem(),
            shouldEndSession: false,
            reprompt: Speech::missingItem(),
        );
    }

    /**
     * @param  array<string, mixed>  $slots
     */
    private function slotValue(array $slots, string $name): ?string
    {
        $value = data_get($slots, $name.'.value');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private function normalizeProduct(string $product): string
    {
        return mb_strtoupper(trim($product));
    }

    /**
     * @return list<string>
     */
    private function candidateKeys(string $product): array
    {
        $normalized = $this->normalizeProduct($product);
        $keys = [$normalized];

        if (mb_strlen($normalized) > 1 && str_ends_with($normalized, 'S')) {
            $keys[] = mb_substr($normalized, 0, -1);
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  Collection<string, Item>  $existing
     */
    private function findExisting(Collection $existing, string $product): ?Item
    {
        foreach ($this->candidateKeys($product) as $key) {
            $item = $existing->get($key);

            if ($item !== null) {
                return $item;
            }
        }

        return null;
    }

    private function broadcast(Item $item, User $user): void
    {
        event(new ListItemMutated(
            id: $item->id,
            product: $item->product,
            quantity: $item->quantity,
            finish: (bool) $item->finish,
            action: 'updated',
            userId: $user->id,
        ));
    }

    private function displayName(string $product, ?int $quantity, ?string $unit): string
    {
        $name = mb_strtolower(trim($product));

        if ($quantity === null || $quantity === 1) {
            return $name;
        }

        if ($unit !== null && trim($unit) !== '') {
            return sprintf('%d %s de %s', $quantity, $this->pluralizeUnit($unit, $quantity), $name);
        }

        return sprintf('%d %s', $quantity, $name);
    }

    private function pluralizeUnit(string $unit, int $quantity): string
    {
        $unit = trim($unit);

        if ($quantity === 1) {
            return $unit;
        }

        $lower = mb_strtolower($unit);

        if (in_array($lower, ['kg', 'g', 'l', 'ml'], true) || str_ends_with($lower, 's')) {
            return $unit;
        }

        return $unit.'s';
    }
}

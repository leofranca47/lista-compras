<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Events\ListItemMutated;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\QuantityUnitExtractor;
use App\Services\Alexa\Speech;
use App\Services\Items\UpsertItem;

class AdicionarItem
{
    public function __construct(
        private readonly UpsertItem $upsertItem,
        private readonly QuantityUnitExtractor $extractor,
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
            return AlexaResponse::make(
                text: Speech::missingItem(),
                shouldEndSession: false,
                reprompt: Speech::missingItem(),
            );
        }

        $extracted = $this->extractor->extract($itemText);
        $product = $extracted['product'];
        $quantity = $this->parseQuantity(
            $extracted['quantity'] === null ? null : (string) $extracted['quantity']
        );
        $unit = $extracted['unit'];

        $result = $this->upsertItem->handle(
            user: $user,
            product: $product,
            quantity: $quantity,
            source: 'alexa',
            originalText: $itemText,
            unit: $unit,
        );

        $item = $result['item'];
        $isNew = $result['isNew'];

        event(new ListItemMutated(
            id: $item->id,
            product: $item->product,
            quantity: $item->quantity,
            finish: (bool) $item->finish,
            action: 'updated',
            userId: $user->id,
        ));

        $speech = $isNew
            ? Speech::itemAdded($product, $quantity, $unit)
            : Speech::itemMerged($product, $quantity, $item->quantity, $unit);

        return AlexaResponse::make($speech, shouldEndSession: false);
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

    private function parseQuantity(?string $raw): int
    {
        if ($raw === null) {
            return 1;
        }

        $normalized = str_replace(',', '.', trim($raw));

        if (! is_numeric($normalized)) {
            return 1;
        }

        $value = (float) $normalized;

        if ($value < 1) {
            return 1;
        }

        return max(1, (int) round($value));
    }
}

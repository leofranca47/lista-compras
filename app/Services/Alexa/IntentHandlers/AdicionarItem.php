<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Events\ListItemMutated;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\Speech;
use App\Services\Items\UpsertItem;

class AdicionarItem
{
    public function __construct(
        private readonly UpsertItem $upsertItem,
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

        $itemName = $this->slotValue($slots, 'item');

        if ($itemName === null) {
            return AlexaResponse::make(
                text: Speech::missingItem(),
                shouldEndSession: false,
                reprompt: Speech::missingItem(),
            );
        }

        $quantity = $this->parseQuantity($this->slotValue($slots, 'quantidade'));
        $unit = $this->slotValue($slots, 'unidade');

        $result = $this->upsertItem->handle(
            user: $user,
            product: $itemName,
            quantity: $quantity,
            source: 'alexa',
            originalText: $itemName,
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
            ? Speech::itemAdded($itemName, $quantity, $unit)
            : Speech::itemMerged($itemName, $quantity, $item->quantity, $unit);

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

<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Events\ListItemMutated;
use App\Models\Item;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\Speech;

class MarcarComprado
{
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
                text: Speech::missingItemToMark(),
                shouldEndSession: false,
                reprompt: Speech::missingItemToMark(),
            );
        }

        $normalized = mb_strtoupper(trim($itemName));

        $item = Item::whereUserId($user->id)
            ->whereProduct($normalized)
            ->first();

        if ($item === null) {
            return AlexaResponse::make(
                text: Speech::itemNotFound($itemName),
                shouldEndSession: false,
            );
        }

        if ((bool) $item->finish) {
            return AlexaResponse::make(
                text: Speech::itemAlreadyPurchased($item->product),
                shouldEndSession: false,
            );
        }

        $item->update(['finish' => true]);

        event(new ListItemMutated(
            id: $item->id,
            product: $item->product,
            quantity: $item->quantity,
            finish: (bool) $item->finish,
            action: 'toggled',
            userId: $user->id,
        ));

        return AlexaResponse::make(
            text: Speech::itemMarkedAsPurchased($item->product),
            shouldEndSession: false,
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
}

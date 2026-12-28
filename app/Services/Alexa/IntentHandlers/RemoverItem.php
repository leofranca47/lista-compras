<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Events\ListItemMutated;
use App\Models\Item;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\Speech;

class RemoverItem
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
                text: Speech::missingItemToRemove(),
                shouldEndSession: false,
                reprompt: Speech::missingItemToRemove(),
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

        $item->delete();

        event(new ListItemMutated(
            id: $item->id,
            product: $item->product,
            quantity: $item->quantity,
            finish: (bool) $item->finish,
            action: 'deleted',
            userId: $user->id,
        ));

        return AlexaResponse::make(
            text: Speech::itemRemoved($item->product),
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

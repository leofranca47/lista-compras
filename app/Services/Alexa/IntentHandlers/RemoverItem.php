<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Events\ListItemMutated;
use App\Models\Item;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\ItemTextSplitter;
use App\Services\Alexa\Speech;

class RemoverItem
{
    public function __construct(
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

        $removed = [];
        $notFound = [];

        foreach ($parts as $part) {
            $normalized = mb_strtoupper(trim($part));

            $item = Item::whereUserId($user->id)
                ->whereProduct($normalized)
                ->first();

            if ($item === null) {
                $notFound[] = $part;

                continue;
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

            $removed[] = $item->product;
        }

        $sentences = [];

        if ($removed !== []) {
            $sentences[] = Speech::removedList($removed);
        }

        if ($notFound !== []) {
            $sentences[] = Speech::notFoundList($notFound);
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
            text: Speech::missingItemToRemove(),
            shouldEndSession: false,
            reprompt: Speech::missingItemToRemove(),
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

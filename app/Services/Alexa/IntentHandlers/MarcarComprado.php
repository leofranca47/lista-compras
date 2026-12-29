<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Events\ListItemMutated;
use App\Models\Item;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\ItemTextSplitter;
use App\Services\Alexa\Speech;

class MarcarComprado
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

        $marked = [];
        $notFound = [];
        $alreadyPurchased = [];

        foreach ($parts as $part) {
            $normalized = mb_strtoupper(trim($part));

            $item = Item::whereUserId($user->id)
                ->whereProduct($normalized)
                ->first();

            if ($item === null) {
                $notFound[] = $part;

                continue;
            }

            if ((bool) $item->finish) {
                $alreadyPurchased[] = $item->product;

                continue;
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

            $marked[] = $item->product;
        }

        $sentences = [];

        if ($marked !== []) {
            $sentences[] = Speech::markedList($marked);
        }

        if ($notFound !== []) {
            $sentences[] = Speech::notFoundList($notFound);
        }

        foreach ($alreadyPurchased as $product) {
            $sentences[] = Speech::itemAlreadyPurchased($product);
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
            text: Speech::missingItemToMark(),
            shouldEndSession: false,
            reprompt: Speech::missingItemToMark(),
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

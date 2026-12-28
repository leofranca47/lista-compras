<?php

namespace App\Services\Alexa\IntentHandlers;

use App\Models\Item;
use App\Models\User;
use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\Speech;

class ListarItens
{
    private const LIMIT = 10;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload, User $user): array
    {
        $items = Item::whereUserId($user->id)
            ->orderBy('finish', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $total = $items->count();
        $visible = $items->take(self::LIMIT);
        $remaining = max(0, $total - $visible->count());

        return AlexaResponse::make(
            text: Speech::listItems($visible, $remaining),
            shouldEndSession: false,
        );
    }
}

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
        $query = Item::whereUserId($user->id)
            ->where('finish', false)
            ->orderBy('id', 'asc');

        $total = (clone $query)->count();
        $visible = $query->take(self::LIMIT)->get();
        $remaining = max(0, $total - self::LIMIT);

        return AlexaResponse::make(
            text: Speech::listItems($visible, $remaining),
            shouldEndSession: false,
        );
    }
}

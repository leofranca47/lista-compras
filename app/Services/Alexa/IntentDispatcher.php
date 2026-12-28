<?php

namespace App\Services\Alexa;

use App\Models\User;
use App\Services\Alexa\IntentHandlers\AdicionarItem;
use App\Services\Alexa\IntentHandlers\ListarItens;
use App\Services\Alexa\IntentHandlers\MarcarComprado;
use App\Services\Alexa\IntentHandlers\RemoverItem;

class IntentDispatcher
{
    public function __construct(
        private readonly AdicionarItem $adicionarItem,
        private readonly ListarItens $listarItens,
        private readonly RemoverItem $removerItem,
        private readonly MarcarComprado $marcarComprado,
    ) {
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function dispatch(array $payload, User $user): array
    {
        $intentName = (string) data_get($payload, 'request.intent.name', '');

        return match ($intentName) {
            'AdicionarItemIntent' => $this->adicionarItem->handle($payload, $user),
            'ListarItensIntent' => $this->listarItens->handle($payload, $user),
            'RemoverItemIntent' => $this->removerItem->handle($payload, $user),
            'MarcarCompradoIntent' => $this->marcarComprado->handle($payload, $user),
            'AMAZON.HelpIntent' => AlexaResponse::help(),
            'AMAZON.StopIntent', 'AMAZON.CancelIntent' => AlexaResponse::stop(),
            'AMAZON.FallbackIntent' => AlexaResponse::fallback(),
            default => AlexaResponse::fallback(),
        };
    }
}

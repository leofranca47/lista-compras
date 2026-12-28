<?php

namespace App\Http\Controllers;

use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\IntentDispatcher;
use App\Services\Alexa\TokenResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlexaSkillController
{
    public function __construct(
        private readonly TokenResolver $tokens,
        private readonly IntentDispatcher $dispatcher,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Requisição inválida.'], 400);
        }

        $requestType = data_get($payload, 'request.type');

        if ($requestType === 'SessionEndedRequest') {
            return response()->json(AlexaResponse::sessionEnded());
        }

        $accessToken = data_get($payload, 'context.System.user.accessToken');

        if (! is_string($accessToken) || trim($accessToken) === '') {
            return response()->json(AlexaResponse::linkAccount());
        }

        $user = $this->tokens->resolve($accessToken);

        if ($user === null) {
            return response()->json(['message' => 'Token inválido ou expirado.'], 401);
        }

        $intentName = $requestType === 'IntentRequest' ? data_get($payload, 'request.intent.name') : null;
        $requiredScopes = $this->tokens->requiredScopesForIntent(is_string($intentName) ? $intentName : null);

        if (! $this->tokens->hasScopes($user, $requiredScopes)) {
            return response()->json(['message' => 'Escopo insuficiente.'], 403);
        }

        if ($requestType === 'LaunchRequest') {
            return response()->json(AlexaResponse::welcome());
        }

        if ($requestType === 'IntentRequest') {
            return response()->json($this->dispatcher->dispatch($payload, $user));
        }

        return response()->json(AlexaResponse::fallback());
    }
}

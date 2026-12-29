<?php

namespace App\Http\Controllers;

use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\IntentDispatcher;
use App\Services\Alexa\TokenResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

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
        $intentName = $requestType === 'IntentRequest' ? data_get($payload, 'request.intent.name') : null;
        $requestTypeLabel = is_string($requestType) ? $requestType : 'unknown';
        $intentLabel = is_string($intentName) ? $intentName : 'none';
        $accessToken = data_get($payload, 'context.System.user.accessToken');
        $maskedToken = TokenResolver::mask(is_string($accessToken) ? $accessToken : null);

        Log::info(sprintf(
            'Alexa request received. type=%s intent=%s access_token=%s',
            $requestTypeLabel,
            $intentLabel,
            $maskedToken
        ));

        try {
            if ($requestType === 'SessionEndedRequest') {
                return response()->json(AlexaResponse::sessionEnded());
            }

            if (! is_string($accessToken) || trim($accessToken) === '') {
                return response()->json(AlexaResponse::linkAccount());
            }

            $user = $this->tokens->resolve($accessToken);

            if ($user === null) {
                return response()->json(['message' => 'Token inválido ou expirado.'], 401);
            }

            $requiredScopes = $this->tokens->requiredScopesForIntent(
                $requestType === 'IntentRequest' && is_string($intentName) ? $intentName : null
            );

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
        } catch (Throwable $exception) {
            Log::error(sprintf(
                'Alexa request failed. type=%s intent=%s access_token=%s error=%s',
                $requestTypeLabel,
                $intentLabel,
                $maskedToken,
                $exception::class
            ));

            return response()->json(AlexaResponse::make('Não consegui agora. Tenta de novo.', shouldEndSession: false));
        }
    }
}

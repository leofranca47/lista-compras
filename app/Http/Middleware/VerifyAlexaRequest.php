<?php

namespace App\Http\Middleware;

use App\Services\Alexa\RequestVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyAlexaRequest
{
    public function __construct(
        private readonly RequestVerifier $verifier,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $result = $this->verifier->verify($request);

        if (! $result->isOk()) {
            Log::warning('Alexa request rejected', ['reason' => $result->reason()]);

            return response()->json(['message' => 'Requisição inválida.'], 400);
        }

        return $next($request);
    }
}

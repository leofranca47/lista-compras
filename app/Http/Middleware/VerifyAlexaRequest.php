<?php

namespace App\Http\Middleware;

use App\Services\Alexa\RequestVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyAlexaRequest
{
    public function __construct(
        private readonly RequestVerifier $verifier,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->verifier->verify($request)) {
            return response()->json(['message' => 'Requisição inválida.'], 400);
        }

        return $next($request);
    }
}

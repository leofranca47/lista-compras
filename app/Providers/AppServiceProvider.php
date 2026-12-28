<?php

namespace App\Providers;

use App\Services\Oauth\AccessTokenResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Passport::authorizationView('vendor.passport.authorize');
        Passport::useAuthorizationServerResponseType(new AccessTokenResponse());

        Passport::tokensCan([
            'lista:read' => 'Ler sua lista de compras',
            'lista:write' => 'Adicionar, remover e marcar itens da sua lista',
        ]);

        Passport::tokensExpireIn(now()->addMinutes(60));
        Passport::refreshTokensExpireIn(now()->addYears(10));

        RateLimiter::for('alexa', function (Request $request): array {
            $perToken = (int) config('alexa.rate_limit.per_token', 60);
            $perIp = (int) config('alexa.rate_limit.per_ip', 1000);

            $payload = json_decode($request->getContent(), true);
            $accessToken = is_array($payload)
                ? data_get($payload, 'context.System.user.accessToken')
                : null;

            $tokenKey = is_string($accessToken) && trim($accessToken) !== ''
                ? 'token:'.hash('sha256', $accessToken)
                : 'anonymous:'.$request->ip();

            return [
                Limit::perMinute($perToken)->by($tokenKey),
                Limit::perMinute($perIp)->by('ip:'.$request->ip()),
            ];
        });
    }
}

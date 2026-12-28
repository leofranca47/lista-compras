<?php

namespace App\Providers;

use App\Services\Oauth\AccessTokenResponse;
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
    }
}

<?php

namespace App\Services\Alexa;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Guards\TokenGuard;

class TokenResolver
{
    public const SCOPE_READ = 'lista:read';

    public const SCOPE_WRITE = 'lista:write';

    /**
     * @var list<string>
     */
    private const MUTATION_INTENTS = [
        'AdicionarItemIntent',
        'RemoverItemIntent',
        'MarcarCompradoIntent',
    ];

    public static function mask(?string $accessToken): string
    {
        if ($accessToken === null || trim($accessToken) === '') {
            return '(ausente)';
        }

        $length = strlen($accessToken);

        if ($length <= 4) {
            return sprintf('****(len %d)', $length);
        }

        return sprintf('%s…(len %d)', substr($accessToken, 0, 4), $length);
    }

    public function resolve(?string $accessToken): ?User
    {
        if ($accessToken === null || trim($accessToken) === '') {
            return null;
        }

        $maskedToken = self::mask($accessToken);

        $guard = Auth::guard('api');

        if (! $guard instanceof TokenGuard) {
            Log::warning(sprintf('Alexa token resolution failed. access_token=%s reason=guard', $maskedToken));

            return null;
        }

        $currentUser = $guard->user();

        if ($currentUser instanceof User) {
            return $currentUser;
        }

        $originalRequest = request();
        $tokenRequest = Request::create('/api/alexa', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$accessToken,
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $guard->setRequest($tokenRequest);
        $guard->forgetUser();

        try {
            $user = $guard->user();
        } finally {
            $guard->setRequest($originalRequest);
            $guard->forgetUser();
        }

        if (! $user instanceof User) {
            Log::warning(sprintf('Alexa token resolution failed. access_token=%s reason=invalid_token', $maskedToken));

            return null;
        }

        return $user;
    }

    /**
     * @return list<string>
     */
    public function requiredScopesForIntent(?string $intentName): array
    {
        if ($intentName !== null && in_array($intentName, self::MUTATION_INTENTS, true)) {
            return [self::SCOPE_READ, self::SCOPE_WRITE];
        }

        return [self::SCOPE_READ];
    }

    /**
     * @param  list<string>  $scopes
     */
    public function hasScopes(User $user, array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if (! $user->tokenCan($scope)) {
                return false;
            }
        }

        return true;
    }
}

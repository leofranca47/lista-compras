<?php

namespace App\Services\Oauth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

class AccessTokenResponse extends BearerTokenResponse
{
    /**
     * @return array<string, string>
     */
    protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
    {
        $scopes = array_map(
            fn ($scope): string => $scope->getIdentifier(),
            $accessToken->getScopes()
        );

        return [
            'scope' => implode(' ', $scopes),
        ];
    }
}

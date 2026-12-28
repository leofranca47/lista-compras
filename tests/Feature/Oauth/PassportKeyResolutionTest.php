<?php

use App\Models\User;
use Laravel\Passport\ClientRepository;

function generatePassportTestKeyPair(): array
{
    $resource = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    expect($resource)->not->toBeFalse();

    openssl_pkey_export($resource, $privateKey);
    $details = openssl_pkey_get_details($resource);

    return [$privateKey, $details['key']];
}

function createPassportKeyResolutionClient(): array
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        name: 'Skill Alexa Key Resolution',
        redirectUris: ['https://pitangui.amazon.com/api/oauth2/callback'],
        confidential: true,
    );

    return [$client, 'https://pitangui.amazon.com/api/oauth2/callback'];
}

function passportKeyResolutionAuthorizeUrl(string $clientId, string $redirectUri): string
{
    return '/oauth/authorize?'.http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'lista:read lista:write',
        'state' => 'key-resolution-state',
    ]);
}

it('renders /oauth/authorize with keys resolved via config', function () {
    [$privateKey, $publicKey] = generatePassportTestKeyPair();

    config([
        'passport.private_key' => $privateKey,
        'passport.public_key' => $publicKey,
    ]);

    $user = User::factory()->create();
    [$client, $redirectUri] = createPassportKeyResolutionClient();

    $response = $this->actingAs($user)->get(
        passportKeyResolutionAuthorizeUrl($client->id, $redirectUri)
    );

    $response->assertOk()
        ->assertSee('Autorizar acesso');
});

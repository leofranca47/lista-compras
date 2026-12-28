<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

function createPassportSkillClient(): array
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        name: 'Skill Alexa Lista de Compras',
        redirectUris: ['https://pitangui.amazon.com/api/oauth2/callback'],
        confidential: true,
    );

    return [$client, $client->plainSecret, 'https://pitangui.amazon.com/api/oauth2/callback'];
}

it('issues access and refresh tokens through the authorization code grant', function () {
    $user = User::factory()->create();
    [$client, $secret, $redirectUri] = createPassportSkillClient();

    Passport::authorizationView(
        fn (array $parameters) => response()->json(['auth_token' => $parameters['authToken']])
    );

    $authorize = $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'lista:read lista:write',
        'state' => 'state-123',
    ]));

    $authorize->assertOk();
    $authToken = $authorize->json('auth_token');

    $approval = $this->actingAs($user)->post('/oauth/authorize', [
        'auth_token' => $authToken,
    ]);

    $approval->assertRedirect();
    $location = $approval->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith($redirectUri)
        ->and($query['code'] ?? null)->not->toBeEmpty()
        ->and($query['state'] ?? null)->toBe('state-123');

    $tokenResponse = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'client_secret' => $secret,
        'redirect_uri' => $redirectUri,
        'code' => $query['code'],
    ]);

    $tokenResponse->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('expires_in', 3600)
        ->assertJsonStructure(['access_token', 'refresh_token', 'scope']);

    expect($tokenResponse->json('access_token'))->not->toBeEmpty()
        ->and($tokenResponse->json('refresh_token'))->not->toBeEmpty()
        ->and($tokenResponse->json('scope'))->toContain('lista:read')
        ->and($tokenResponse->json('scope'))->toContain('lista:write');

    $accessToken = $tokenResponse->json('access_token');

    $guard = Auth::guard('api');
    $guard->setRequest(Request::create('/', 'GET', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$accessToken,
    ]));
    $guard->forgetUser();

    $resolved = $guard->user();

    expect($resolved)->not->toBeNull()
        ->and($resolved->id)->toBe($user->id)
        ->and($resolved->tokenCan('lista:read'))->toBeTrue()
        ->and($resolved->tokenCan('lista:write'))->toBeTrue();
});

it('refreshes an access token with the refresh token', function () {
    $user = User::factory()->create();
    [$client, $secret, $redirectUri] = createPassportSkillClient();

    Passport::authorizationView(
        fn (array $parameters) => response()->json(['auth_token' => $parameters['authToken']])
    );

    $authorize = $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'lista:read lista:write',
        'state' => 'state-refresh',
    ]));

    $approval = $this->actingAs($user)->post('/oauth/authorize', [
        'auth_token' => $authorize->json('auth_token'),
    ]);

    parse_str((string) parse_url((string) $approval->headers->get('Location'), PHP_URL_QUERY), $query);

    $tokenResponse = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'client_secret' => $secret,
        'redirect_uri' => $redirectUri,
        'code' => $query['code'],
    ]);

    $refreshResponse = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $client->id,
        'client_secret' => $secret,
        'refresh_token' => $tokenResponse->json('refresh_token'),
    ]);

    $refreshResponse->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('expires_in', 3600)
        ->assertJsonStructure(['access_token', 'refresh_token']);

    expect($refreshResponse->json('access_token'))->not->toBeEmpty();
});

it('does not resolve an invalid access token', function () {
    $guard = Auth::guard('api');
    $guard->setRequest(Request::create('/', 'GET', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer token-invalido',
    ]));
    $guard->forgetUser();

    expect($guard->user())->toBeNull();
});

it('keeps the web session guard as the default authentication guard', function () {
    expect(config('auth.defaults.guard'))->toBe('web')
        ->and(config('auth.guards.web.driver'))->toBe('session')
        ->and(config('auth.guards.api.driver'))->toBe('passport');
});

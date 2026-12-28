<?php

use App\Livewire\User\ConnectedDevices;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Livewire\Livewire;
use Tests\Support\AlexaRequestFactory;

beforeEach(function () {
    config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID]);
    Cache::flush();
    AlexaRequestFactory::fakeCertificateChain();
});

function connectedDevicesSkillClient(): array
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        name: 'Skill Alexa Minha Lista de Compras',
        redirectUris: ['https://pitangui.amazon.com/api/oauth2/callback'],
        confidential: true,
    );

    return [$client, $client->plainSecret, 'https://pitangui.amazon.com/api/oauth2/callback'];
}

function issueConnectedDevicesToken(User $user, $client, string $secret, string $redirectUri): string
{
    Passport::authorizationView(
        fn (array $parameters) => response()->json(['auth_token' => $parameters['authToken']])
    );

    $authorize = test()->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'lista:read lista:write',
        'state' => 'state-devices',
    ]));

    $approval = test()->actingAs($user)->post('/oauth/authorize', [
        'auth_token' => $authorize->json('auth_token'),
    ]);

    parse_str((string) parse_url((string) $approval->headers->get('Location'), PHP_URL_QUERY), $query);

    $tokenResponse = test()->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'client_secret' => $secret,
        'redirect_uri' => $redirectUri,
        'code' => $query['code'] ?? '',
    ]);

    $tokenResponse->assertOk();

    return (string) $tokenResponse->json('access_token');
}

it('lists only active tokens belonging to the logged-in user', function () {
    [$client, $secret, $redirectUri] = connectedDevicesSkillClient();

    $owner = User::factory()->create();
    $other = User::factory()->create();

    issueConnectedDevicesToken($owner, $client, $secret, $redirectUri);
    issueConnectedDevicesToken($other, $client, $secret, $redirectUri);

    $ownerToken = Token::where('user_id', $owner->id)->firstOrFail();
    $otherToken = Token::where('user_id', $other->id)->firstOrFail();

    $this->actingAs($owner);

    $component = Livewire::test(ConnectedDevices::class)
        ->assertStatus(200)
        ->assertViewIs('livewire.user.connected-devices')
        ->assertSee('Skill Alexa Minha Lista de Compras')
        ->assertSee('Revogar')
        ->assertDontSee($otherToken->id);

    $tokens = $component->viewData('tokens');

    expect($tokens)->toHaveCount(1)
        ->and($tokens->first()->id)->toBe($ownerToken->id);
});

it('revokes only a token owned by the logged-in user', function () {
    [$client, $secret, $redirectUri] = connectedDevicesSkillClient();

    $owner = User::factory()->create();
    $other = User::factory()->create();

    issueConnectedDevicesToken($owner, $client, $secret, $redirectUri);
    issueConnectedDevicesToken($other, $client, $secret, $redirectUri);

    $otherToken = Token::where('user_id', $other->id)->firstOrFail();

    $this->actingAs($owner);

    Livewire::test(ConnectedDevices::class)
        ->call('revoke', $otherToken->id);

    expect($otherToken->refresh()->revoked)->toBeFalse();
});

it('revokes a token, removes it from the listing and invalidates the token on the Alexa endpoint', function () {
    [$client, $secret, $redirectUri] = connectedDevicesSkillClient();

    $owner = User::factory()->create();
    $accessToken = issueConnectedDevicesToken($owner, $client, $secret, $redirectUri);

    $token = Token::where('user_id', $owner->id)->firstOrFail();

    $this->actingAs($owner);

    Livewire::test(ConnectedDevices::class)
        ->assertSee('Skill Alexa Minha Lista de Compras')
        ->call('revoke', $token->id)
        ->assertDontSee('Skill Alexa Minha Lista de Compras')
        ->assertSee('Nenhum dispositivo conectado');

    expect($token->refresh()->revoked)->toBeTrue();

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent', [], $accessToken);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertStatus(401)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');
});

it('shows a confirmation dialog before revoking a token', function () {
    [$client, $secret, $redirectUri] = connectedDevicesSkillClient();

    $owner = User::factory()->create();
    issueConnectedDevicesToken($owner, $client, $secret, $redirectUri);

    $token = Token::where('user_id', $owner->id)->firstOrFail();

    $this->actingAs($owner);

    Livewire::test(ConnectedDevices::class)
        ->call('confirmRevoke', $token->id)
        ->assertDispatched('tallstackui:dialog', function (string $event, array $params) use ($token) {
            return $event === 'tallstackui:dialog'
                && $params['type'] === 'question'
                && ($params['options']['confirm']['method'] ?? null) === 'revoke'
                && ($params['options']['confirm']['params'] ?? null) === $token->id;
        });

    expect($token->refresh()->revoked)->toBeFalse();
});

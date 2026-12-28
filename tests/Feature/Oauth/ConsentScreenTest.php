<?php

use App\Models\User;
use Laravel\Passport\ClientRepository;

function createConsentClient(): array
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        name: 'Skill Alexa Minha Lista',
        redirectUris: ['https://pitangui.amazon.com/api/oauth2/callback'],
        confidential: true,
    );

    return [$client, 'https://pitangui.amazon.com/api/oauth2/callback'];
}

function authorizeUrlFor(string $clientId, string $redirectUri, string $state = 'consent-state'): string
{
    return '/oauth/authorize?'.http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'lista:read lista:write',
        'state' => $state,
    ]);
}

function extractAuthToken(string $html): string
{
    preg_match('/name="auth_token" value="([^"]+)"/', $html, $matches);

    return $matches[1] ?? '';
}

it('renders the consent screen in Brazilian Portuguese with client and scopes', function () {
    $user = User::factory()->create();
    [$client, $redirectUri] = createConsentClient();

    $response = $this->actingAs($user)->get(authorizeUrlFor($client->id, $redirectUri));

    $response->assertOk()
        ->assertSee('Lista de Compras')
        ->assertSee('Autorizar acesso')
        ->assertSee('Skill Alexa Minha Lista')
        ->assertSee('Ler sua lista de compras')
        ->assertSee('Adicionar, remover e marcar itens da sua lista')
        ->assertSee('lista:read')
        ->assertSee('lista:write')
        ->assertSee('Autorizar')
        ->assertSee('Negar');

    expect(extractAuthToken($response->getContent()))->not->toBeEmpty();
});

it('returns access_denied to the redirect URI when the user denies the authorization', function () {
    $user = User::factory()->create();
    [$client, $redirectUri] = createConsentClient();

    $screen = $this->actingAs($user)->get(authorizeUrlFor($client->id, $redirectUri, 'deny-state'));
    $authToken = extractAuthToken($screen->getContent());

    $deny = $this->actingAs($user)->delete('/oauth/authorize', [
        'auth_token' => $authToken,
    ]);

    $deny->assertRedirect();
    $location = (string) $deny->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith($redirectUri)
        ->and($query['error'] ?? null)->toBe('access_denied')
        ->and($query['state'] ?? null)->toBe('deny-state');
});

it('returns an authorization code to the redirect URI when the user approves', function () {
    $user = User::factory()->create();
    [$client, $redirectUri] = createConsentClient();

    $screen = $this->actingAs($user)->get(authorizeUrlFor($client->id, $redirectUri, 'approve-state'));
    $authToken = extractAuthToken($screen->getContent());

    $approve = $this->actingAs($user)->post('/oauth/authorize', [
        'auth_token' => $authToken,
    ]);

    $approve->assertRedirect();
    $location = (string) $approve->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith($redirectUri)
        ->and($query['code'] ?? null)->not->toBeEmpty()
        ->and($query['state'] ?? null)->toBe('approve-state');
});

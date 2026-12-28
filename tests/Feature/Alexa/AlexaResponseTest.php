<?php

use App\Services\Alexa\AlexaResponse;
use App\Services\Alexa\Speech;

it('builds a valid v1.0 envelope with SSML output speech', function () {
    $envelope = AlexaResponse::make('Olá, mundo!');

    expect($envelope['version'])->toBe('1.0')
        ->and($envelope['response']['outputSpeech']['type'])->toBe('SSML')
        ->and($envelope['response']['outputSpeech']['ssml'])->toBe('<speak>Olá, mundo!</speak>')
        ->and($envelope['response']['shouldEndSession'])->toBeFalse();
});

it('includes a reprompt and a simple card when requested', function () {
    $envelope = AlexaResponse::make(
        text: 'Item adicionado.',
        shouldEndSession: false,
        reprompt: 'Posso ajudar em algo mais?',
        card: AlexaResponse::simpleCard('Lista', 'Item adicionado.'),
    );

    expect($envelope['response']['reprompt']['outputSpeech']['ssml'])
        ->toBe('<speak>Posso ajudar em algo mais?</speak>')
        ->and($envelope['response']['card'])->toBe([
            'type' => 'Simple',
            'title' => 'Lista',
            'content' => 'Item adicionado.',
        ]);
});

it('builds a LinkAccount card envelope for account linking', function () {
    $envelope = AlexaResponse::linkAccount();

    expect($envelope['version'])->toBe('1.0')
        ->and($envelope['response']['card'])->toBe(['type' => 'LinkAccount'])
        ->and($envelope['response']['shouldEndSession'])->toBeTrue()
        ->and($envelope['response']['outputSpeech']['ssml'])->toContain('vincular sua conta');
});

it('sets shouldEndSession true for Stop and false for Help and item addition', function () {
    expect(AlexaResponse::stop()['response']['shouldEndSession'])->toBeTrue()
        ->and(AlexaResponse::help()['response']['shouldEndSession'])->toBeFalse()
        ->and(AlexaResponse::make('Adicionei 1 arroz à sua lista.')['response']['shouldEndSession'])->toBeFalse()
        ->and(AlexaResponse::welcome()['response']['shouldEndSession'])->toBeFalse()
        ->and(AlexaResponse::fallback()['response']['shouldEndSession'])->toBeFalse();
});

it('returns a SessionEnded envelope without outputSpeech', function () {
    $envelope = AlexaResponse::sessionEnded();

    expect($envelope['version'])->toBe('1.0')
        ->and($envelope)->not->toHaveKey('response.outputSpeech')
        ->and($envelope['response'])->not->toHaveKey('outputSpeech')
        ->and($envelope['response']['shouldEndSession'])->toBeTrue();
});

it('never exposes internal data keys in any envelope', function () {
    $envelopes = [
        AlexaResponse::make('Teste'),
        AlexaResponse::linkAccount(),
        AlexaResponse::welcome(),
        AlexaResponse::help(),
        AlexaResponse::stop(),
        AlexaResponse::fallback(),
        AlexaResponse::sessionEnded(),
    ];

    $allowedResponseKeys = [
        'outputSpeech', 'card', 'reprompt', 'shouldEndSession',
    ];

    foreach ($envelopes as $envelope) {
        expect(array_keys($envelope))->toBe(['version', 'response']);

        foreach (array_keys($envelope['response']) as $key) {
            expect($allowedResponseKeys)->toContain($key);
        }

        $json = json_encode($envelope);

        expect($json)->not->toContain('stack')
            ->and($json)->not->toContain('trace')
            ->and($json)->not->toContain('SQL')
            ->and($json)->not->toContain('exception');
    }
});

it('centralizes the Portuguese speech strings', function () {
    expect(Speech::welcome())->toContain('lista de compras')
        ->and(Speech::help())->toContain('adicionar')
        ->and(Speech::stop())->toContain('Até logo')
        ->and(Speech::fallback())->toContain('não entendi')
        ->and(Speech::itemAdded('arroz', 2))->toContain('Adicionei 2')
        ->and(Speech::itemAdded('arroz', 2))->toContain('arroz')
        ->and(Speech::itemMerged('arroz', 2, 3))->toContain('já estava')
        ->and(Speech::listItems([['product' => 'ARROZ', 'quantity' => 2]], 3))->toContain('e mais 3 itens');
});

it('cites the new invocation in welcome, help, fallback and linkAccount speeches', function () {
    $invocation = 'minha lista l. g. f.';

    expect(Speech::welcome())->toContain($invocation)
        ->and(Speech::help())->toContain($invocation)
        ->and(Speech::fallback())->toContain($invocation)
        ->and(Speech::linkAccount())->toContain($invocation);
});

it('never contains the exact old invocation phrase in Speech.php', function () {
    $contents = (string) file_get_contents(app_path('Services/Alexa/Speech.php'));

    expect(mb_strtolower($contents))->not->toContain('minha lista de compras');
});

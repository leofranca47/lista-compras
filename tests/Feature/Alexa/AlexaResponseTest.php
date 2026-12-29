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

it('escapes special characters in SSML output speech', function () {
    $envelope = AlexaResponse::make('Item "pão" & <ovos>');

    expect($envelope['response']['outputSpeech']['ssml'])
        ->toBe('<speak>Item &quot;pão&quot; &amp; &lt;ovos&gt;</speak>');
});

it('builds a LinkAccount card envelope for account linking', function () {
    $envelope = AlexaResponse::linkAccount();

    expect($envelope['version'])->toBe('1.0')
        ->and($envelope['response']['card'])->toBe(['type' => 'LinkAccount'])
        ->and($envelope['response']['shouldEndSession'])->toBeTrue()
        ->and($envelope['response']['outputSpeech']['ssml'])->toContain('vincular sua conta')
        ->and($envelope['response']['outputSpeech']['ssml'])->toContain('Despensa certa');
});

it('uses the short welcome with reprompt and keeps the session open', function () {
    $envelope = AlexaResponse::welcome();

    expect($envelope['response']['outputSpeech']['ssml'])
        ->toBe('<speak>Despensa certa. O que quer adicionar?</speak>')
        ->and($envelope['response']['reprompt']['outputSpeech']['ssml'])
        ->toBe('<speak>Pode falar o item.</speak>')
        ->and($envelope['response']['shouldEndSession'])->toBeFalse();
});

it('uses the exact help literal from RF-02 and keeps the session open', function () {
    $envelope = AlexaResponse::help();

    expect($envelope['response']['outputSpeech']['ssml'])
        ->toBe('<speak>Você pode dizer: adicione leite, ou adicione pão, batata e ovos. Também posso listar, remover e marcar como comprado.</speak>')
        ->and($envelope['response']['shouldEndSession'])->toBeFalse();
});

it('sets shouldEndSession true for Stop with the short farewell', function () {
    $envelope = AlexaResponse::stop();

    expect($envelope['response']['outputSpeech']['ssml'])
        ->toBe('<speak>Até logo.</speak>')
        ->and($envelope['response']['shouldEndSession'])->toBeTrue();
});

it('sets shouldEndSession false for Help, item addition and fallback', function () {
    expect(AlexaResponse::help()['response']['shouldEndSession'])->toBeFalse()
        ->and(AlexaResponse::make('Adicionei 1 arroz à lista.')['response']['shouldEndSession'])->toBeFalse()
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

it('centralizes the new Portuguese speech strings', function () {
    expect(Speech::welcome())->toBe('Despensa certa. O que quer adicionar?')
        ->and(Speech::welcomeReprompt())->toBe('Pode falar o item.')
        ->and(Speech::help())->toBe('Você pode dizer: adicione leite, ou adicione pão, batata e ovos. Também posso listar, remover e marcar como comprado.')
        ->and(Speech::stop())->toBe('Até logo.')
        ->and(Speech::fallback())->toContain('Não entendi')
        ->and(Speech::itemAdded('leite', null))->toBe('Adicionei leite à lista.')
        ->and(Speech::itemAdded('arroz', 2, 'pacote'))->toBe('Adicionei 2 pacotes de arroz à lista.')
        ->and(Speech::itemAlreadyOnList('leite'))->toBe('Leite já estava na lista.')
        ->and(Speech::itemUpdated('leite', 5))->toBe('Atualizei leite para 5.')
        ->and(Speech::addedList(['pão', 'batata', 'ovos']))->toBe('Adicionei pão, batata e ovos à lista.')
        ->and(Speech::alreadyOnList(['pão']))->toBe('Pão já estava na lista.')
        ->and(Speech::alreadyOnList(['pão', 'batata']))->toBe('Pão e batata já estavam na lista.')
        ->and(Speech::removedList(['pão', 'leite']))->toBe('Removi pão e leite da lista.')
        ->and(Speech::notFoundList(['arroz', 'leite']))->toBe('Arroz e leite não estavam na lista.')
        ->and(Speech::markedList(['pão', 'leite']))->toBe('Marquei pão e leite como comprado.')
        ->and(Speech::itemAlreadyPurchased('pão'))->toBe('Pão já estava comprado.');
});

it('formats listItems with Portuguese enumeration and remaining summary', function () {
    $items = [
        ['product' => 'PÃO', 'quantity' => 1],
        ['product' => 'BATATA', 'quantity' => 2],
        ['product' => 'OVOS', 'quantity' => 20],
    ];

    $speech = Speech::listItems($items, 3);

    expect($speech)->toContain('Pão')
        ->and($speech)->toContain('2 Batata')
        ->and($speech)->toContain('20 Ovos')
        ->and($speech)->toContain('e mais 3 itens')
        ->and(Speech::listItems([], 0))->toBe('Sua lista está vazia.');
});

it('never produces the old invocation phrase in any Speech method', function () {
    $reflection = new ReflectionClass(Speech::class);
    $invocation = 'minha lista l. g. f.';

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getDeclaringClass()->getName() !== Speech::class) {
            continue;
        }

        $arguments = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';

            $arguments[] = match ($typeName) {
                'string' => 'item',
                'int' => 1,
                'array' => ['item'],
                'iterable' => [['product' => 'ITEM', 'quantity' => 1]],
                default => null,
            };
        }

        $output = (string) $method->invokeArgs(null, $arguments);

        expect(mb_strtolower($output))->not->toContain($invocation);
    }
});

it('never contains the exact old invocation phrase in Speech.php', function () {
    $contents = (string) file_get_contents(app_path('Services/Alexa/Speech.php'));

    expect(mb_strtolower($contents))->not->toContain('minha lista de compras')
        ->and(mb_strtolower($contents))->not->toContain('minha lista l. g. f.');
});

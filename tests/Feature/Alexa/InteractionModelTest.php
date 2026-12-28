<?php

it('defines the new invocation name and keeps the eight intents', function () {
    $contents = (string) file_get_contents(base_path('resources/skill/interaction-model.json'));
    $model = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    $languageModel = $model['interactionModel']['languageModel'];

    expect($languageModel['invocationName'])->toBe('minha lista l. g. f.');

    $intentNames = array_column($languageModel['intents'], 'name');

    expect($intentNames)->toHaveCount(8)
        ->and($intentNames)->toContain(
            'AdicionarItemIntent',
            'ListarItensIntent',
            'RemoverItemIntent',
            'MarcarCompradoIntent',
            'AMAZON.HelpIntent',
            'AMAZON.StopIntent',
            'AMAZON.CancelIntent',
            'AMAZON.FallbackIntent',
        );
});

it('uses a single item slot of type AMAZON.SearchQuery on AdicionarItemIntent', function () {
    $model = json_decode(
        (string) file_get_contents(base_path('resources/skill/interaction-model.json')),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    $intents = $model['interactionModel']['languageModel']['intents'];
    $addIntent = collect($intents)->firstWhere('name', 'AdicionarItemIntent');

    expect($addIntent['slots'])->toHaveCount(1)
        ->and($addIntent['slots'][0]['name'])->toBe('item')
        ->and($addIntent['slots'][0]['type'])->toBe('AMAZON.SearchQuery');
});

it('removes quantidade, unidade and LISTA_UNIDADE from the interaction model', function () {
    $contents = (string) file_get_contents(base_path('resources/skill/interaction-model.json'));
    $model = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    $languageModel = $model['interactionModel']['languageModel'];

    foreach ($languageModel['intents'] as $intent) {
        $slotNames = array_column($intent['slots'] ?? [], 'name');

        expect($slotNames)->not->toContain('quantidade')
            ->and($slotNames)->not->toContain('unidade');

        foreach ($intent['samples'] ?? [] as $sample) {
            expect($sample)->not->toContain('{quantidade}')
                ->and($sample)->not->toContain('{unidade}');
        }
    }

    $typeNames = array_column($languageModel['types'] ?? [], 'name');

    expect($typeNames)->not->toContain('LISTA_UNIDADE')
        ->and($contents)->not->toContain('LISTA_UNIDADE')
        ->and(mb_strtolower($contents))->not->toContain('minha lista de compras');
});

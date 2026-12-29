<?php

use App\Services\Alexa\ItemTextSplitter;

it('splits comma separated items', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split('1 pão, 1 batata, 20 ovos'))
        ->toBe(['1 pão', '1 batata', '20 ovos']);
});

it('splits items joined by e', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split('pão, batata e ovos'))
        ->toBe(['pão', 'batata', 'ovos']);
});

it('keeps a compound product with de intact', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split('pão de queijo'))
        ->toBe(['pão de queijo']);
});

it('removes duplicate products preserving the first occurrence', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split('leite, leite'))
        ->toBe(['leite']);
});

it('discards empty comma segments', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split('pão,, batata'))
        ->toBe(['pão', 'batata']);
});

it('always splits on e even inside product names', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split('alho e óleo'))
        ->toBe(['alho', 'óleo']);
});

it('deduplicates by normalized product keeping the first quantity', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split('2 pães e 3 pães'))
        ->toBe(['2 pães']);
});

it('returns an empty list for a separators-only slot', function () {
    $splitter = new ItemTextSplitter(new App\Services\Alexa\QuantityUnitExtractor());

    expect($splitter->split(', , e'))->toBe([]);
});

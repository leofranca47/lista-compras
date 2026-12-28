<?php

use App\Services\Alexa\QuantityUnitExtractor;

beforeEach(function () {
    $this->extractor = new QuantityUnitExtractor();
});

it('extracts a digit quantity and singular unit from "2 pacotes de arroz"', function () {
    expect($this->extractor->extract('2 pacotes de arroz'))->toBe([
        'quantity' => 2,
        'unit' => 'pacote',
        'product' => 'arroz',
    ]);
});

it('extracts a spelled-out quantity and kg unit from "dois quilos de arroz"', function () {
    expect($this->extractor->extract('dois quilos de arroz'))->toBe([
        'quantity' => 2,
        'unit' => 'kg',
        'product' => 'arroz',
    ]);
});

it('extracts "três dúzias de ovo" as 3 dúzias of ovo', function () {
    expect($this->extractor->extract('três dúzias de ovo'))->toBe([
        'quantity' => 3,
        'unit' => 'dúzia',
        'product' => 'ovo',
    ]);
});

it('extracts feminine quantity and keeps the accented product in "duas garrafas de água"', function () {
    expect($this->extractor->extract('duas garrafas de água'))->toBe([
        'quantity' => 2,
        'unit' => 'garrafa',
        'product' => 'água',
    ]);
});

it('extracts a compound quantity and kg abbreviation from "vinte e dois kgs de arroz"', function () {
    expect($this->extractor->extract('vinte e dois kgs de arroz'))->toBe([
        'quantity' => 22,
        'unit' => 'kg',
        'product' => 'arroz',
    ]);
});

it('falls back to the whole text as product when nothing matches', function () {
    expect($this->extractor->extract('arroz'))->toBe([
        'quantity' => null,
        'unit' => null,
        'product' => 'arroz',
    ]);
});

it('treats the remaining word as product when quantity and unit consume the whole text', function () {
    expect($this->extractor->extract('um pacote'))->toBe([
        'quantity' => 1,
        'unit' => null,
        'product' => 'pacote',
    ]);
});

it('maps "meio quilo de arroz" to quantity 1 keeping the kg unit', function () {
    expect($this->extractor->extract('meio quilo de arroz'))->toBe([
        'quantity' => 1,
        'unit' => 'kg',
        'product' => 'arroz',
    ]);
});

it('accepts units without accents and in plural', function () {
    expect($this->extractor->extract('duzia de ovos'))->toBe([
        'quantity' => null,
        'unit' => null,
        'product' => 'duzia de ovos',
    ]);
});

it('accepts "duas duzias de ovos" without accents', function () {
    expect($this->extractor->extract('duas duzias de ovos'))->toBe([
        'quantity' => 2,
        'unit' => 'dúzia',
        'product' => 'ovos',
    ]);
});

it('extracts compound spelled-out numbers up to one hundred', function () {
    expect($this->extractor->extract('vinte e nove pacotes de feijão'))->toBe([
        'quantity' => 29,
        'unit' => 'pacote',
        'product' => 'feijão',
    ])->and($this->extractor->extract('cem litros de leite'))->toBe([
        'quantity' => 100,
        'unit' => 'litro',
        'product' => 'leite',
    ]);
});

it('rounds decimal digit quantities and applies the minimum of 1', function () {
    expect($this->extractor->extract('2,5 litros de leite'))->toBe([
        'quantity' => 3,
        'unit' => 'litro',
        'product' => 'leite',
    ])->and($this->extractor->extract('0,5 quilo de arroz'))->toBe([
        'quantity' => 1,
        'unit' => 'kg',
        'product' => 'arroz',
    ]);
});

it('is case and accent insensitive when matching the unit', function () {
    expect($this->extractor->extract('3 CAIXAS de LEITE'))->toBe([
        'quantity' => 3,
        'unit' => 'caixa',
        'product' => 'LEITE',
    ]);
});

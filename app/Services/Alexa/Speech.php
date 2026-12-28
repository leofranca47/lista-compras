<?php

namespace App\Services\Alexa;

class Speech
{
    public static function welcome(): string
    {
        return 'Olá! Eu sou a skill minha lista l. g. f. Você pode adicionar itens, como adicionar dois pacotes de arroz, ou pedir para ler sua lista de compras.';
    }

    public static function help(): string
    {
        return 'Você pode adicionar itens dizendo, por exemplo, adicione arroz, ou pedir para ler sua lista de compras. Para começar, diga minha lista l. g. f.';
    }

    public static function stop(): string
    {
        return 'Até logo! Sua lista de compras está salva.';
    }

    public static function fallback(): string
    {
        return 'Desculpe, não entendi. Diga minha lista l. g. f. para adicionar itens ou pedir para ler sua lista de compras.';
    }

    public static function linkAccount(): string
    {
        return 'Você precisa vincular sua conta no aplicativo da Alexa para usar a skill minha lista l. g. f.';
    }

    public static function missingItem(): string
    {
        return 'Qual item você quer adicionar? Diga, por exemplo, adicionar arroz.';
    }

    public static function itemAdded(string $item, int $quantity, ?string $unit = null): string
    {
        if ($unit !== null && trim($unit) !== '') {
            return sprintf(
                'Adicionei %d %s de %s à sua lista.',
                $quantity,
                self::pluralizeUnit($unit, $quantity),
                $item
            );
        }

        return sprintf(
            'Adicionei %d %s de %s à sua lista.',
            $quantity,
            $quantity === 1 ? 'unidade' : 'unidades',
            $item
        );
    }

    public static function itemMerged(string $item, int $added, int $total, ?string $unit = null): string
    {
        if ($unit !== null && trim($unit) !== '') {
            return sprintf(
                'O item %s já estava na sua lista. Somei %d %s, totalizando %d.',
                $item,
                $added,
                self::pluralizeUnit($unit, $added),
                $total
            );
        }

        return sprintf(
            'O item %s já estava na sua lista. Somei %d %s, totalizando %d %s.',
            $item,
            $added,
            $added === 1 ? 'unidade' : 'unidades',
            $total,
            $total === 1 ? 'unidade' : 'unidades'
        );
    }

    /**
     * @param  iterable<int, mixed>  $items
     */
    public static function listItems(iterable $items, int $remaining = 0): string
    {
        $parts = [];

        foreach ($items as $item) {
            $product = (string) data_get($item, 'product', '');
            $quantity = (int) data_get($item, 'quantity', 0);
            $parts[] = sprintf('%d %s', $quantity, $product);
        }

        if ($parts === []) {
            return 'Sua lista de compras está vazia.';
        }

        if ($remaining > 0) {
            return sprintf(
                'Na sua lista você tem: %s; e mais %d %s.',
                implode(', ', $parts),
                $remaining,
                $remaining === 1 ? 'item' : 'itens'
            );
        }

        return sprintf('Na sua lista você tem: %s.', implode(', ', $parts));
    }

    public static function missingItemToRemove(): string
    {
        return 'Qual item você quer remover? Diga, por exemplo, remover arroz.';
    }

    public static function missingItemToMark(): string
    {
        return 'Qual item você quer marcar como comprado? Diga, por exemplo, marcar arroz como comprado.';
    }

    public static function itemRemoved(string $item): string
    {
        return sprintf('Removi %s da sua lista.', $item);
    }

    public static function itemAlreadyPurchased(string $item): string
    {
        return sprintf('%s já está marcado como comprado na sua lista.', $item);
    }

    public static function itemMarkedAsPurchased(string $item): string
    {
        return sprintf('Marquei %s como comprado na sua lista.', $item);
    }

    public static function itemNotFound(string $item): string
    {
        return sprintf('Não encontrei %s na sua lista.', $item);
    }

    private static function pluralizeUnit(string $unit, int $quantity): string
    {
        $unit = trim($unit);

        if ($quantity === 1) {
            return $unit;
        }

        $lower = mb_strtolower($unit);

        if (in_array($lower, ['kg', 'g', 'l', 'ml'], true) || str_ends_with($lower, 's')) {
            return $unit;
        }

        return $unit.'s';
    }
}

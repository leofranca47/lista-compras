<?php

namespace App\Services\Alexa;

class Speech
{
    public static function welcome(): string
    {
        return 'Despensa certa. O que quer adicionar?';
    }

    public static function welcomeReprompt(): string
    {
        return 'Pode falar o item.';
    }

    public static function help(): string
    {
        return 'Você pode dizer: adicione leite, ou adicione pão, batata e ovos. Também posso listar, remover e marcar como comprado.';
    }

    public static function stop(): string
    {
        return 'Até logo.';
    }

    public static function fallback(): string
    {
        return 'Não entendi. Você pode dizer: adicione leite, ou adicione pão, batata e ovos.';
    }

    public static function linkAccount(): string
    {
        return 'Você precisa vincular sua conta no aplicativo da Alexa para usar a Despensa certa.';
    }

    public static function missingItem(): string
    {
        return 'Qual item você quer adicionar? Diga, por exemplo, adicione arroz.';
    }

    public static function missingItemToRemove(): string
    {
        return 'Qual item você quer remover? Diga, por exemplo, remova arroz.';
    }

    public static function missingItemToMark(): string
    {
        return 'Qual item você quer marcar como comprado? Diga, por exemplo, marque arroz como comprado.';
    }

    public static function itemAdded(string $item, ?int $quantity, ?string $unit = null): string
    {
        $name = self::lower($item);

        if ($quantity === null) {
            return sprintf('Adicionei %s à lista.', $name);
        }

        if ($unit !== null && trim($unit) !== '') {
            return sprintf(
                'Adicionei %d %s de %s à lista.',
                $quantity,
                self::pluralizeUnit($unit, $quantity),
                $name
            );
        }

        return sprintf('Adicionei %d %s à lista.', $quantity, $name);
    }

    public static function itemAlreadyOnList(string $item): string
    {
        return sprintf('%s já estava na lista.', self::capitalizeFirst($item));
    }

    public static function itemUpdated(string $item, int $quantity): string
    {
        return sprintf('Atualizei %s para %d.', self::lower($item), $quantity);
    }

    /**
     * @param  array<int, string>  $names
     */
    public static function addedList(array $names): string
    {
        return sprintf('Adicionei %s à lista.', self::joinList($names));
    }

    /**
     * @param  array<int, string>  $items
     */
    public static function alreadyOnList(array $items): string
    {
        $names = self::joinList($items);
        $verb = count($items) > 1 ? 'estavam' : 'estava';

        return sprintf('%s já %s na lista.', self::capitalizeFirst($names), $verb);
    }

    /**
     * @param  array<int, string>  $names
     */
    public static function removedList(array $names): string
    {
        return sprintf('Removi %s da lista.', self::joinList($names));
    }

    /**
     * @param  array<int, string>  $items
     */
    public static function notFoundList(array $items): string
    {
        $names = self::joinList($items);
        $verb = count($items) > 1 ? 'estavam' : 'estava';

        return sprintf('%s não %s na lista.', self::capitalizeFirst($names), $verb);
    }

    /**
     * @param  array<int, string>  $names
     */
    public static function markedList(array $names): string
    {
        return sprintf('Marquei %s como comprado.', self::joinList($names));
    }

    public static function itemAlreadyPurchased(string $item): string
    {
        return sprintf('%s já estava comprado.', self::capitalizeFirst($item));
    }

    public static function itemRemoved(string $item): string
    {
        return sprintf('Removi %s da lista.', self::lower($item));
    }

    public static function itemNotFound(string $item): string
    {
        return sprintf('%s não estava na lista.', self::capitalizeFirst($item));
    }

    public static function itemMarkedAsPurchased(string $item): string
    {
        return sprintf('Marquei %s como comprado.', self::lower($item));
    }

    /**
     * @param  iterable<int, mixed>  $items
     */
    public static function listItems(iterable $items, int $remaining = 0): string
    {
        $parts = [];

        foreach ($items as $item) {
            $product = self::capitalizeFirst((string) data_get($item, 'product', ''));
            $quantity = (int) data_get($item, 'quantity', 0);
            $parts[] = $quantity > 1 ? sprintf('%d %s', $quantity, $product) : $product;
        }

        if ($parts === []) {
            return 'Sua lista está vazia.';
        }

        $list = self::joinViews($parts);

        if ($remaining > 0) {
            return sprintf(
                'Na sua lista: %s; e mais %d %s.',
                $list,
                $remaining,
                $remaining === 1 ? 'item' : 'itens'
            );
        }

        return sprintf('Na sua lista: %s.', $list);
    }

    private static function lower(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private static function capitalizeFirst(string $value): string
    {
        $value = self::lower($value);

        if ($value === '') {
            return $value;
        }

        return mb_strtoupper(mb_substr($value, 0, 1)).mb_substr($value, 1);
    }

    /**
     * @param  array<int, string>  $values
     */
    private static function joinList(array $values): string
    {
        $parts = [];

        foreach ($values as $value) {
            $normalized = self::lower($value);

            if ($normalized !== '') {
                $parts[] = $normalized;
            }
        }

        return self::joinViews($parts);
    }

    /**
     * @param  array<int, string>  $parts
     */
    private static function joinViews(array $parts): string
    {
        $count = count($parts);

        if ($count === 0) {
            return '';
        }

        if ($count === 1) {
            return $parts[0];
        }

        if ($count === 2) {
            return $parts[0].' e '.$parts[1];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' e '.$last;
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

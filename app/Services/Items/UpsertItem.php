<?php

namespace App\Services\Items;

use App\Models\Item;
use App\Models\User;
use InvalidArgumentException;

class UpsertItem
{
    /**
     * @return array{item: Item, isNew: bool}
     */
    public function handle(
        User $user,
        string $product,
        int $quantity,
        string $source = 'web',
        ?string $originalText = null,
        ?string $unit = null,
        string $mode = 'merge',
    ): array {
        if (! in_array($mode, ['merge', 'set'], true)) {
            throw new InvalidArgumentException("Invalid upsert mode: {$mode}");
        }

        $normalizedProduct = mb_strtoupper(trim($product));

        $item = Item::whereProduct($normalizedProduct)
            ->whereUserId($user->id)
            ->first();

        $isNew = $item === null;

        if ($isNew) {
            $item = Item::create([
                'product' => $normalizedProduct,
                'quantity' => max(1, $quantity),
                'user_id' => $user->id,
                'source' => $source,
                'original_text' => $originalText,
                'unit' => $unit,
            ]);
        } elseif ($mode === 'set') {
            $item->update([
                'quantity' => max(1, $quantity),
                'unit' => $unit,
            ]);
        } else {
            $item->update([
                'quantity' => $item->quantity + max(1, $quantity),
            ]);
        }

        return [
            'item' => $item->refresh(),
            'isNew' => $isNew,
        ];
    }

    /**
     * @return array{item: Item, isNew: bool}
     */
    public function __invoke(
        User $user,
        string $product,
        int $quantity,
        string $source = 'web',
        ?string $originalText = null,
        ?string $unit = null,
        string $mode = 'merge',
    ): array {
        return $this->handle($user, $product, $quantity, $source, $originalText, $unit, $mode);
    }
}

<?php

namespace App\Support;

use App\Models\Dish;
use App\Models\Restaurant;

/**
 * Recalcule un panier du site public à partir de la base : jamais de prix venant du navigateur.
 *
 * Chaque ligne est reconstruite depuis le plat (du même commerce, disponible) et ses options
 * (rattachées à ce plat). Une ligne invalide (plat d'un autre commerce, supprimé, indisponible,
 * option inconnue) est retirée. La quantité est bornée à MAX_QUANTITY.
 */
class CartPricer
{
    public const MAX_QUANTITY = 99;

    /**
     * @param  array<string, array>  $cart
     * @return array<string, array>
     */
    public static function reprice(Restaurant $restaurant, array $cart): array
    {
        $dishIds = collect($cart)->pluck('dish_id')->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique();
        if ($dishIds->isEmpty()) {
            return [];
        }

        $dishes = Dish::withoutGlobalScope('restaurant')
            ->with('optionGroups.options')
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('id', $dishIds)
            ->get()
            ->keyBy('id');

        $clean = [];
        foreach ($cart as $key => $item) {
            $dish = $dishes->get((int) ($item['dish_id'] ?? 0));
            if (!$dish || !$dish->is_available) {
                continue;
            }

            $quantity = max(1, min(self::MAX_QUANTITY, (int) ($item['quantity'] ?? 1)));
            $allowedOptions = $dish->optionGroups->flatMap->options->keyBy('id');

            $selectedOptions = [];
            $optionsPrice = 0;
            foreach ((array) ($item['options'] ?? []) as $selected) {
                $option = $allowedOptions->get((int) (is_array($selected) ? ($selected['id'] ?? 0) : $selected));
                if (!$option) {
                    continue 2; // option inconnue pour ce plat : ligne rejetée plutôt que vendue sans elle
                }
                $optionsPrice += (int) $option->price_adjustment;
                $selectedOptions[] = ['id' => $option->id, 'name' => $option->name, 'price' => (int) $option->price_adjustment];
            }

            $unitPrice = (int) $dish->price + $optionsPrice;
            $instructions = isset($item['instructions']) ? mb_substr((string) $item['instructions'], 0, 500) : null;

            $clean[(string) $key] = [
                'dish_id' => $dish->id,
                'name' => $dish->name,
                'image' => $dish->image_path,
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'total' => $unitPrice * $quantity,
                'options' => $selectedOptions,
                'options_price' => $optionsPrice,
                'instructions' => $instructions ?: null,
            ];
        }

        return $clean;
    }
}

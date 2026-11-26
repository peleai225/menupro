<?php

namespace App\Services;

use App\Enums\RestaurantStatus;
use App\Models\Restaurant;
use App\Support\BusinessType;
use Illuminate\Support\Facades\Log;

/**
 * Visibilité d'un commerce sur app.menupro.ci (restaurants.is_on_platform).
 *
 * Conditions pour être visible : commerce validé (actif), GPS valide (un livreur doit le
 * retrouver) et une catégorie d'app. Utilisé par le bouton de la fiche commerce (admin) et
 * par la validation d'une inscription (activation automatique si GPS + au moins un plat).
 */
class PlatformListing
{
    /** Catégories affichées dans l'app (clé => libellé). */
    public const CATEGORIES = [
        'restaurant' => 'Restaurant',
        'ivoirien'   => 'Cuisine ivoirienne',
        'africain'   => 'Cuisine africaine',
        'fastfood'   => 'Fast food',
        'burger'     => 'Burger',
        'pizza'      => 'Pizza',
        'poulet'     => 'Poulet / Grillades',
        'poisson'    => 'Poisson / Fruits de mer',
        'maquis'     => 'Maquis / Bar',
        'traiteur'   => 'Traiteur',
        'cafe'       => 'Café / Snack',
        'patisserie' => 'Pâtisserie / Boulangerie',
        'sain'       => 'Cuisine saine / Végé',
        'asiatique'  => 'Asiatique',
        'stand'      => 'Stand / Kiosque',
        'boutique'   => 'Boutique',
    ];

    public static function hasValidGps(Restaurant $restaurant): bool
    {
        $lat = $restaurant->latitude;
        $lng = $restaurant->longitude;

        return $lat !== null && $lng !== null
            && is_numeric($lat) && is_numeric($lng)
            && abs((float) $lat) <= 90 && abs((float) $lng) <= 180
            && !((float) $lat == 0.0 && (float) $lng == 0.0);
    }

    /** Catégorie proposée d'après le type de commerce (si aucune n'est encore choisie). */
    public static function suggestedCategory(Restaurant $restaurant): string
    {
        if ($restaurant->platform_category && isset(self::CATEGORIES[$restaurant->platform_category])) {
            return $restaurant->platform_category;
        }

        $type = BusinessType::normalize($restaurant->type);

        return match (true) {
            BusinessType::isShop($type) => 'boutique',
            in_array($type, ['stand', 'kiosque'], true) => 'stand',
            $type === 'maquis' => 'maquis',
            default => 'restaurant',
        };
    }

    /**
     * Raisons empêchant la mise en ligne sur l'app (vide = possible).
     *
     * @return list<string>
     */
    public function blockers(Restaurant $restaurant, ?string $category): array
    {
        $blockers = [];

        if ($restaurant->status !== RestaurantStatus::ACTIVE) {
            $blockers[] = 'Le commerce doit être validé et actif.';
        }
        if (!self::hasValidGps($restaurant)) {
            $blockers[] = 'Position GPS manquante : le commerçant doit placer son commerce sur la carte (Paramètres).';
        }
        if (!$category || !isset(self::CATEGORIES[$category])) {
            $blockers[] = 'Choisissez la catégorie affichée dans l\'app.';
        }

        return $blockers;
    }

    /** @return list<string> vide si le commerce est maintenant visible */
    public function enable(Restaurant $restaurant, ?string $category, string $by = 'admin'): array
    {
        $blockers = $this->blockers($restaurant, $category);
        if ($blockers) {
            return $blockers;
        }

        $restaurant->update(['is_on_platform' => true, 'platform_category' => $category]);

        Log::info('Commerce visible sur app.menupro.ci', [
            'restaurant_id' => $restaurant->id,
            'category' => $category,
            'by' => $by,
        ]);

        return [];
    }

    public function disable(Restaurant $restaurant): void
    {
        $restaurant->update(['is_on_platform' => false]);

        Log::info('Commerce retiré de app.menupro.ci', ['restaurant_id' => $restaurant->id]);
    }

    /**
     * À la validation d'une inscription : visible automatiquement si GPS valide et au moins
     * un plat actif (sinon l'app afficherait un commerce vide). Retourne true si activé.
     */
    public function enableOnApprovalIfReady(Restaurant $restaurant): bool
    {
        if ($restaurant->is_on_platform
            || !self::hasValidGps($restaurant)
            || !$restaurant->dishes()->where('is_active', true)->exists()) {
            return false;
        }

        return $this->enable($restaurant, self::suggestedCategory($restaurant), 'validation') === [];
    }
}

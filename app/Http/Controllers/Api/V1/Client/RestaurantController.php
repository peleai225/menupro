<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Services\DeliveryPricingService;
use App\Services\GeocodingService;
use App\Support\BusinessType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantController extends Controller
{
    public function __construct(
        private GeocodingService $geo,
        private DeliveryPricingService $pricing,
    ) {}

    /**
     * Liste des restaurants sur la plateforme.
     * Filtres : city, category, type, open_now, lat+lng (tri par distance)
     * type : 'boutique' → boutiques ; 'restaurant' → tous les commerces alimentaires
     *        (restaurant, maquis, stand…) ; toute autre valeur de config/business_types.php → type exact.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'city'     => 'nullable|string|max:100',
            'category' => 'nullable|string|max:50',
            'type'     => 'nullable|string|max:30',
            'lat'      => 'nullable|numeric|between:-90,90',
            'lng'      => 'nullable|numeric|between:-180,180',
            'open_now' => 'nullable|boolean',
        ]);

        // showcasable : actif, au moins un plat, hors démo/test (pelefood…)
        $query = Restaurant::showcasable()
            ->where('is_on_platform', true)
            ->with('activeSubscription');

        if ($request->filled('city')) {
            $query->inCity($request->city); // insensible à la casse, aux accents et aux tirets
        }

        if ($request->filled('category')) {
            $query->where('platform_category', $request->category);
        }

        if ($request->filled('type')) {
            $query->ofBusinessType($request->type);
        }

        $restaurants = $query->get()->map(function (Restaurant $r) use ($request) {
            $item = $this->formatRestaurant($r);

            if ($request->filled('lat') && $request->filled('lng')) {
                $item['distance_km'] = round(
                    $this->geo->distanceKm(
                        (float) $request->lat,
                        (float) $request->lng,
                        (float) $r->latitude,
                        (float) $r->longitude
                    ),
                    1
                );
            }

            return $item;
        });

        // Filtre open_now après mapping (isOpenNow() utilise les horaires du restaurant) :
        // « ouvert » seulement si des horaires sont définis
        if ($request->boolean('open_now')) {
            $restaurants = $restaurants->filter(fn($r) => $r['is_open'] && $r['has_opening_hours']);
        }

        // Trier par distance si coordonnées fournies
        if ($request->filled('lat')) {
            $restaurants = $restaurants->sortBy('distance_km')->values();
        }

        return response()->json(['data' => $restaurants]);
    }

    /**
     * Villes de l'app client, avec `has_delivery` = au moins un livreur validé et actif
     * inscrit dans cette ville (comparaison sans casse ni accents). L'app masque les villes
     * sans livreur : elle ne propose que la livraison.
     */
    public function cities(): JsonResponse
    {
        $driverCities = \Illuminate\Support\Facades\Cache::remember('api:driver-cities', 300, fn () => \App\Models\DeliveryDriver::query()
            ->where('verification_status', 'approved')
            ->where('is_active', true)
            ->whereNotNull('city')
            ->distinct()
            ->pluck('city')
            ->map(fn ($c) => Restaurant::normalizeCity($c))
            ->unique()
            ->all());

        $data = collect(config('vitrine.app_cities', []))->map(fn (string $name) => [
            'name' => $name,
            'has_delivery' => in_array(Restaurant::normalizeCity($name), $driverCities, true),
        ])->values();

        return response()->json(['data' => $data]);
    }

    /**
     * Catégories plateforme actives avec nombre d'établissements.
     */
    public function categories(): JsonResponse
    {
        $labels = \App\Services\PlatformListing::CATEGORIES;

        $rows = Restaurant::showcasable()
            ->where('is_on_platform', true)
            ->whereNotNull('platform_category')
            ->selectRaw('platform_category, COUNT(*) as count')
            ->groupBy('platform_category')
            ->orderByDesc('count')
            ->get();

        $data = $rows->map(fn($row) => [
            'key'   => $row->platform_category,
            'label' => $labels[$row->platform_category] ?? ucfirst($row->platform_category),
            'count' => (int) $row->count,
        ]);

        return response()->json(['data' => $data]);
    }

    /**
     * Plats vedettes de tous les restaurants actifs (is_featured = true).
     * Utilisé sur la homepage pour le carousel "Plats populaires".
     */
    public function featuredDishes(Request $request): JsonResponse
    {
        $request->validate([
            'city'  => 'nullable|string|max:100',
            'type'  => 'nullable|string|max:30',
            'limit' => 'nullable|integer|min:1|max:30',
        ]);

        $limit = (int) ($request->limit ?? 12);

        $dishes = \App\Models\Dish::with(['restaurant', 'orderItems'])
            ->where('is_active', true)
            ->whereHas('restaurant', function ($q) use ($request) {
                $q->showcasable()->where('is_on_platform', true);
                if ($request->filled('city')) {
                    $q->inCity($request->city);
                }
                if ($request->filled('type')) {
                    $q->ofBusinessType($request->type);
                }
            })
            ->inStock()
            ->withCount('orderItems')
            ->orderByDesc('is_featured')
            ->orderByDesc('order_items_count')
            ->orderBy('sort_order')
            ->limit($limit)
            ->get()
            ->map(fn($dish) => [
                'id'          => $dish->id,
                'name'        => $dish->name,
                'price'       => $dish->price,
                'compare_price' => $dish->compare_price,
                'image_url'   => $dish->image_path ? asset('storage/' . $dish->image_path) : null,
                'is_spicy'    => $dish->is_spicy,
                'is_vegetarian' => $dish->is_vegetarian,
                'prep_time'   => $dish->prep_time,
                'restaurant'  => [
                    'id'       => $dish->restaurant->id,
                    'name'     => $dish->restaurant->name,
                    'logo_url' => $dish->restaurant->logo_path
                        ? asset('storage/' . $dish->restaurant->logo_path)
                        : null,
                    'is_open'  => $dish->restaurant->isOpenNow(),
                    'has_opening_hours' => $dish->restaurant->hasOpeningHours(),
                    'business_type'  => BusinessType::normalize($dish->restaurant->type),
                    'business_kind'  => $dish->restaurant->businessKind(),
                    'business_label' => $dish->restaurant->business_label,
                ],
            ]);

        return response()->json(['data' => $dishes]);
    }

    /**
     * Détail d'un restaurant.
     */
    public function show(int $id): JsonResponse
    {
        $restaurant = Restaurant::where('is_on_platform', true)
            ->where('status', 'active')
            ->findOrFail($id);

        return response()->json($this->formatRestaurant($restaurant, detailed: true));
    }

    /**
     * Menu complet d'un restaurant (catégories + plats + groupes d'options).
     */
    public function menu(int $id): JsonResponse
    {
        $restaurant = Restaurant::where('is_on_platform', true)
            ->where('status', 'active')
            ->findOrFail($id);

        $categories = $restaurant->categories()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with(['dishes' => function ($q) {
                $q->where('is_active', true)
                  ->orderBy('sort_order')
                  ->with(['optionGroups' => function ($gq) {
                      $gq->where('is_active', true)
                         ->orderBy('sort_order')
                         ->with(['activeOptions']);
                  }]);
            }])
            ->get()
            ->map(fn($cat) => [
                'id'     => $cat->id,
                'name'   => $cat->name,
                'dishes' => $cat->dishes->map(fn($d) => $this->formatDish($d, true)),
            ]);

        return response()->json([
            'restaurant_id' => $restaurant->id,
            'business_type' => BusinessType::normalize($restaurant->type),
            'business_kind' => $restaurant->businessKind(),
            'currency'      => $restaurant->currency ?? 'XOF',
            'categories'    => $categories,
        ]);
    }

    /**
     * Restaurants proches + estimation frais livraison.
     */
    public function nearby(Request $request): JsonResponse
    {
        $request->validate([
            'lat'       => 'required|numeric|between:-90,90',
            'lng'       => 'required|numeric|between:-180,180',
            'radius_km' => 'nullable|integer|min:1|max:20',
            'type'      => 'nullable|string|max:30',
        ]);

        $lat    = (float) $request->lat;
        $lng    = (float) $request->lng;
        $radius = (int) ($request->radius_km ?? 10);

        $restaurants = Restaurant::showcasable()
            ->where('is_on_platform', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->when($request->filled('type'), fn ($q) => $q->ofBusinessType($request->type))
            ->get()
            ->map(function (Restaurant $r) use ($lat, $lng) {
                $distKm = $this->geo->distanceKm($lat, $lng, (float) $r->latitude, (float) $r->longitude);
                $pricing = $this->pricing->calculate($r, $lat, $lng);

                return array_merge($this->formatRestaurant($r), [
                    'distance_km'       => round($distKm, 1),
                    'delivery_fee'      => $pricing['fee'],
                    'estimated_minutes' => $pricing['estimated_minutes'],
                    'within_range'      => $pricing['within_range'],
                ]);
            })
            ->filter(fn($r) => $r['distance_km'] <= $radius && $r['within_range'])
            ->sortBy('distance_km')
            ->values();

        return response()->json(['data' => $restaurants]);
    }

    /**
     * Estime les frais de livraison avant de commander.
     */
    public function estimateDelivery(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);

        $restaurant = Restaurant::where('is_on_platform', true)->findOrFail($id);
        $estimate   = $this->pricing->calculate($restaurant, (float) $request->lat, (float) $request->lng);

        if (!$estimate['within_range']) {
            return response()->json([
                'deliverable'  => false,
                'message'      => 'Ce restaurant ne livre pas à cette adresse.',
                'distance_km'  => $estimate['distance_km'],
                'city_covered' => $estimate['city_name'] !== null,
            ], 422);
        }

        return response()->json([
            'deliverable'       => true,
            'delivery_fee'      => $estimate['fee'],
            'distance_km'       => $estimate['distance_km'],
            'estimated_minutes' => $estimate['estimated_minutes'],
            'is_peak_hour'      => $estimate['is_peak'],
            'breakdown'         => $estimate['breakdown'],
        ]);
    }

    private function formatRestaurant(Restaurant $r, bool $detailed = false): array
    {
        $data = [
            'id'               => $r->id,
            'name'             => $r->name,
            'slug'             => $r->slug,
            // Type de commerce : valeur de config/business_types.php ('restaurant', 'maquis', 'stand', 'boutique'…)
            'business_type'    => BusinessType::normalize($r->type),
            // Famille : 'food' (restauration) | 'shop' (boutique) — onglet « Boutiques » de l'app
            'business_kind'    => $r->businessKind(),
            'business_label'   => $r->business_label,
            'category'         => $r->platform_category,
            'city'             => $r->city,
            'address'          => $r->address,
            'phone'            => $r->phone,
            'logo_url'         => $r->logo_path ? asset('storage/' . $r->logo_path) : null,
            'banner_url'       => $r->banner_path ? asset('storage/' . $r->banner_path) : null,
            'is_open'              => $r->isOpenNow(),
            // Sans horaires, is_open reste vrai (on peut commander) mais l'app n'affiche pas « Ouvert »
            'has_opening_hours'    => $r->hasOpeningHours(),
            'min_order_amount'     => $r->min_order_amount ?? 0,
            'avg_prep_time'        => $r->avg_prep_time_minutes ?? 20,
            'cash_on_delivery'     => (bool) $r->cash_on_delivery,
            'payment_methods'      => array_values(array_filter([
                $r->hasWaveBusiness() || app(\App\Services\WaveGateway::class)->forPlatform()->isConfigured() ? 'wave' : null,
                ($r->jekoSubMerchant && $r->jekoSubMerchant->isIntegrated()) ? 'jeko' : null,
                $r->cash_on_delivery ? 'cash_on_delivery' : null,
            ])),
            'latitude'             => $r->latitude,
            'longitude'            => $r->longitude,
        ];

        if ($detailed) {
            $data['description']   = $r->description;
            $data['tagline']       = $r->tagline;
            $data['opening_hours'] = $r->opening_hours;

            $city = ($r->latitude && $r->longitude)
                ? $this->geo->detectDeliveryCity((float) $r->latitude, (float) $r->longitude)
                : null;

            $data['delivery_base_fee']   = $city?->delivery_base_fee ?? 50000;
            $data['delivery_fee_per_km'] = $city?->delivery_fee_per_km ?? 15000;
            $data['max_delivery_km']     = $city?->max_delivery_distance_km ?? 10;
            $data['delivery_city_name']  = $city?->name;
        }

        return $data;
    }

    private function formatDish($dish, bool $withOptions = false): array
    {
        $data = [
            'id'            => $dish->id,
            'name'          => $dish->name,
            'description'   => $dish->description,
            'sku'           => $dish->sku,
            'price'         => $dish->price,
            'compare_price' => $dish->compare_price,
            'image_url'     => $dish->image_path ? asset('storage/' . $dish->image_path) : null,
            'is_available'  => $dish->hasStock(),
            'is_featured'   => $dish->is_featured,
            'is_spicy'      => $dish->is_spicy,
            'is_vegetarian' => $dish->is_vegetarian,
            'prep_time'     => $dish->prep_time,
            'calories'      => $dish->calories,
        ];

        if ($withOptions && $dish->relationLoaded('optionGroups')) {
            $data['option_groups'] = $dish->optionGroups->map(fn($g) => [
                'id'             => $g->id,
                'name'           => $g->name,
                'is_required'    => $g->is_required,
                'min_selections' => $g->min_selections,
                'max_selections' => $g->max_selections,
                'options'        => $g->activeOptions->map(fn($o) => [
                    'id'               => $o->id,
                    'name'             => $o->name,
                    'price_adjustment' => $o->price_adjustment,
                    'is_default'       => $o->is_default ?? false,
                ]),
            ]);
        }

        return $data;
    }
}

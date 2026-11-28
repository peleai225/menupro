<?php

namespace Tests\Feature\Restaurant;

use App\Models\Order;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Plans\PricingGridTestCase;

/**
 * Pages du tableau de bord trouvées en erreur 500 lors de la revue mobile : Kanban (stats en
 * objet lues comme tableau), gestion des livreurs du commerce (colonne supprimée), routes
 * déclarées vers des méthodes inexistantes. Titre de la caisse, lien public, recherche.
 */
class DashboardPagesRegressionTest extends PricingGridTestCase
{
    public function test_kanban_page_loads_with_its_counters(): void
    {
        $restaurant = $this->subscribedRestaurant('gold');
        Order::factory()->create(['restaurant_id' => $restaurant->id, 'status' => \App\Enums\OrderStatus::PREPARING]);

        $this->actingAs($this->adminOf($restaurant))
            ->get(route('restaurant.orders.kanban'))
            ->assertOk()
            ->assertSee('1 en préparation');
    }

    public function test_old_drivers_page_redirects_to_deliveries(): void
    {
        $restaurant = $this->subscribedRestaurant('gold');

        $this->actingAs($this->adminOf($restaurant))
            ->get(route('restaurant.delivery-drivers'))
            ->assertRedirect(route('restaurant.deliveries'));

        $this->actingAs($this->adminOf($restaurant))
            ->get(route('restaurant.deliveries'))
            ->assertOk()
            ->assertDontSee('Gerer les livreurs');
    }

    public function test_every_route_points_to_an_existing_controller_method(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (!str_contains($action, '@')) {
                continue;
            }
            [$class, $method] = explode('@', $action);
            if (!class_exists($class) || !method_exists($class, $method)) {
                $missing[] = $route->uri() . ' → ' . $action;
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_cash_register_page_has_its_own_title(): void
    {
        $restaurant = $this->subscribedRestaurant('gold');

        $this->actingAs($this->adminOf($restaurant))
            ->get(route('restaurant.pos'))
            ->assertOk()
            ->assertSee('<title>Caisse', false);
    }
}

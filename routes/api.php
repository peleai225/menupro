<?php

use App\Http\Controllers\Api\PayoutController;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Http\Controllers\Api\V1\Admin\DriverManagementController;
use App\Http\Controllers\Api\V1\Admin\PlatformAnalyticsController;
use App\Http\Controllers\Api\V1\Admin\PlatformRestaurantController;
use App\Http\Controllers\Api\V1\Client\AddressController;
use App\Http\Controllers\Api\V1\Client\AuthController;
use App\Http\Controllers\Api\V1\Client\FcmController as ClientFcmController;
use App\Http\Controllers\Api\V1\Client\GeocodingController;
use App\Http\Controllers\Api\V1\Client\OrderController as ClientOrderController;
use App\Http\Controllers\Api\V1\Client\ParcelController as ClientParcelController;
use App\Http\Controllers\Api\V1\Client\PaymentController;
use App\Http\Controllers\Api\V1\Driver\ParcelController as DriverParcelController;
use App\Http\Controllers\Api\V1\Partner\ParcelController as PartnerParcelController;
use App\Http\Controllers\Api\V1\ParcelTrackingController;
use App\Http\Controllers\Api\V1\Client\RestaurantController;
use App\Http\Controllers\Api\V1\Driver\AuthController as DriverAuthController;
use App\Http\Controllers\Api\V1\Driver\DeliveryController;
use App\Http\Controllers\Api\V1\Driver\EarningsController;
use App\Http\Controllers\Api\V1\AnnouncementController;
use App\Http\Controllers\Api\V1\PromoBannerController;
use App\Http\Controllers\Api\V1\Restaurant\DeliveryOrderController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// API interne existante (Sanctum)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/payouts/request', [PayoutController::class, 'requestPayout']);
    Route::get('/payouts/{payoutId}/status', [PayoutController::class, 'getPayoutStatus']);
    Route::get('/wallet/{restaurantId}/balance', [PayoutController::class, 'getWalletBalance']);

    Route::get('/me', function (Request $request) {
        return $request->user();
    });
});

/*
|--------------------------------------------------------------------------
| API v1 — Plateforme de livraison
| Middlewares globaux v1 : JSON forcé + sanitisation + headers sécurité
|--------------------------------------------------------------------------
*/
Route::prefix('v1')
    ->name('api.v1.')
    ->middleware(['api.json', 'api.sanitize', 'api.security'])
    ->group(function () {

    // -----------------------------------------------------------------------
    // TICKER — Bandeau défilant PWA (public, sans auth)
    // -----------------------------------------------------------------------
    Route::middleware('throttle:api.public')->group(function () {
        Route::get('/ticker', [AnnouncementController::class, 'ticker'])->name('ticker.index');

        // Bannières globales plateforme (public, sans auth)
        Route::get('/banners', [PromoBannerController::class, 'indexGlobal'])->name('banners.index');

        // PromoBanners — bannières promotionnelles par restaurant (public)
        Route::get('/restaurants/{restaurantId}/banners', [PromoBannerController::class, 'index'])->name('restaurants.banners.index');
    });

    Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
        Route::post('/ticker/{id}/dismiss', [AnnouncementController::class, 'dismiss'])->name('ticker.dismiss');
    });

    // -----------------------------------------------------------------------
    // CLIENT
    // -----------------------------------------------------------------------
    Route::prefix('client')->name('client.')->group(function () {

        // Auth publique — rate limit strict anti-brute-force
        Route::middleware('throttle:api.auth')->group(function () {
            Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
        });

        Route::middleware('throttle:api.register')->group(function () {
            Route::post('/auth/register', [AuthController::class, 'register'])->name('auth.register');
        });

        // Routes protégées client
        Route::middleware('auth:sanctum')->group(function () {

            Route::get('/auth/me',        [AuthController::class, 'me'])->name('auth.me');
            Route::post('/auth/logout',   [AuthController::class, 'logout'])->name('auth.logout');
            Route::patch('/auth/profile', [AuthController::class, 'updateProfile'])->name('auth.profile');

            // Push notifications
            Route::patch('/auth/fcm-token',  [ClientFcmController::class, 'update'])->name('auth.fcm-token');
            Route::delete('/auth/fcm-token', [ClientFcmController::class, 'clear'])->name('auth.fcm-token.clear');

            // Adresses
            Route::get('/addresses',         [AddressController::class, 'index'])->name('addresses.index');
            Route::post('/addresses',        [AddressController::class, 'store'])->name('addresses.store');
            Route::patch('/addresses/{id}',  [AddressController::class, 'update'])->name('addresses.update');
            Route::delete('/addresses/{id}', [AddressController::class, 'destroy'])->name('addresses.destroy');

            // Commandes — rate limit par client
            Route::middleware('throttle:api.orders')->group(function () {
                Route::post('/orders', [ClientOrderController::class, 'store'])->name('orders.store');
            });

            Route::get('/orders/history',      [ClientOrderController::class, 'history'])->name('orders.history');
            Route::post('/orders/{id}/cancel', [ClientOrderController::class, 'cancel'])->name('orders.cancel');

            // Paiement — rate limit strict
            Route::middleware('throttle:api.payment')->group(function () {
                Route::post('/payment/{orderId}/initiate', [PaymentController::class, 'initiate'])->name('payment.initiate');
            });

            Route::get('/payment/{orderId}/status', [PaymentController::class, 'status'])->name('payment.status');

            // Colis (docs/api-colis.md)
            Route::post('/parcels/quote', [ClientParcelController::class, 'quote'])->name('parcels.quote');
            Route::middleware('throttle:api.parcels')->group(function () {
                Route::post('/parcels', [ClientParcelController::class, 'store'])->name('parcels.store');
            });
            Route::get('/parcels', [ClientParcelController::class, 'index'])->name('parcels.index');
            Route::get('/parcels/{reference}', [ClientParcelController::class, 'show'])->name('parcels.show');
            Route::post('/parcels/{reference}/cancel', [ClientParcelController::class, 'cancel'])->name('parcels.cancel');
            Route::middleware('throttle:api.payment')->group(function () {
                Route::post('/parcels/{reference}/pay', [ClientParcelController::class, 'pay'])->name('parcels.pay');
            });
        });

        // Suivi public (sans auth)
        Route::middleware('throttle:api.public')->group(function () {
            Route::get('/orders/track/{token}', [ClientOrderController::class, 'track'])->name('orders.track');
            Route::get('/restaurants/featured-dishes', [RestaurantController::class, 'featuredDishes'])->name('restaurants.featured-dishes');
        });

        // Callbacks Wave (sans auth, sans throttle — viennent de Wave)
        Route::get('/payment/success', [PaymentController::class, 'success'])->name('payment.success');
        Route::get('/payment/error',   [PaymentController::class, 'error'])->name('payment.error');
    });

    // -----------------------------------------------------------------------
    Route::prefix('driver')->name('driver.')->group(function () {

        Route::middleware('throttle:api.auth')->group(function () {
            Route::post('/auth/login', [DriverAuthController::class, 'login'])->name('auth.login');
        });

        Route::middleware('throttle:api.register')->group(function () {
            Route::post('/auth/register', [DriverAuthController::class, 'register'])->name('auth.register');
        });

        // /me et /logout accessibles à tous les livreurs (y compris pending)
        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/auth/me',      [DriverAuthController::class, 'me'])->name('auth.me');
            Route::post('/auth/logout', [DriverAuthController::class, 'logout'])->name('auth.logout');
        });

        Route::middleware(['auth:sanctum', 'delivery.driver'])->group(function () {

            Route::patch('/auth/fcm-token', [DriverAuthController::class, 'updateFcmToken'])->name('auth.fcm');
            Route::patch('/auth/profile',   [DriverAuthController::class, 'updateProfile'])->name('auth.profile');

            Route::post('/status', [DeliveryController::class, 'setStatus'])->name('status');

            // Position GPS — rate limit spécifique (30 req/min)
            Route::middleware('throttle:api.driver.location')->group(function () {
                Route::patch('/location', [DeliveryController::class, 'updateLocation'])->name('location');
            });

            Route::get('/deliveries/pending',       [DeliveryController::class, 'pendingOrders'])->name('deliveries.pending');
            Route::get('/deliveries/active',        [DeliveryController::class, 'activeDelivery'])->name('deliveries.active');
            Route::get('/deliveries/history',       [DeliveryController::class, 'history'])->name('deliveries.history');
            Route::post('/deliveries/{id}/accept',  [DeliveryController::class, 'accept'])->name('deliveries.accept');
            Route::post('/deliveries/{id}/decline',         [DeliveryController::class, 'decline'])->name('deliveries.decline');
            Route::post('/deliveries/{id}/cash-collected',   [DeliveryController::class, 'confirmCashCollected'])->name('deliveries.cash-collected');
            Route::patch('/deliveries/{id}/status', [DeliveryController::class, 'updateDeliveryStatus'])->name('deliveries.status');

            // Preuves de livraison et signalements
            Route::post('/deliveries/{id}/upload-proof', [DeliveryController::class, 'uploadProof'])->name('deliveries.proof');
            Route::post('/deliveries/{id}/verify-code',  [DeliveryController::class, 'verifyCode'])->name('deliveries.verify');
            Route::post('/deliveries/{id}/report-issue', [DeliveryController::class, 'reportIssue'])->name('deliveries.report');
            Route::post('/deliveries/{id}/cancel',       [DeliveryController::class, 'cancel'])->name('deliveries.cancel');

            Route::get('/earnings',         [EarningsController::class, 'summary'])->name('earnings.summary');
            Route::get('/earnings/history', [EarningsController::class, 'history'])->name('earnings.history');

            // Colis (kind: "parcel") — docs/api-colis.md
            Route::get('/parcels/available',          [DriverParcelController::class, 'available'])->name('parcels.available');
            Route::get('/parcels/active',             [DriverParcelController::class, 'active'])->name('parcels.active');
            Route::get('/parcels/history',            [DriverParcelController::class, 'history'])->name('parcels.history');
            Route::get('/parcels/{reference}',        [DriverParcelController::class, 'show'])->name('parcels.show');
            Route::post('/parcels/{reference}/accept',  [DriverParcelController::class, 'accept'])->name('parcels.accept');
            Route::post('/parcels/{reference}/pickup',  [DriverParcelController::class, 'pickup'])->name('parcels.pickup');
            Route::post('/parcels/{reference}/start',   [DriverParcelController::class, 'start'])->name('parcels.start');
            Route::post('/parcels/{reference}/deliver', [DriverParcelController::class, 'deliver'])->name('parcels.deliver');
            Route::post('/parcels/{reference}/fail',    [DriverParcelController::class, 'fail'])->name('parcels.fail');

            // Cash on delivery — gestion des dettes et reversements
            Route::get('/cash-balance',      [\App\Http\Controllers\Api\V1\Driver\CashController::class, 'balance'])->name('cash.balance');
            Route::get('/cash-remittances',  [\App\Http\Controllers\Api\V1\Driver\CashController::class, 'remittances'])->name('cash.remittances');
            Route::post('/cash-remittances', [\App\Http\Controllers\Api\V1\Driver\CashController::class, 'storeRemittance'])->name('cash.remittances.store');

            // Virements — max 3/jour
            Route::middleware('throttle:api.payout')->group(function () {
                Route::post('/earnings/payout', [EarningsController::class, 'requestPayout'])->name('earnings.payout');
            });
        });
    });

    // -----------------------------------------------------------------------
    // COLIS — suivi public (destinataire sans compte) et retour de paiement Jeko
    // -----------------------------------------------------------------------
    Route::middleware('throttle:api.public')->group(function () {
        Route::get('/parcels/track/{token}', [ParcelTrackingController::class, 'track'])->name('parcels.track');
    });
    Route::get('/parcels/payment/return', [ParcelTrackingController::class, 'paymentReturn'])->name('parcels.payment.return');

    // -----------------------------------------------------------------------
    // PARTENAIRES — API colis (Authorization: Bearer <clé>)
    // -----------------------------------------------------------------------
    Route::prefix('partner')->name('partner.')
        ->middleware(['delivery.partner', 'throttle:api.partner'])
        ->group(function () {
            Route::post('/parcels/quote',               [PartnerParcelController::class, 'quote'])->name('parcels.quote');
            Route::post('/parcels',                     [PartnerParcelController::class, 'store'])->name('parcels.store');
            Route::get('/parcels/{reference}',          [PartnerParcelController::class, 'show'])->name('parcels.show');
            Route::post('/parcels/{reference}/cancel',  [PartnerParcelController::class, 'cancel'])->name('parcels.cancel');
        });

    // -----------------------------------------------------------------------
    // RESTAURANT — Gestion commandes livraison
    // -----------------------------------------------------------------------
    Route::prefix('restaurant')->name('restaurant.')
        ->middleware(['auth:sanctum', 'has.restaurant', 'feature:delivery'])
        ->group(function () {
            Route::get('/delivery/orders',               [DeliveryOrderController::class, 'pending'])->name('delivery.orders');
            Route::post('/delivery/orders/{id}/confirm', [DeliveryOrderController::class, 'confirm'])->name('delivery.confirm');
            Route::post('/delivery/orders/{id}/ready',   [DeliveryOrderController::class, 'markReady'])->name('delivery.ready');
            Route::get('/delivery/settings',             [DeliveryOrderController::class, 'getDeliverySettings'])->name('delivery.settings');
            Route::patch('/delivery/settings',           [DeliveryOrderController::class, 'updateDeliverySettings'])->name('delivery.settings.update');
        });

    // -----------------------------------------------------------------------
    // SUPER ADMIN
    // -----------------------------------------------------------------------
    Route::prefix('admin')->name('admin.')
        ->middleware(['auth:sanctum', 'super.admin', 'throttle:api.admin'])
        ->group(function () {

            // Livreurs
            Route::get('/drivers',                  [DriverManagementController::class, 'index'])->name('drivers.index');
            Route::get('/drivers/{id}',             [DriverManagementController::class, 'show'])->name('drivers.show');
            Route::post('/drivers/{id}/approve',    [DriverManagementController::class, 'approve'])->name('drivers.approve');
            Route::post('/drivers/{id}/reject',     [DriverManagementController::class, 'reject'])->name('drivers.reject');
            Route::post('/drivers/{id}/suspend',    [DriverManagementController::class, 'suspend'])->name('drivers.suspend');
            Route::post('/drivers/{id}/reactivate', [DriverManagementController::class, 'reactivate'])->name('drivers.reactivate');

            // Restaurants plateforme
            Route::get('/platform/restaurants',                    [PlatformRestaurantController::class, 'index'])->name('platform.restaurants.index');
            Route::post('/platform/restaurants/{id}/enable',       [PlatformRestaurantController::class, 'enable'])->name('platform.restaurants.enable');
            Route::post('/platform/restaurants/{id}/disable',      [PlatformRestaurantController::class, 'disable'])->name('platform.restaurants.disable');
            Route::patch('/platform/restaurants/{id}/commission',  [PlatformRestaurantController::class, 'updateCommission'])->name('platform.restaurants.commission');

            // Analytics
            Route::get('/analytics/dashboard',       [PlatformAnalyticsController::class, 'dashboard'])->name('analytics.dashboard');
            Route::get('/analytics/live-deliveries', [PlatformAnalyticsController::class, 'liveDeliveries'])->name('analytics.live');
            Route::get('/analytics/commissions',     [PlatformAnalyticsController::class, 'commissions'])->name('analytics.commissions');
            Route::get('/analytics/driver-earnings', [PlatformAnalyticsController::class, 'driverEarnings'])->name('analytics.earnings');
        });

    // -----------------------------------------------------------------------
    // RESTAURANTS — API publique (browsing)
    // -----------------------------------------------------------------------
    Route::prefix('restaurants')->name('restaurants.')
        ->middleware('throttle:api.public')
        ->group(function () {
            Route::get('/',                       [RestaurantController::class, 'index'])->name('index');
            Route::get('/nearby',                 [RestaurantController::class, 'nearby'])->name('nearby');
            Route::get('/categories',             [RestaurantController::class, 'categories'])->name('categories');
            Route::get('/featured-dishes',        [RestaurantController::class, 'featuredDishes'])->name('featured-dishes');
            // Villes de l'app + présence d'un livreur actif (avant /{id})
            Route::get('/cities',                 [RestaurantController::class, 'cities'])->name('cities');
            Route::get('/{id}',                   [RestaurantController::class, 'show'])->name('show');
            Route::get('/{id}/menu',              [RestaurantController::class, 'menu'])->name('menu');
            Route::get('/{id}/delivery-estimate', [RestaurantController::class, 'estimateDelivery'])->name('delivery-estimate');
        });

    // -----------------------------------------------------------------------
    // CONFIG — Configuration publique de la plateforme (tokens frontend)
    // -----------------------------------------------------------------------
    Route::get('/config', [ConfigController::class, 'public'])
        ->name('config.public')
        ->middleware('throttle:api.public');

    // -----------------------------------------------------------------------
    // BROADCASTING AUTH — pour les canaux privés Pusher via Bearer token
    // -----------------------------------------------------------------------
    Route::post('/broadcasting/auth', function (\Illuminate\Http\Request $request) {
        return \Illuminate\Support\Facades\Broadcast::auth($request);
    })->middleware('auth:sanctum');

    // -----------------------------------------------------------------------
    // GEOCODING — API publique (géocodage inversé + recherche d'adresse)
    // -----------------------------------------------------------------------
    Route::prefix('geocoding')->name('geocoding.')
        ->middleware('throttle:api.public')
        ->group(function () {
            Route::get('/reverse', [GeocodingController::class, 'reverse'])->name('reverse');
            Route::get('/search',  [GeocodingController::class, 'search'])->name('search');
        });
});

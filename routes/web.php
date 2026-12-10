<?php

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OtpPasswordResetController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Public\CheckoutController;
use App\Http\Controllers\Public\MenuController;
use App\Http\Controllers\Public\OrderStatusController;
use App\Http\Controllers\Restaurant\CategoryController;
use App\Http\Controllers\Restaurant\CustomerController;
use App\Http\Controllers\Restaurant\DashboardController;
use App\Http\Controllers\Restaurant\DishController;
use App\Http\Controllers\Restaurant\IngredientCategoryController;
use App\Http\Controllers\Restaurant\IngredientController;
use App\Http\Controllers\Restaurant\OrderController;
use App\Http\Controllers\Restaurant\SettingsController;
use App\Http\Controllers\Restaurant\SubscriptionController;
use App\Http\Controllers\Restaurant\SupplierController;
use App\Http\Controllers\SuperAdmin\ActivityController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboardController;
use App\Http\Controllers\SuperAdmin\PlanController;
use App\Http\Controllers\SuperAdmin\RestaurantController;
use App\Http\Controllers\SuperAdmin\StatsController;
use App\Http\Controllers\SuperAdmin\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes (Marketing)
|--------------------------------------------------------------------------
*/

Route::get('/sitemap.xml', [\App\Http\Controllers\Public\SitemapController::class, 'index'])->name('sitemap');
Route::get('/robots.txt', [\App\Http\Controllers\Public\SitemapController::class, 'robots'])->name('robots');

Route::middleware(\App\Http\Middleware\SetPublicCache::class . ':300')->group(function () {
    Route::get('/', [\App\Http\Controllers\Public\HomeController::class, 'index'])->name('home');
    Route::get('/tarifs', fn () => view('pages.public.pricing'))->name('pricing');
    Route::get('/contact', [\App\Http\Controllers\Public\ContactController::class, 'index'])->name('contact');
    Route::get('/supports-qr', fn () => view('pages.public.qr-supports'))->name('qr-supports');
    Route::get('/faq', fn () => view('pages.public.faq'))->name('faq');
    Route::get('/conditions', fn () => view('pages.public.legal.terms'))->name('terms');
    Route::get('/confidentialite', fn () => view('pages.public.legal.privacy'))->name('privacy');
    Route::get('/mentions-legales', fn () => view('pages.public.legal.mentions'))->name('mentions-legales');
    Route::get('/devenir-livreur', fn () => view('pages.public.devenir-livreur'))->name('devenir-livreur');
});

Route::get('/telecharger/android', function () {
    $url = \App\Models\SystemSetting::get('apk_download_url', '');
    if ($url) {
        return redirect()->away($url);
    }
    $path = public_path('downloads/menupro.apk');
    if (file_exists($path)) {
        return response()->download($path, 'MenuPro.apk', [
            'Content-Type'        => 'application/vnd.android.package-archive',
            'Content-Disposition' => 'attachment; filename="MenuPro.apk"',
        ]);
    }
    abort(404, 'Le fichier APK n\'est pas encore disponible. Revenez bientôt !');
})->name('download.apk')->middleware('throttle:60,1');

// Programme « Représentant de ville » (hors cache public : formulaire avec jeton CSRF)
Route::get('/devenir-representant', [\App\Http\Controllers\Public\PartnerProgramController::class, 'show'])->name('representative.program');
Route::post('/devenir-representant', [\App\Http\Controllers\Public\PartnerProgramController::class, 'store'])
    ->middleware('throttle:5,10')
    ->name('representative.apply');

// Campagnes QR : lien court suivi (bâches, affiches) — compte le scan puis redirige
Route::get('/q/{code}', \App\Http\Controllers\Public\QrRedirectController::class)
    ->where('code', '[A-Za-z0-9]{3,16}')
    ->middleware('throttle:120,1')
    ->name('qr.redirect');

Route::post('/contact', [\App\Http\Controllers\Public\ContactController::class, 'send'])->name('contact.send')->middleware('throttle:5,1');
Route::post('/qr-supports/order', [\App\Http\Controllers\Public\QrSupportOrderController::class, 'store'])->name('qr-supports.order')->middleware('throttle:5,1');
Route::get('/test-geocoding', [\App\Http\Controllers\Public\GeocodingTestController::class, 'index'])->name('geocoding.test');

/*
|--------------------------------------------------------------------------
| MenuPro Commando - Vérification publique (scan QR)
|--------------------------------------------------------------------------
*/
Route::get('/verify/{uuid}', [\App\Http\Controllers\Commando\AgentVerificationController::class, 'show'])->name('commando.verify');

/*
|--------------------------------------------------------------------------
| MenuPro Commando - Inscription agents (public)
|--------------------------------------------------------------------------
*/
Route::prefix('commando')->name('commando.')->group(function () {
    // Inscription publique — bloquée si déjà connecté
    Route::middleware('guest')->group(function () {
        Route::get('/inscription', \App\Livewire\Commando\RegisterStep1::class)->name('register.step1');
    });

    // Page succès — accessible après inscription (agent vient d'être connecté)
    Route::get('/inscription/success', fn () => view('pages.commando.register-success'))->name('register.success');

    // Étape 2 — pièce d'identité (agent connecté, profil en attente de vérification)
    Route::middleware('auth')->get('/inscription/verification', \App\Livewire\Commando\RegisterStep2::class)->name('register.step2');

    // Bienvenue agent : définir mot de passe (lien envoyé après approbation admin)
    Route::get('/bienvenue', [\App\Http\Controllers\Commando\CommandoWelcomeController::class, 'show'])
        ->name('welcome');
    Route::post('/bienvenue', [\App\Http\Controllers\Commando\CommandoWelcomeController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('welcome.store');
});

// Route pour rafraîchir le token CSRF (évite l'erreur 419)
Route::get('/csrf-token', function () {
    return response()->json(['token' => csrf_token()]);
})->name('csrf.token');

/*
|--------------------------------------------------------------------------
| Auth Routes
|--------------------------------------------------------------------------
*/

Route::middleware('guest')->group(function () {
    // Login
    Route::get('/connexion', [LoginController::class, 'create'])->name('login');
    Route::post('/connexion', [LoginController::class, 'store'])->middleware('throttle:5,1')->name('login.post');

    // Register
    Route::get('/inscription', [RegisterController::class, 'create'])->name('register');
    Route::post('/inscription', [RegisterController::class, 'store'])->middleware('throttle:3,1')->name('register.post');

    // Password Reset — Email (flow principal)
    Route::get('/mot-de-passe-oublie', [PasswordResetController::class, 'requestForm'])->name('password.request');

    // Password Reset — OTP WhatsApp (désactivé dans l'interface tant que l'API WhatsApp Cloud n'est pas opérationnelle)
    Route::post('/mot-de-passe-oublie/envoyer', [OtpPasswordResetController::class, 'sendOtp'])->middleware('throttle:3,1')->name('password.otp.send');
    Route::get('/mot-de-passe-oublie/verifier', [OtpPasswordResetController::class, 'verifyForm'])->name('password.otp.verify.form');
    Route::post('/mot-de-passe-oublie/verifier', [OtpPasswordResetController::class, 'verifyOtp'])->middleware('throttle:5,1')->name('password.otp.verify');
    Route::get('/mot-de-passe-oublie/otp', [OtpPasswordResetController::class, 'requestForm'])->name('password.otp.request');

    // Password Reset — Email (envoi du lien et formulaire final)
    Route::post('/mot-de-passe-oublie', [PasswordResetController::class, 'sendResetLink'])->middleware('throttle:3,1')->name('password.email');
    Route::get('/reinitialiser-mot-de-passe/{token}', [PasswordResetController::class, 'resetForm'])->name('password.reset');
    Route::post('/reinitialiser-mot-de-passe', [PasswordResetController::class, 'reset'])->middleware('throttle:5,1')->name('password.update');
});

// Register payment callbacks - user is authenticated after registration
Route::middleware('auth')->group(function () {
    Route::get('/inscription/paiement/{subscription}/succes', [RegisterController::class, 'paymentSuccess'])->name('register.payment.success');
    Route::get('/inscription/paiement/{subscription}/annule', [RegisterController::class, 'paymentCancel'])->name('register.payment.cancel');
});

// Email verification (authenticated users)
Route::middleware('auth')->group(function () {
    Route::get('/email/verifier', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verifier/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware('signed')
        ->name('verification.verify');
    Route::post('/email/renvoyer', [EmailVerificationController::class, 'send'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
});

Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

// Notifications push web : enregistrement de l'appareil de l'utilisateur connecté
Route::middleware(['auth', 'throttle:20,1'])->group(function () {
    Route::post('/push-token', [\App\Http\Controllers\PushTokenController::class, 'store'])->name('push-token.store');
    Route::delete('/push-token', [\App\Http\Controllers\PushTokenController::class, 'destroy'])->name('push-token.destroy');
});

// Retour de la page de paiement Jeko d'un abonnement : PUBLIC (le retour depuis Wave /
// Orange Money ou la PWA s'ouvre souvent sans la session). Protégé par un jeton aléatoire.
Route::get('/abonnement/paiement/{subscription}/{token}/statut', [\App\Http\Controllers\SubscriptionPaymentReturnController::class, 'status'])
    ->whereNumber('subscription')->middleware('throttle:60,1')->name('subscription.payment.status');
Route::get('/abonnement/paiement/{subscription}/{token}/{issue}', [\App\Http\Controllers\SubscriptionPaymentReturnController::class, 'show'])
    ->whereNumber('subscription')->whereIn('issue', ['succes', 'echec'])->middleware('throttle:30,1')->name('subscription.payment.return');

// Journal des erreurs navigateur des pages de paiement (sans CSRF : page restée ouverte des heures)
Route::post('/journal-client', [\App\Http\Controllers\ClientErrorLogController::class, 'store'])
    ->middleware('throttle:20,1')
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
    ->name('client-errors.store');

/*
|--------------------------------------------------------------------------
| Restaurant Admin Routes
|--------------------------------------------------------------------------
*/

Route::prefix('dashboard')
    ->name('restaurant.')
    ->middleware(['auth', 'set.restaurant.scope', 'restaurant.active'])
    ->group(function () {
        // Dashboard (Livewire) - tous
        Route::get('/', \App\Livewire\Restaurant\Dashboard::class)->name('dashboard');

        // Écran d'attente de validation (accessible même en statut PENDING)
        Route::get('en-attente', fn () => view('pages.restaurant.pending'))
            ->withoutMiddleware('restaurant.active')->name('pending');

        // POS - Mode Caisse - tous
        Route::get('pos', \App\Livewire\Restaurant\POS::class)->name('pos');
        
        // Categories - admin uniquement
        Route::middleware('restaurant.admin')->group(function () {
            Route::get('categories', \App\Livewire\Restaurant\Categories::class)->name('categories.index');
            // Création / édition dans le composant Livewire : pas de pages create/show/edit (404 au lieu d'une erreur 500)
            Route::resource('categories', CategoryController::class)->only(['store', 'update', 'destroy']);
            Route::post('categories/reorder', [CategoryController::class, 'reorder'])->name('categories.reorder');
        });
        
        // Dishes - plats index et modifier pour tous, create/destroy/reorder/featured admin
        Route::get('plats', \App\Livewire\Restaurant\Dishes::class)->name('plats.index');
        Route::get('plats/nouveau', \App\Livewire\Restaurant\DishForm::class)->name('plats.create')->middleware('restaurant.admin');
        Route::get('plats/{dish}/modifier', \App\Livewire\Restaurant\DishForm::class)->name('plats.edit');
        Route::delete('plats/{dish}', [DishController::class, 'destroy'])->name('plats.destroy')->middleware('restaurant.admin');
        Route::patch('plats/{dish}/featured', [DishController::class, 'toggleFeatured'])->name('dishes.featured')->middleware('restaurant.admin');
        
        // Orders (Livewire) - tous (employés gèrent les commandes)
        Route::get('commandes', \App\Livewire\Restaurant\Orders::class)->name('orders');
        Route::get('commandes/board', [OrderController::class, 'board'])->name('orders.board');
        Route::get('commandes/kanban', [\App\Http\Controllers\Restaurant\OrderBoardController::class, 'index'])->name('orders.kanban');
        Route::get('commandes/kanban/data', [\App\Http\Controllers\Restaurant\OrderBoardController::class, 'data'])->name('orders.kanban.data')->middleware('throttle:30,1');
        Route::patch('commandes/{order}/kanban/status', [\App\Http\Controllers\Restaurant\OrderBoardController::class, 'updateStatus'])->name('orders.kanban.status');
        Route::get('commandes/rush', [\App\Http\Controllers\Restaurant\OrderRushController::class, 'index'])->name('orders.rush');
        Route::get('commandes/rush/data', [\App\Http\Controllers\Restaurant\OrderRushController::class, 'data'])->name('orders.rush.data')->middleware('throttle:30,1');
        Route::post('commandes/{order}/rush/confirm', [\App\Http\Controllers\Restaurant\OrderRushController::class, 'confirm'])->name('orders.rush.confirm');
        Route::post('commandes/{order}/rush/prepare', [\App\Http\Controllers\Restaurant\OrderRushController::class, 'startPreparing'])->name('orders.rush.prepare');
        Route::post('commandes/{order}/rush/ready', [\App\Http\Controllers\Restaurant\OrderRushController::class, 'markReady'])->name('orders.rush.ready');
        Route::post('commandes/{order}/rush/complete', [\App\Http\Controllers\Restaurant\OrderRushController::class, 'complete'])->name('orders.rush.complete');
        Route::get('commandes/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::patch('commandes/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.status');
        Route::get('commandes/{order}/print', [OrderController::class, 'print'])->name('orders.print');
        Route::post('commandes/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
        Route::post('commandes/{order}/refund', [OrderController::class, 'refund'])->name('orders.refund');
        
        // Order Modifications
        Route::prefix('commandes/{order}')->name('orders.')->group(function () {
            Route::post('items', [\App\Http\Controllers\Restaurant\OrderModificationController::class, 'addItem'])->name('items.add');
            Route::delete('items/{item}', [\App\Http\Controllers\Restaurant\OrderModificationController::class, 'removeItem'])->name('items.remove');
            Route::patch('items/{item}', [\App\Http\Controllers\Restaurant\OrderModificationController::class, 'updateItem'])->name('items.update');
        });

        // Customers - admin uniquement
        Route::middleware('restaurant.admin')->group(function () {
            Route::get('clients', [CustomerController::class, 'index'])->name('customers');
            Route::get('clients/export', [CustomerController::class, 'export'])->name('customers.export');
            Route::get('clients/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        });
        
        // Subscription - admin uniquement
        Route::middleware('restaurant.admin')->group(function () {
            Route::get('abonnement', [SubscriptionController::class, 'index'])->name('subscription');
            Route::get('abonnement/changer', [SubscriptionController::class, 'plans'])->name('subscription.plans');
            Route::post('abonnement/changer', [SubscriptionController::class, 'change'])->name('subscription.change');
            Route::post('abonnement/{subscription}/reprendre', [SubscriptionController::class, 'retryPayment'])->name('subscription.retry');
            // Paiement manuel Wave / Orange Money (secours Jeko), validé par un super admin
            Route::post('abonnement/{subscription}/paiement-manuel', [SubscriptionController::class, 'declareManualPayment'])
                ->middleware('throttle:10,1')->name('subscription.manual');
            Route::get('abonnement/factures', [SubscriptionController::class, 'invoices'])->name('subscription.invoices');
            Route::post('abonnement/convert-trial', [SubscriptionController::class, 'convertTrial'])->name('subscription.convertTrial');
            Route::get('abonnement/{subscription}/success', [SubscriptionController::class, 'success'])->name('subscription.success');
            Route::post('abonnement/{subscription}/cancel', [SubscriptionController::class, 'cancel'])->name('subscription.cancel');
        });
        
        // Delivery Management - requiert feature delivery
        Route::get('livraisons', \App\Livewire\Restaurant\Deliveries::class)->name('deliveries')->middleware('feature:delivery');
        // Ancienne gestion des livreurs du commerce : les livreurs sont désormais ceux de la
        // plateforme (attribués automatiquement), la page plantait (delivery_drivers.restaurant_id supprimée)
        Route::get('livreurs', fn () => redirect()->route('restaurant.deliveries')
            ->with('info', 'Les livreurs MenuPro sont attribués automatiquement à vos livraisons.'))
            ->name('delivery-drivers')->middleware('feature:delivery');

        // Colis — tous les plans (le commerçant paie la course par Jeko ou en espèces au livreur)
        Route::get('colis', \App\Livewire\Restaurant\Parcels::class)->name('parcels');

        // Profil — accessible à tous les membres (changement de mot de passe)
        Route::get('profil', \App\Livewire\Restaurant\Profile::class)->name('profile');

        // Settings (Livewire) - admin uniquement
        Route::get('parametres', \App\Livewire\Restaurant\Settings::class)->name('settings')->middleware('restaurant.admin');
        
        // Kitchen token generation (admin)
        Route::post('cuisine/generate-token', [\App\Http\Controllers\Restaurant\KitchenController::class, 'generateToken'])->name('kitchen.generate-token')->middleware('restaurant.admin');

        // TTS dashboard (même proxy ElevenLabs, accessible depuis le dashboard restaurant avec session)
        Route::post('tts', [\App\Http\Controllers\Restaurant\KitchenController::class, 'ttsDashboard'])->name('tts');

        // Génération token interface personnel
        Route::post('personnel/generate-token', [\App\Http\Controllers\Restaurant\StaffDisplayController::class, 'generateToken'])->name('staff.generate-token')->middleware('restaurant.admin');

        // QR Code
        Route::get('qr-code', [App\Http\Controllers\Restaurant\QRCodeController::class, 'index'])->name('qrcode');
        Route::get('qr-code/generate', [App\Http\Controllers\Restaurant\QRCodeController::class, 'generate'])->name('qrcode.generate');
        Route::post('qr-code/tables', [App\Http\Controllers\Restaurant\QRCodeController::class, 'updateTables'])->name('qrcode.update-tables');
        Route::get('qr-code/tables/download', [App\Http\Controllers\Restaurant\QRCodeController::class, 'downloadTableQR'])->name('qrcode.download-tables');
        Route::get('qr-code/social/download', [App\Http\Controllers\Restaurant\QRCodeController::class, 'downloadSocialCard'])->name('qrcode.download-social');
        Route::get('qr-code/tables/{tableNumber}/preview', [App\Http\Controllers\Restaurant\QRCodeController::class, 'previewTableQR'])->name('qrcode.preview-table');

        // Hotel Rooms QR (Pro+)
        Route::middleware('feature:hotel_rooms')->group(function () {
            Route::get('chambres', [App\Http\Controllers\Restaurant\HotelRoomController::class, 'index'])->name('rooms.index');
            Route::post('chambres', [App\Http\Controllers\Restaurant\HotelRoomController::class, 'store'])->name('rooms.store');
            Route::put('chambres/{room}', [App\Http\Controllers\Restaurant\HotelRoomController::class, 'update'])->name('rooms.update');
            Route::delete('chambres/{room}', [App\Http\Controllers\Restaurant\HotelRoomController::class, 'destroy'])->name('rooms.destroy');
            Route::get('chambres/download-pdf', [App\Http\Controllers\Restaurant\HotelRoomController::class, 'downloadPdf'])->name('rooms.download-pdf');
        });

        // Espaces (Plan GOLD)
        Route::middleware(['restaurant.admin', 'feature:multi_spaces'])->group(function () {
            Route::get('espaces', \App\Livewire\Restaurant\Spaces::class)->name('spaces');
            Route::get('serveurs', \App\Livewire\Restaurant\Waiters::class)->name('waiters');
            Route::post('serveurs/generate-token', [\App\Http\Controllers\Restaurant\WaiterController::class, 'generateToken'])->name('waiter.generate-token');
        });

        // Sélecteur d'espace actif — accessible à tous les membres authentifiés du restaurant
        Route::post('espaces/select', function (\Illuminate\Http\Request $request) {
            $spaceId = $request->input('space_id') ? (int) $request->input('space_id') : null;
            session(['current_space_id' => $spaceId]);
            return back();
        })->name('spaces.select');
        
        // Reviews, Taxes - admin uniquement (tous plans)
        Route::middleware('restaurant.admin')->group(function () {
            Route::get('avis', \App\Livewire\Restaurant\Reviews::class)->name('reviews');
            Route::get('taxes-frais', \App\Livewire\Restaurant\TaxesAndFees::class)->name('taxes-fees');
        });

        // Promo Codes, Analytics, Reports, Expenses, Profitability - plan Pro+ requis
        Route::middleware(['restaurant.admin', 'feature:analytics'])->group(function () {
            Route::get('codes-promo', \App\Livewire\Restaurant\PromoCodes::class)->name('promo-codes');
            Route::get('statistiques', \App\Livewire\Restaurant\Analytics::class)->name('analytics');
            Route::get('rapports', \App\Livewire\Restaurant\Reports::class)->name('reports');
            Route::get('rapports/export-pdf', [\App\Http\Controllers\Restaurant\ReportExportController::class, 'pdf'])->name('reports.export-pdf');
            Route::get('depenses', \App\Livewire\Restaurant\Expenses::class)->name('expenses');
            // Rentabilité par plat : plan Pro (stock par ingrédient)
            Route::get('rentabilite', \App\Livewire\Restaurant\DishProfitability::class)->name('profitability')
                ->middleware('feature:ingredient_stock');
        });

        // Stock simple (stock journalier) - plan Restaurant et +
        // (feature posée par route : un Stand qui ouvre « Ingrédients » se voit proposer le plan Pro, pas Restaurant)
        Route::prefix('stock')->name('stock.')->group(function () {
            Route::get('journalier', \App\Livewire\Restaurant\DailyStock::class)->name('daily')->middleware('feature:stock');

            // Stock par ingrédient (recettes, fournisseurs, alertes) - plan Pro et +
            Route::middleware('feature:ingredient_stock')->group(function () {
                Route::middleware('restaurant.admin')->group(function () {
                    // Seules les actions existantes du contrôleur (les autres renvoyaient une erreur 500)
                    Route::resource('categories-ingredients', IngredientCategoryController::class)
                        ->parameters(['categories-ingredients' => 'ingredientCategory'])->except(['create', 'show', 'edit']);
                    Route::resource('fournisseurs', SupplierController::class)->parameters(['fournisseurs' => 'supplier'])->except(['create', 'edit']);
                    Route::post('fournisseurs/{supplier}/link-ingredient', [SupplierController::class, 'linkIngredient'])->name('suppliers.link-ingredient');
                    Route::delete('fournisseurs/{supplier}/ingredients/{ingredient}', [SupplierController::class, 'unlinkIngredient'])->name('suppliers.unlink-ingredient');
                    Route::get('rapport', [IngredientController::class, 'report'])->name('report');
                });

                Route::resource('ingredients', IngredientController::class)->except(['create']);
                Route::post('ingredients/{ingredient}/entry', [IngredientController::class, 'addStock'])->name('ingredients.entry');
                Route::post('ingredients/{ingredient}/exit', [IngredientController::class, 'removeStock'])->name('ingredients.exit');
                Route::post('ingredients/{ingredient}/adjustment', [IngredientController::class, 'adjust'])->name('ingredients.adjustment');
                Route::post('ingredients/{ingredient}/waste', [IngredientController::class, 'recordWaste'])->name('ingredients.waste');
                Route::get('ingredients/{ingredient}/movements', [IngredientController::class, 'movements'])->name('ingredients.movements');
                Route::get('alertes', [IngredientController::class, 'alerts'])->name('alerts');
                Route::get('export', [IngredientController::class, 'export'])->name('export');
                Route::get('mise-a-jour', \App\Livewire\Restaurant\BulkStockUpdate::class)->name('bulk-update');
            });
        });
        
        // Team Management - admin uniquement
        Route::get('equipe', \App\Livewire\Restaurant\Team::class)->name('team')->middleware('restaurant.admin');
        
        // Reservations - admin uniquement
        Route::middleware('restaurant.admin')->group(function () {
            Route::get('reservations', \App\Livewire\Restaurant\Reservations::class)->name('reservations.index');
            Route::get('reservations/{reservation}', [\App\Http\Controllers\Restaurant\ReservationController::class, 'show'])->name('reservations.show');
            Route::patch('reservations/{reservation}/status', [\App\Http\Controllers\Restaurant\ReservationController::class, 'updateStatus'])->name('reservations.status');
        });

        // Jeko Onboarding
        Route::get('jeko', [\App\Http\Controllers\Restaurant\JekoOnboardingController::class, 'show'])
            ->name('jeko.onboarding')
            ->middleware('restaurant.admin');
        Route::post('jeko', [\App\Http\Controllers\Restaurant\JekoOnboardingController::class, 'submit'])
            ->name('jeko.submit')
            ->middleware('restaurant.admin');
        // Dossier KYC exigé par Jèko (demandes envoyées avant novembre 2026)
        Route::post('jeko/dossier', [\App\Http\Controllers\Restaurant\JekoOnboardingController::class, 'completeKyc'])
            ->name('jeko.kyc')
            ->middleware(['restaurant.admin', 'throttle:10,1']);
    });

/*
|--------------------------------------------------------------------------
| Super Admin Routes
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| MenuPro Commando - Dashboard Agent (authentifié)
|--------------------------------------------------------------------------
*/
Route::prefix('commando')->name('commando.')->middleware(['auth', 'commando.agent'])->group(function () {
    Route::get('/dashboard', function () {
        return redirect('/crm');
    })->name('dashboard');
    Route::get('/carte', [\App\Http\Controllers\Commando\AgentDashboardController::class, 'card'])->name('card');
    Route::get('/carte/download/pdf', [\App\Http\Controllers\Commando\AgentDashboardController::class, 'downloadPdf'])->name('card.download.pdf');
});

// Super admin dedicated login (separate from restaurant login)
Route::middleware('guest')->group(function () {
    Route::get('/admin/login', [LoginController::class, 'adminCreate'])->name('admin.login');
    Route::post('/admin/login', [LoginController::class, 'adminStore'])->middleware('throttle:5,1')->name('admin.login.post');
});

// Fin d'impersonation : hors du groupe super.admin, car pendant l'impersonation l'utilisateur
// connecté est le propriétaire du restaurant (la route était donc inatteignable). Le
// contrôleur vérifie impersonating_from en session et que ce compte est bien super-admin.
Route::post('/admin/restaurants/stop-impersonation', [RestaurantController::class, 'stopImpersonation'])
    ->middleware('auth')
    ->name('super-admin.restaurants.stop-impersonation');

Route::prefix('admin')
    ->name('super-admin.')
    ->middleware(['auth', 'super.admin', 'admin.section'])
    ->group(function () {
        // Aucune section attribuée — accessible même sans section (atterrissage de repli)
        Route::get('aucun-acces', fn () => view('pages.super-admin.no-access'))
            ->withoutMiddleware('admin.section')->name('no-access');

        // Dashboard
        Route::get('/', [SuperAdminDashboardController::class, 'index'])->name('dashboard');

        // MenuPro Commando - Gestion des agents
        Route::prefix('commando')->name('commando.')->group(function () {
            Route::get('/agents', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'index'])->name('agents.index');
            Route::get('/agents/export', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'export'])->name('agents.export');
            Route::get('/agents/export-commissions', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'exportCommissions'])->name('agents.export-commissions');
            Route::get('/agents/{agent}', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'show'])->name('agents.show');
            Route::post('/agents/{agent}/approve', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'approve'])->name('agents.approve');
            Route::post('/agents/{agent}/reject', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'reject'])->name('agents.reject');
            Route::post('/agents/{agent}/ban', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'ban'])->name('agents.ban');
            Route::post('/agents/{agent}/unban', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'unban'])->name('agents.unban');
            Route::post('/agents/{agent}/commission', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'addCommission'])->name('agents.commission');
            Route::post('/agents/{agent}/transactions/{transaction}/withdrawal-pay', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'withdrawalPay'])->name('agents.withdrawal.pay');
            Route::post('/agents/{agent}/transactions/{transaction}/withdrawal-reject', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'withdrawalReject'])->name('agents.withdrawal.reject');
            Route::delete('/agents/{agent}', [\App\Http\Controllers\SuperAdmin\CommandoAgentController::class, 'destroy'])->name('agents.destroy');
        });
        
        // Programme « Représentant de ville » : candidatures
        Route::get('candidatures-representants', [\App\Http\Controllers\SuperAdmin\PartnerApplicationController::class, 'index'])->name('partner-applications.index');
        Route::get('candidatures-representants/{application}', [\App\Http\Controllers\SuperAdmin\PartnerApplicationController::class, 'show'])->name('partner-applications.show');
        Route::put('candidatures-representants/{application}', [\App\Http\Controllers\SuperAdmin\PartnerApplicationController::class, 'update'])->name('partner-applications.update');
        Route::get('candidatures-representants/{application}/piece-jointe', [\App\Http\Controllers\SuperAdmin\PartnerApplicationController::class, 'attachment'])->name('partner-applications.attachment');
        Route::post('candidatures-representants/{application}/creer-representant', [\App\Http\Controllers\SuperAdmin\PartnerApplicationController::class, 'createRepresentative'])->name('partner-applications.create-representative');

        // Représentants de ville
        Route::get('representants', [\App\Http\Controllers\SuperAdmin\RepresentativeController::class, 'index'])->name('representatives.index');
        Route::get('representants/export', [\App\Http\Controllers\SuperAdmin\RepresentativeController::class, 'export'])->name('representatives.export');
        Route::get('representants/{representative}', [\App\Http\Controllers\SuperAdmin\RepresentativeController::class, 'show'])->whereNumber('representative')->name('representatives.show');
        Route::put('representants/{representative}', [\App\Http\Controllers\SuperAdmin\RepresentativeController::class, 'update'])->whereNumber('representative')->name('representatives.update');
        Route::post('representants/{representative}/calculer', [\App\Http\Controllers\SuperAdmin\RepresentativeController::class, 'compute'])->whereNumber('representative')->name('representatives.compute');

        // Campagnes QR (bâches, affiches)
        Route::get('campagnes-qr', [\App\Http\Controllers\SuperAdmin\QrCampaignController::class, 'index'])->name('qr-campaigns.index');
        Route::post('campagnes-qr', [\App\Http\Controllers\SuperAdmin\QrCampaignController::class, 'store'])->name('qr-campaigns.store');
        Route::get('campagnes-qr/{campaign}', [\App\Http\Controllers\SuperAdmin\QrCampaignController::class, 'show'])->name('qr-campaigns.show');
        Route::put('campagnes-qr/{campaign}', [\App\Http\Controllers\SuperAdmin\QrCampaignController::class, 'update'])->name('qr-campaigns.update');
        Route::get('campagnes-qr/{campaign}/qr.png', [\App\Http\Controllers\SuperAdmin\QrCampaignController::class, 'png'])->name('qr-campaigns.png');
        Route::get('campagnes-qr/{campaign}/qr.svg', [\App\Http\Controllers\SuperAdmin\QrCampaignController::class, 'svg'])->name('qr-campaigns.svg');

        // Restaurants Management
        Route::get('restaurants/export', [RestaurantController::class, 'export'])->name('restaurants.export');
        Route::resource('restaurants', RestaurantController::class)->only(['index', 'show', 'update', 'destroy']);
        Route::post('restaurants/{restaurant}/approve', [RestaurantController::class, 'approve'])->name('restaurants.approve');
        // Visibilité sur app.menupro.ci (is_on_platform), avec contrôle GPS + catégorie
        Route::post('restaurants/{restaurant}/plateforme', [RestaurantController::class, 'togglePlatform'])->name('restaurants.platform');
        Route::post('restaurants/{restaurant}/reject', [RestaurantController::class, 'reject'])->name('restaurants.reject');
        Route::post('restaurants/{restaurant}/suspend', [RestaurantController::class, 'suspend'])->name('restaurants.suspend');
        Route::post('restaurants/{restaurant}/reactivate', [RestaurantController::class, 'reactivate'])->name('restaurants.reactivate');
        Route::post('restaurants/{restaurant}/impersonate', [RestaurantController::class, 'impersonate'])->name('restaurants.impersonate');
        Route::post('restaurants/{restaurant}/extend-subscription', [RestaurantController::class, 'extendSubscription'])->name('restaurants.extend-subscription');
        Route::post('restaurants/{restaurant}/verify', [RestaurantController::class, 'verify'])->name('restaurants.verify');
        Route::post('restaurants/{restaurant}/unverify', [RestaurantController::class, 'unverify'])->name('restaurants.unverify');
        Route::post('restaurants/{restaurant}/toggle-demo', [RestaurantController::class, 'toggleDemo'])->name('restaurants.toggle-demo');

        // Orders
        Route::get('commandes', [\App\Http\Controllers\SuperAdmin\OrderController::class, 'index'])->name('orders.index');
        Route::get('commandes/{id}', [\App\Http\Controllers\SuperAdmin\OrderController::class, 'show'])->name('orders.show');

        // Live Orders feed
        Route::get('commandes-live', [\App\Http\Controllers\SuperAdmin\LiveOrderController::class, 'index'])->name('orders.live');
        Route::get('api/live-orders', [\App\Http\Controllers\SuperAdmin\LiveOrderController::class, 'liveOrders'])->name('api.live-orders');

        // Deliveries Dashboard
        Route::get('livraisons', [\App\Http\Controllers\SuperAdmin\DeliveryDashboardController::class, 'index'])->name('deliveries.index');
        Route::get('api/live-deliveries', [\App\Http\Controllers\SuperAdmin\DeliveryDashboardController::class, 'liveDeliveries'])->name('api.live-deliveries');

        // Colis
        Route::prefix('colis')->name('parcels.')->group(function () {
            Route::get('/', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'index'])->name('index');
            Route::get('tarifs', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'tariffs'])->name('tariffs');
            Route::put('tarifs/{city}', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'updateTariff'])->name('tariffs.update');
            Route::get('facturation-partenaires', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'billing'])->name('billing');
            Route::get('{parcel}', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'show'])->name('show');
            Route::post('{parcel}/annuler', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'cancel'])->name('cancel');
            Route::post('{parcel}/rembourse', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'refunded'])->name('refunded');
            Route::post('{parcel}/debloquer-code', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'unlock'])->name('unlock');
            Route::post('{parcel}/commission-recue', [\App\Http\Controllers\SuperAdmin\ParcelController::class, 'settleCash'])->name('settle-cash');
        });

        // Partenaires livraison (API colis)
        Route::prefix('partenaires-livraison')->name('partners.')->group(function () {
            Route::get('/', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'index'])->name('index');
            Route::get('nouveau', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'store'])->name('store');
            Route::get('{partner}', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'show'])->name('show');
            Route::put('{partner}', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'update'])->name('update');
            Route::post('{partner}/cle', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'regenerateKey'])->name('regenerate-key');
            Route::post('{partner}/secret', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'regenerateSecret'])->name('regenerate-secret');
            Route::post('{partner}/test-webhook', [\App\Http\Controllers\SuperAdmin\DeliveryPartnerController::class, 'testWebhook'])->name('test-webhook');
        });

        // Subscriptions Management
        Route::get('abonnements', [\App\Http\Controllers\SuperAdmin\SubscriptionController::class, 'index'])->name('subscriptions.index');
        // Relances : commerces à appeler (avant {subscription} pour ne pas être capturé)
        Route::get('abonnements/relances', [\App\Http\Controllers\SuperAdmin\SubscriptionFollowupController::class, 'index'])->name('subscriptions.followups.index');
        Route::post('abonnements/relances/{restaurant}', [\App\Http\Controllers\SuperAdmin\SubscriptionFollowupController::class, 'store'])->name('subscriptions.followups.store');
        Route::get('abonnements/{subscription}', [\App\Http\Controllers\SuperAdmin\SubscriptionController::class, 'show'])->name('subscriptions.show');
        Route::get('abonnements/export/csv', [\App\Http\Controllers\SuperAdmin\SubscriptionController::class, 'export'])->name('subscriptions.export');
        // Paiement manuel (Wave / Orange Money) : validation ou refus par le super admin
        Route::post('abonnements/{subscription}/valider-paiement', [\App\Http\Controllers\SuperAdmin\SubscriptionController::class, 'validatePayment'])->name('subscriptions.validate-payment');
        Route::post('abonnements/{subscription}/refuser-paiement', [\App\Http\Controllers\SuperAdmin\SubscriptionController::class, 'rejectPayment'])->name('subscriptions.reject-payment');

        // Plans Management
        Route::resource('plans', PlanController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::post('plans/reorder', [PlanController::class, 'reorder'])->name('plans.reorder');

        // Users Management
        Route::resource('utilisateurs', UserController::class)->parameters(['utilisateurs' => 'user'])->only(['index', 'show', 'store', 'update', 'destroy']);
        Route::post('utilisateurs/{user}/suspend', [UserController::class, 'suspend'])->name('users.suspend');
        Route::post('utilisateurs/{user}/reactivate', [UserController::class, 'reactivate'])->name('users.reactivate');
        Route::post('utilisateurs/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
        Route::post('utilisateurs/{user}/toggle', [UserController::class, 'toggle'])->name('users.toggle');
        Route::post('utilisateurs/{user}/change-role', [UserController::class, 'changeRole'])->name('users.change-role');
        
        // Statistics
        Route::get('statistiques', [StatsController::class, 'index'])->name('stats');
        Route::get('statistiques/revenue', [StatsController::class, 'revenue'])->name('stats.revenue');
        Route::get('statistiques/growth', [StatsController::class, 'growth'])->name('stats.growth');
        Route::get('statistiques/export', [StatsController::class, 'export'])->name('stats.export');
        
        // Activity Logs
        Route::get('activite', [ActivityController::class, 'index'])->name('activity');
        // export avant {log} : sinon « export » était capturé comme identifiant de log (404)
        Route::get('activite/export', [ActivityController::class, 'export'])->name('activity.export');
        Route::get('activite/{log}', [ActivityController::class, 'show'])->name('activity.show');
        
        // Transactions
        Route::get('transactions', [\App\Http\Controllers\SuperAdmin\TransactionController::class, 'index'])->name('transactions.index');
        Route::get('transactions/export', [\App\Http\Controllers\SuperAdmin\TransactionController::class, 'export'])->name('transactions.export');

        // Finances (Wallets, Payouts, Commissions)
        Route::get('finances', [\App\Http\Controllers\SuperAdmin\FinanceController::class, 'index'])->name('finances.index');
        Route::get('finances/retraits', [\App\Http\Controllers\SuperAdmin\FinanceController::class, 'payouts'])->name('finances.payouts');
        Route::get('finances/commissions', [\App\Http\Controllers\SuperAdmin\FinanceController::class, 'commissions'])->name('finances.commissions');
        // Journal des transactions (registre unique ledger_entries)
        Route::get('finances/transactions', [\App\Http\Controllers\SuperAdmin\LedgerController::class, 'index'])->name('finances.ledger.index');
        Route::get('finances/transactions/export', [\App\Http\Controllers\SuperAdmin\LedgerController::class, 'export'])->name('finances.ledger.export');
        Route::post('finances/transactions/frais', [\App\Http\Controllers\SuperAdmin\LedgerController::class, 'updateFees'])->name('finances.ledger.fees');
        Route::get('finances/transactions/{entry}', [\App\Http\Controllers\SuperAdmin\LedgerController::class, 'show'])->whereNumber('entry')->name('finances.ledger.show');
        // Gestion des reversements échoués
        Route::get('finances/reversements-echoues', [\App\Http\Controllers\SuperAdmin\FinanceController::class, 'failedPayouts'])->name('finances.failed-payouts');
        Route::post('finances/reversements/{order}/relancer', [\App\Http\Controllers\SuperAdmin\FinanceController::class, 'retryPayout'])->name('finances.retry-payout');
        Route::post('finances/reversements/{order}/manuel', [\App\Http\Controllers\SuperAdmin\FinanceController::class, 'markPayoutManual'])->name('finances.mark-manual');
        Route::post('finances/reversements/relancer-tous', [\App\Http\Controllers\SuperAdmin\FinanceController::class, 'retryAllPayouts'])->name('finances.retry-all');
        
        // Announcements
        Route::resource('annonces', \App\Http\Controllers\SuperAdmin\AnnouncementController::class)->parameters(['annonces' => 'announcement'])->names('announcements')->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);
        Route::post('annonces/{announcement}/send-emails', [\App\Http\Controllers\SuperAdmin\AnnouncementController::class, 'sendEmails'])->name('announcements.send-emails');

        // Promo Banners
        Route::resource('promo-banners', \App\Http\Controllers\SuperAdmin\PromoBannerController::class)->names('promo-banners')->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);
        Route::post('promo-banners/{promoBanner}/toggle', [\App\Http\Controllers\SuperAdmin\PromoBannerController::class, 'toggleActive'])->name('promo-banners.toggle');
        
        // Live Dashboard API
        Route::get('api/live-stats', [SuperAdminDashboardController::class, 'liveStats'])->name('api.live-stats')->middleware('throttle:20,1');
        // Sidebar badges + notifications (polling)
        Route::get('api/sidebar-badges', [\App\Http\Controllers\SuperAdmin\SidebarApiController::class, 'badges'])->name('api.sidebar-badges')->middleware('throttle:20,1');
        Route::get('api/notifications', [\App\Http\Controllers\SuperAdmin\NotificationController::class, 'index'])->name('api.notifications');
        Route::post('api/notifications/mark-read', [\App\Http\Controllers\SuperAdmin\NotificationController::class, 'markAsRead'])->name('api.notifications.mark-read');
        
        // Livreurs
        Route::get('livreurs', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'index'])->name('drivers.index');
        Route::get('livreurs/create', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'create'])->name('drivers.create');
        Route::post('livreurs', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'store'])->name('drivers.store');
        Route::get('livreurs/{driver}', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'show'])->name('drivers.show');
        Route::post('livreurs/{driver}/approve', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'approve'])->name('drivers.approve');
        Route::post('livreurs/{driver}/reject', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'reject'])->name('drivers.reject');
        Route::post('livreurs/{driver}/suspend', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'suspend'])->name('drivers.suspend');
        Route::post('livreurs/{driver}/reactivate', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'reactivate'])->name('drivers.reactivate');
        Route::post('livreurs/courses/{delivery}/debloquer', [\App\Http\Controllers\SuperAdmin\DeliveryDriverController::class, 'unstickDelivery'])->name('drivers.unstick-delivery');

        // Clients
        Route::get('clients', [\App\Http\Controllers\SuperAdmin\CustomerController::class, 'index'])->name('customers.index');
        Route::get('clients/{id}', [\App\Http\Controllers\SuperAdmin\CustomerController::class, 'show'])->name('customers.show');

        // Villes de livraison
        Route::get('villes-livraison', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'index'])->name('delivery-cities.index');
        Route::post('villes-livraison', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'store'])->name('delivery-cities.store');
        Route::get('villes-livraison/{city}', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'show'])->name('delivery-cities.show');
        Route::put('villes-livraison/{city}', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'update'])->name('delivery-cities.update');
        Route::delete('villes-livraison/{city}', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'destroy'])->name('delivery-cities.destroy');
        Route::post('villes-livraison/{city}/toggle', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'toggle'])->name('delivery-cities.toggle');
        Route::post('villes-livraison/{city}/zones', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'storeZone'])->name('delivery-cities.zones.store');
        Route::post('villes-livraison/zones/{zone}/toggle', [\App\Http\Controllers\SuperAdmin\DeliveryCityController::class, 'toggleZone'])->name('delivery-cities.zones.toggle');

        // Tarifs par quartiers (matrice zone→zone)
        Route::get('villes-livraison/{city}/tarifs-quartiers', [\App\Http\Controllers\SuperAdmin\DeliveryZonePricingController::class, 'index'])->name('delivery.zone-pricing.index');
        Route::post('villes-livraison/{city}/tarifs-quartiers', [\App\Http\Controllers\SuperAdmin\DeliveryZonePricingController::class, 'store'])->name('delivery.zone-pricing.store');

        // Zones de livraison (legacy)
        Route::get('zones-livraison', [\App\Http\Controllers\SuperAdmin\DeliveryZoneController::class, 'index'])->name('delivery-zones.index');
        Route::post('zones-livraison', [\App\Http\Controllers\SuperAdmin\DeliveryZoneController::class, 'store'])->name('delivery-zones.store');
        Route::put('zones-livraison/{zone}', [\App\Http\Controllers\SuperAdmin\DeliveryZoneController::class, 'update'])->name('delivery-zones.update');
        Route::delete('zones-livraison/{zone}', [\App\Http\Controllers\SuperAdmin\DeliveryZoneController::class, 'destroy'])->name('delivery-zones.destroy');
        Route::post('zones-livraison/{zone}/toggle', [\App\Http\Controllers\SuperAdmin\DeliveryZoneController::class, 'toggle'])->name('delivery-zones.toggle');

        // Notifications Push
        Route::get('push-notifications', [\App\Http\Controllers\SuperAdmin\PushNotificationController::class, 'index'])->name('push.index');
        Route::post('push-notifications/send', [\App\Http\Controllers\SuperAdmin\PushNotificationController::class, 'send'])->name('push.send');

        // System Settings
        Route::get('parametres', [SuperAdminDashboardController::class, 'settings'])->name('settings');
        Route::post('parametres', [SuperAdminDashboardController::class, 'updateSettings'])->name('settings.update');
        Route::post('parametres/hero-image/supprimer', [SuperAdminDashboardController::class, 'deleteHeroImage'])->name('settings.delete-hero-image');
        Route::post('parametres/hero-image/{slot}/supprimer', [SuperAdminDashboardController::class, 'deleteHeroSlot'])->name('settings.delete-hero-slot')->whereIn('slot', ['1', '2', '3']);
        Route::post('parametres/apk', [SuperAdminDashboardController::class, 'uploadApk'])->name('settings.upload-apk');
        Route::post('parametres/test-whatsapp', [SuperAdminDashboardController::class, 'testWhatsapp'])->name('settings.test-whatsapp');

        // Jeko Sub-Merchants
        Route::get('jeko', [\App\Http\Controllers\SuperAdmin\JekoSubMerchantController::class, 'index'])->name('jeko.index');
        Route::get('jeko/{jekoSubMerchant}', [\App\Http\Controllers\SuperAdmin\JekoSubMerchantController::class, 'show'])->name('jeko.show');
        Route::post('jeko/{jekoSubMerchant}/approve', [\App\Http\Controllers\SuperAdmin\JekoSubMerchantController::class, 'approve'])->name('jeko.approve');
        Route::post('jeko/{jekoSubMerchant}/reject', [\App\Http\Controllers\SuperAdmin\JekoSubMerchantController::class, 'reject'])->name('jeko.reject');
        Route::post('jeko/{jekoSubMerchant}/relancer', [\App\Http\Controllers\SuperAdmin\JekoSubMerchantController::class, 'retry'])->name('jeko.retry');

        // Jeko API Test
        Route::get('jeko-test', [\App\Http\Controllers\SuperAdmin\JekoTestController::class, 'index'])->name('jeko.test');

        // Payment Settings
        Route::get('payment-settings', [\App\Http\Controllers\SuperAdmin\PaymentSettingsController::class, 'index'])->name('payment-settings.index');
        Route::put('payment-settings/{paymentSetting}', [\App\Http\Controllers\SuperAdmin\PaymentSettingsController::class, 'update'])->name('payment-settings.update');
    });

/*
|--------------------------------------------------------------------------
| Restaurant Public Routes (Client Ordering)
|--------------------------------------------------------------------------
*/

Route::prefix('r/{slug}')->name('r.')->group(function () {
    // Menu (Livewire) — bloqué si le restaurant n'est pas ACTIVE (PENDING/SUSPENDED/EXPIRED)
    Route::get('/', \App\Livewire\Public\RestaurantMenu::class)->name('menu')->middleware('restaurant.active');

    // Manifest PWA du restaurant : l'appli installée depuis le menu ouvre ce menu
    Route::get('/manifest.webmanifest', \App\Http\Controllers\Public\RestaurantManifestController::class)
        ->name('manifest')->middleware('throttle:60,1');

    // Checkout (Livewire) — même garde : pas de nouvelle commande sur un restaurant non actif
    Route::get('/commander', \App\Livewire\Public\Checkout::class)->name('checkout')->middleware('restaurant.active');
    
    // Order Status (secured with tracking token)
    Route::get('/commande/{token}', [OrderStatusController::class, 'show'])->name('order.status')->middleware('throttle:30,1');
    Route::get('/commande/{token}/json', [OrderStatusController::class, 'status'])->name('order.status.json')->middleware('throttle:60,1');
    Route::get('/commande/{token}/recu', [OrderStatusController::class, 'receipt'])->name('order.receipt')->middleware('throttle:15,1');
    
    // Reviews (secured with tracking token)
    Route::get('/commande/{token}/avis', [\App\Http\Controllers\Public\ReviewController::class, 'create'])->name('review.create');
    Route::post('/commande/{token}/avis', [\App\Http\Controllers\Public\ReviewController::class, 'store'])->name('review.store');
    
    // Reservations
    Route::post('/reservations', [\App\Http\Controllers\Public\ReservationController::class, 'store'])->name('reservations.store')->middleware('throttle:5,1');

    // Service Requests (appel du personnel)
    Route::post('/service-request', [\App\Http\Controllers\Public\ServiceRequestController::class, 'store'])->name('service-request.store')->middleware('throttle:10,1');
    
    // Payment Callbacks
    Route::get('/commande/{order}/success', [CheckoutController::class, 'success'])->name('order.success')->middleware('throttle:20,1');
    Route::get('/commande/{order}/cancel', [CheckoutController::class, 'cancel'])->name('order.cancel')->middleware('throttle:20,1');

    // Jeko payment status polling (called from JS every 3s)
    Route::get('/jeko/status/{order}', [CheckoutController::class, 'jekoStatus'])
        ->name('jeko.status')
        ->middleware('throttle:20,1');
    
    // Order Modifications (Public - secured with tracking token)
    Route::prefix('commande/{token}')->name('order.')->group(function () {
        Route::post('items', [\App\Http\Controllers\Public\OrderModificationController::class, 'addItem'])->name('items.add');
        Route::delete('items/{item}', [\App\Http\Controllers\Public\OrderModificationController::class, 'removeItem'])->name('items.remove');
        Route::patch('items/{item}', [\App\Http\Controllers\Public\OrderModificationController::class, 'updateItem'])->name('items.update');
    });
});

/*
|--------------------------------------------------------------------------
| Driver Mobile App (token-secured, no auth)
|--------------------------------------------------------------------------
*/

Route::prefix('livreur/{token}')->middleware('throttle:30,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\Public\DriverController::class, 'dashboard'])->name('driver.dashboard');
    Route::get('/data', [\App\Http\Controllers\Public\DriverController::class, 'data'])->name('driver.data');
    Route::post('/deliveries/{delivery}/status', [\App\Http\Controllers\Public\DriverController::class, 'updateStatus'])->name('driver.update-status');
    Route::post('/location', [\App\Http\Controllers\Public\DriverController::class, 'updateLocation'])->name('driver.update-location');
});

/*
|--------------------------------------------------------------------------
| Kitchen Display System (token-secured, no auth)
|--------------------------------------------------------------------------
*/

Route::prefix('personnel/{token}')->name('staff.')->middleware('throttle:120,1')->group(function () {
    Route::get('/',         [\App\Http\Controllers\Restaurant\StaffDisplayController::class, 'display'])->name('display');
    Route::get('/data',     [\App\Http\Controllers\Restaurant\StaffDisplayController::class, 'data'])->name('data');
    Route::post('/done/{id}', [\App\Http\Controllers\Restaurant\StaffDisplayController::class, 'markDone'])->name('done');
});

Route::prefix('cuisine/{token}')->middleware('throttle:120,1')->group(function () {
    Route::get('/',  [\App\Http\Controllers\Restaurant\KitchenController::class, 'display'])->name('kitchen.display');
    Route::get('/data', [\App\Http\Controllers\Restaurant\KitchenController::class, 'data'])->name('kitchen.data');
    Route::get('/summary', [\App\Http\Controllers\Restaurant\KitchenController::class, 'dailySummary'])->name('kitchen.summary');
    Route::post('/tts', [\App\Http\Controllers\Restaurant\KitchenController::class, 'tts'])->name('kitchen.tts');
    Route::post('/orders/{order}/status', [\App\Http\Controllers\Restaurant\KitchenController::class, 'updateStatus'])->name('kitchen.update-status');
    Route::post('/items/{item}/prepared', [\App\Http\Controllers\Restaurant\KitchenController::class, 'markItemPrepared'])->name('kitchen.item-prepared');
    Route::delete('/items/{item}/prepared', [\App\Http\Controllers\Restaurant\KitchenController::class, 'unmarkItemPrepared'])->name('kitchen.item-unprepared');
    Route::post('/service-requests/{serviceRequest}/done', [\App\Http\Controllers\Restaurant\KitchenController::class, 'serviceRequestDone'])->name('kitchen.service-request.done');
});

// Accepter / refuser une commande depuis une notification (lien signé 30 min, sans connexion :
// voir App\Http\Controllers\OrderActionController). La signature est vérifiée dans le contrôleur
// pour afficher une page claire si le lien a expiré ; le POST est aussi protégé par le CSRF.
Route::prefix('commande-a-traiter/{order}')->name('order-action.')->whereNumber('order')
    ->middleware('throttle:30,1')->group(function () {
        Route::get('/', [\App\Http\Controllers\OrderActionController::class, 'show'])->name('show');
        Route::post('/', [\App\Http\Controllers\OrderActionController::class, 'handle'])->name('handle');
    });

// Interface serveur (token public, comme cuisine et personnel)
Route::prefix('serveur/{token}')->name('waiter.')->middleware('throttle:120,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\Restaurant\WaiterController::class, 'display'])->name('display');
    Route::post('/auth', [\App\Http\Controllers\Restaurant\WaiterController::class, 'authenticatePin'])->name('auth');
    Route::get('/data', [\App\Http\Controllers\Restaurant\WaiterController::class, 'data'])->name('data');
});

/*
|--------------------------------------------------------------------------
| Geocoding API Routes (Public)
|--------------------------------------------------------------------------
*/

Route::prefix('api/geocoding')->name('api.geocoding.')->middleware('throttle:30,1')->group(function () {
    Route::get('/search', [\App\Http\Controllers\Public\GeocodingController::class, 'search'])->name('search');
    Route::get('/reverse', [\App\Http\Controllers\Public\GeocodingController::class, 'reverse'])->name('reverse');
    Route::get('/delivery-cities', [\App\Http\Controllers\Public\GeocodingController::class, 'deliveryCities'])->name('delivery-cities');
});

/*
|--------------------------------------------------------------------------
| Webhook Routes
|--------------------------------------------------------------------------
*/

// Pièces justificatives (CNI, permis, pièce d'identité, RCCM) : lien signé qui expire
// (App\Support\PrivateDocuments), fichiers hors du dossier public
Route::get('/documents-prives/{p}', [\App\Http\Controllers\PrivateDocumentController::class, 'show'])
    ->middleware(['signed', 'throttle:60,1'])
    ->where('p', '[A-Za-z0-9_-]+')
    ->name('private-documents.show');

Route::prefix('webhooks')->withoutMiddleware(['web'])->group(function () {
    Route::post('/wave', [\App\Http\Controllers\Webhook\WaveWebhookController::class, 'handle'])->name('webhooks.wave');
    // MoneyFusion désactivé — Jeko est l'unique passerelle d'abonnement.
    // Réactiver cette route (+ la carte admin) pour remettre MoneyFusion en service.
    // Route::post('/moneyfusion', [\App\Http\Controllers\Webhook\MoneyFusionWebhookController::class, 'handle'])->name('webhooks.moneyfusion');
    Route::post('/jeko', [\App\Http\Controllers\Webhook\JekoWebhookController::class, 'handle'])->name('webhooks.jeko');
});


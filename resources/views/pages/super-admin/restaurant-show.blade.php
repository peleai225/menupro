<x-layouts.admin-super title="{{ $restaurant->name }}">
    <!-- Header -->
    <div class="flex items-center gap-4 mb-8">
        <a href="{{ route('super-admin.restaurants.index') }}"
           class="p-2 rounded-lg"
           onmouseover="this.style.background='var(--sa-muted)'" onmouseout="this.style.background='transparent'">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color:var(--sa-muted-fg);">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16l-4-4m0 0l4-4m-4 4h18"/>
            </svg>
        </a>
        <div class="flex-1">
            <div class="flex items-center gap-3">
                @if($restaurant->logo_path)
                    <img src="{{ Storage::url($restaurant->logo_path) }}" alt="{{ $restaurant->name }}" class="w-10 h-10 rounded-xl object-cover">
                @endif
                <h1 class="text-2xl font-bold" style="color:var(--sa-fg);">{{ $restaurant->name }}</h1>
                @php
                    // État réel (essai / payé / expiré / bloqué), pas restaurants.status
                    $billing = $restaurant->billingStatus();
                    $statusBadgeClass = [
                        'paid'    => 'badge bg-emerald-50 text-emerald-700 border border-emerald-200',
                        'trial'   => 'badge bg-blue-50 text-blue-700 border border-blue-200',
                        'pending' => 'badge bg-amber-50 text-amber-700 border border-amber-200',
                        'blocked' => 'badge bg-red-50 text-red-700 border border-red-200',
                    ][$billing['key']] ?? 'badge';
                    $statusBadgeStyle = $billing['key'] === 'expired'
                        ? 'background:var(--sa-muted);color:var(--sa-muted-fg);'
                        : '';
                @endphp
                <span class="{{ $statusBadgeClass }}" style="{{ $statusBadgeStyle }}" @if($billing['detail']) title="{{ $billing['detail'] }}" @endif>
                    {{ $billing['label'] }}
                </span>
                @if($billing['detail'])
                    <span class="text-sm" style="color:var(--sa-muted-fg);">{{ $billing['detail'] }}</span>
                @endif
                @if($restaurant->is_demo)
                    <span class="badge bg-purple-50 text-purple-700 border border-purple-200">
                        <svg class="w-3.5 h-3.5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                        </svg>
                        Démo
                    </span>
                @endif
            </div>
            <p class="mt-1" style="color:var(--sa-muted-fg);">Inscrit le {{ $restaurant->created_at->locale('fr')->isoFormat('D MMMM YYYY') }}</p>
        </div>
        <div class="flex items-center gap-3">
            @if($restaurant->status->value === 'pending')
                <form method="POST" action="{{ route('super-admin.restaurants.approve', $restaurant) }}">
                    @csrf
                    <button type="submit" class="btn btn-success">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                        </svg>
                        Valider
                    </button>
                </form>
            @elseif($restaurant->status->value === 'active')
                <button onclick="document.getElementById('suspendModal').classList.remove('hidden')" class="btn btn-ghost text-amber-600 hover:bg-amber-50">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                    </svg>
                    Suspendre
                </button>
            @elseif($restaurant->status->value === 'suspended')
                <form method="POST" action="{{ route('super-admin.restaurants.reactivate', $restaurant) }}">
                    @csrf
                    <button type="submit" class="btn btn-success">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                        </svg>
                        Réactiver
                    </button>
                </form>
            @endif
            <a href="{{ route('r.menu', $restaurant->slug) }}" target="_blank" class="btn btn-primary">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/>
                </svg>
                Voir le site
            </a>
            <button type="button" onclick="document.getElementById('deleteModal').classList.remove('hidden')" class="btn btn-ghost text-red-600 hover:bg-red-50">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                </svg>
                Supprimer
            </button>
        </div>
    </div>

    <!-- Modal suppression -->
    <div id="deleteModal" class="hidden fixed inset-0 z-50 overflow-y-auto">
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="fixed inset-0 bg-black/50" onclick="document.getElementById('deleteModal').classList.add('hidden')"></div>
            <div class="relative w-full max-w-md rounded-2xl shadow-xl border border-red-200"
                 style="background:var(--sa-card);">
                <div class="p-6 border-b" style="border-color:var(--sa-border);">
                    <h2 class="text-xl font-bold text-red-600">Supprimer le restaurant</h2>
                    <p class="text-sm mt-2" style="color:var(--sa-muted-fg);">Cette action est irréversible. Le restaurant « {{ $restaurant->name }} » sera supprimé et n'apparaîtra plus dans la liste. Les utilisateurs associés perdront l'accès à ce restaurant.</p>
                </div>
                <form method="POST" action="{{ route('super-admin.restaurants.destroy', $restaurant) }}" class="p-6 flex gap-3">
                    @csrf
                    @method('DELETE')
                    <button type="button" onclick="document.getElementById('deleteModal').classList.add('hidden')"
                            class="flex-1 h-10 px-4 rounded-lg font-medium transition-colors"
                            style="background:var(--sa-muted);color:var(--sa-fg);"
                            onmouseover="this.style.background='var(--sa-border)'" onmouseout="this.style.background='var(--sa-muted)'">
                        Annuler
                    </button>
                    <button type="submit" class="flex-1 h-10 px-4 bg-red-500 text-white rounded-lg font-medium hover:bg-red-600 transition-colors">
                        Supprimer définitivement
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Flash Messages -->
    @if(session('success'))
        <div class="mb-6 p-4 bg-emerald-50 border border-emerald-200 rounded-xl text-emerald-700">
            {{ session('success') }}
        </div>
    @endif
    @if(session('error'))
        <div class="mb-6 p-4 bg-red-50 border border-red-200 rounded-xl text-red-700">
            {{ session('error') }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
        <!-- Main Info -->
        <div class="lg:col-span-2 space-y-6">
            <!-- Stats -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="border shadow-sm rounded-xl p-4" style="background:var(--sa-card);border-color:var(--sa-border);">
                    <p class="text-sm" style="color:var(--sa-muted-fg);">Commandes</p>
                    <p class="text-2xl font-bold" style="color:var(--sa-fg);">{{ number_format($stats['orders_count'] ?? 0) }}</p>
                </div>
                <div class="border shadow-sm rounded-xl p-4" style="background:var(--sa-card);border-color:var(--sa-border);">
                    <p class="text-sm" style="color:var(--sa-muted-fg);">CA Total</p>
                    <p class="text-2xl font-bold" style="color:var(--sa-fg);">
                        @if(($stats['total_revenue'] ?? 0) >= 1000000)
                            {{ number_format(($stats['total_revenue'] ?? 0) / 1000000, 1) }}M F
                        @else
                            {{ number_format(($stats['total_revenue'] ?? 0) / 1000, 0) }}K F
                        @endif
                    </p>
                </div>
                <div class="border shadow-sm rounded-xl p-4" style="background:var(--sa-card);border-color:var(--sa-border);">
                    <p class="text-sm" style="color:var(--sa-muted-fg);">Plats</p>
                    <p class="text-2xl font-bold" style="color:var(--sa-fg);">{{ number_format($stats['dishes_count'] ?? 0) }}</p>
                </div>
                <div class="border shadow-sm rounded-xl p-4" style="background:var(--sa-card);border-color:var(--sa-border);">
                    <p class="text-sm" style="color:var(--sa-muted-fg);">Catégories</p>
                    <p class="text-2xl font-bold" style="color:var(--sa-fg);">{{ number_format($stats['categories_count'] ?? 0) }}</p>
                </div>
            </div>

            <!-- Restaurant Info -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Informations</h2>
                <div class="grid grid-cols-2 gap-4 text-sm">
                    <div>
                        <p style="color:var(--sa-muted-fg);">Email</p>
                        <p style="color:var(--sa-fg);">{{ $restaurant->email ?? '-' }}</p>
                    </div>
                    <div>
                        <p style="color:var(--sa-muted-fg);">Téléphone</p>
                        <p style="color:var(--sa-fg);">{{ $restaurant->phone ?? '-' }}</p>
                    </div>
                    <div>
                        <p style="color:var(--sa-muted-fg);">Adresse</p>
                        <p style="color:var(--sa-fg);">{{ $restaurant->address ?? '-' }}</p>
                    </div>
                    <div>
                        <p style="color:var(--sa-muted-fg);">Ville</p>
                        <p style="color:var(--sa-fg);">{{ $restaurant->city ?? '-' }}</p>
                    </div>
                    <div class="col-span-2">
                        <p style="color:var(--sa-muted-fg);">Description</p>
                        <p style="color:var(--sa-fg);">{{ $restaurant->description ?? '-' }}</p>
                    </div>
                </div>
            </div>

            <!-- Recent Orders -->
            @if(isset($stats['recent_orders']) && $stats['recent_orders']->isNotEmpty())
                <div class="border shadow-sm rounded-xl overflow-hidden" style="background:var(--sa-card);border-color:var(--sa-border);">
                    <div class="p-6 border-b" style="border-color:var(--sa-border);">
                        <h2 class="text-lg font-semibold" style="color:var(--sa-fg);">Commandes récentes</h2>
                    </div>
                    <div class="flex flex-col">
                        @foreach($stats['recent_orders'] as $order)
                            <div class="p-4 flex items-center justify-between border-b" style="border-color:var(--sa-border);">
                                <div>
                                    <span class="font-medium" style="color:var(--sa-fg);">{{ $order->reference }}</span>
                                    <span class="text-sm ml-2" style="color:var(--sa-muted-fg);">{{ $order->customer_name }}</span>
                                </div>
                                <div class="text-right">
                                    <span class="font-semibold" style="color:var(--sa-fg);">{{ number_format($order->total, 0, ',', ' ') }} F</span>
                                    <span class="text-sm block" style="color:var(--sa-muted-fg);">{{ $order->created_at->locale('fr')->diffForHumans() }}</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <!-- Sidebar -->
        <div class="space-y-6">
            <!-- RCCM Verification -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-lg font-semibold" style="color:var(--sa-fg);">Vérification RCCM</h2>
                    @if($restaurant->is_verified)
                        <span class="badge bg-blue-50 text-blue-700 border border-blue-200">
                            <svg class="w-4 h-4 mr-1" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M6.267 3.455a3.066 3.066 0 001.745-.723 3.066 3.066 0 013.976 0 3.066 3.066 0 001.745.723 3.066 3.066 0 012.812 2.812c.051.643.304 1.254.723 1.745a3.066 3.066 0 010 3.976 3.066 3.066 0 00-.723 1.745 3.066 3.066 0 01-2.812 2.812 3.066 3.066 0 00-1.745.723 3.066 3.066 0 01-3.976 0 3.066 3.066 0 00-1.745-.723 3.066 3.066 0 01-2.812-2.812 3.066 3.066 0 00-.723-1.745 3.066 3.066 0 010-3.976 3.066 3.066 0 00.723-1.745 3.066 3.066 0 012.812-2.812zm7.44 5.252a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                            </svg>
                            Vérifié
                        </span>
                    @else
                        <span class="badge" style="background:var(--sa-muted);color:var(--sa-muted-fg);">Non vérifié</span>
                    @endif
                </div>

                <div class="space-y-4 text-sm">
                    <!-- Company Name -->
                    <div>
                        <p style="color:var(--sa-muted-fg);">Nom entreprise</p>
                        <p style="color:var(--sa-fg);">{{ $restaurant->company_name ?? '-' }}</p>
                    </div>

                    <!-- RCCM Number -->
                    <div>
                        <p style="color:var(--sa-muted-fg);">Numéro RCCM</p>
                        <p class="font-mono" style="color:var(--sa-fg);">{{ $restaurant->rccm ?? '-' }}</p>
                    </div>

                    <!-- RCCM Document -->
                    <div>
                        <p class="mb-2" style="color:var(--sa-muted-fg);">Document RCCM</p>
                        @if($restaurant->rccm_document_path)
                            @php
                                $documentUrl = \App\Support\PrivateDocuments::url($restaurant->rccm_document_path); // lien signé temporaire (document privé)
                                $extension = pathinfo($restaurant->rccm_document_path, PATHINFO_EXTENSION);
                                $isPdf = strtolower($extension) === 'pdf';
                            @endphp
                            <div class="flex flex-col gap-2">
                                @if($isPdf)
                                    <a href="{{ $documentUrl }}" target="_blank"
                                       class="flex items-center gap-2 p-3 rounded-lg transition-colors"
                                       style="background:var(--sa-muted);border:1px solid var(--sa-border);"
                                       onmouseover="this.style.background='var(--sa-border)'" onmouseout="this.style.background='var(--sa-muted)'">
                                        <svg class="w-8 h-8 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                                        </svg>
                                        <div>
                                            <span class="font-medium" style="color:var(--sa-fg);">Document PDF</span>
                                            <span class="block text-xs" style="color:var(--sa-muted-fg);">Cliquez pour ouvrir</span>
                                        </div>
                                    </a>
                                @else
                                    <a href="{{ $documentUrl }}" target="_blank" class="block">
                                        <img src="{{ $documentUrl }}" alt="Document RCCM"
                                             class="w-full rounded-lg hover:opacity-80 transition-opacity"
                                             style="border:1px solid var(--sa-border);">
                                    </a>
                                @endif
                                <a href="{{ $documentUrl }}" download
                                   class="btn btn-outline btn-sm"
                                   style="border-color:var(--sa-border);color:var(--sa-muted-fg);"
                                   onmouseover="this.style.background='var(--sa-muted)'" onmouseout="this.style.background='transparent'">
                                    <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
                                    </svg>
                                    Télécharger
                                </a>
                            </div>
                        @else
                            <p class="italic" style="color:var(--sa-muted-fg);">Aucun document fourni</p>
                        @endif
                    </div>
                </div>

                @if($restaurant->is_verified)
                    <div class="mt-4 pt-4 border-t" style="border-color:var(--sa-border);">
                        <p class="text-xs mb-2" style="color:var(--sa-muted-fg);">
                            Vérifié le {{ $restaurant->verified_at->format('d/m/Y à H:i') }}
                            @if($restaurant->verifiedBy)
                                par {{ $restaurant->verifiedBy->name }}
                            @endif
                        </p>
                        <form method="POST" action="{{ route('super-admin.restaurants.unverify', $restaurant) }}" onsubmit="return confirm('Êtes-vous sûr de vouloir retirer la vérification ?')">
                            @csrf
                            <button type="submit"
                                    class="btn btn-ghost w-full"
                                    style="color:var(--sa-muted-fg);"
                                    onmouseover="this.style.color='var(--sa-fg)';this.style.background='var(--sa-muted)'" onmouseout="this.style.color='var(--sa-muted-fg)';this.style.background='transparent'">
                                <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                </svg>
                                Retirer la vérification
                            </button>
                        </form>
                    </div>
                @elseif($restaurant->rccm && $restaurant->rccm_document_path)
                    <div class="mt-4 pt-4 border-t" style="border-color:var(--sa-border);">
                        <p class="text-xs mb-3" style="color:var(--sa-muted-fg);">Après vérification du document, vous pouvez marquer ce restaurant comme vérifié.</p>
                        <form method="POST" action="{{ route('super-admin.restaurants.verify', $restaurant) }}">
                            @csrf
                            <button type="submit" class="btn btn-success w-full">
                                <svg class="w-5 h-5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                                </svg>
                                Marquer comme vérifié
                            </button>
                        </form>
                    </div>
                @endif
            </div>

            <!-- Owner Info -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Propriétaire</h2>
                @if($restaurant->owner)
                    <div class="flex items-center gap-4 mb-4">
                        <div class="w-12 h-12 bg-gradient-to-br from-primary-500 to-accent-500 rounded-full flex items-center justify-center font-bold" style="color:var(--sa-fg);">
                            {{ strtoupper(substr($restaurant->owner->name, 0, 1)) }}
                        </div>
                        <div>
                            <p class="font-medium" style="color:var(--sa-fg);">{{ $restaurant->owner->name }}</p>
                            <p class="text-sm" style="color:var(--sa-muted-fg);">Administrateur</p>
                        </div>
                    </div>
                    <div class="space-y-3 text-sm">
                        <div class="flex items-center gap-3" style="color:var(--sa-muted-fg);">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                            </svg>
                            {{ $restaurant->owner->email }}
                        </div>
                        @if($restaurant->owner->phone)
                            <div class="flex items-center gap-3" style="color:var(--sa-muted-fg);">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>
                                </svg>
                                {{ $restaurant->owner->phone }}
                            </div>
                        @endif
                    </div>
                @else
                    <p style="color:var(--sa-muted-fg);">Aucun propriétaire assigné</p>
                @endif
            </div>

            <!-- Subscription -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Abonnement</h2>
                <div class="space-y-4">
                    <div class="flex items-center justify-between">
                        <span style="color:var(--sa-muted-fg);">Plan</span>
                        <span class="font-medium" style="color:var(--sa-fg);">{{ $restaurant->currentPlan?->name ?? 'Aucun' }}</span>
                    </div>
                    @if($restaurant->currentPlan)
                        <div class="flex items-center justify-between">
                            <span style="color:var(--sa-muted-fg);">Montant</span>
                            <span class="font-medium" style="color:var(--sa-fg);">{{ number_format($restaurant->currentPlan->price, 0, ',', ' ') }} F/mois</span>
                        </div>
                    @endif
                    @if($restaurant->subscription_ends_at)
                        <div class="flex items-center justify-between">
                            <span style="color:var(--sa-muted-fg);">Expire le</span>
                            <span class="font-medium" style="color:var(--sa-fg);">{{ $restaurant->subscription_ends_at->format('d M Y') }}</span>
                        </div>
                    @endif
                </div>

                <!-- Change Plan -->
                @if($plans->isNotEmpty())
                    <div class="mt-4 pt-4 border-t" style="border-color:var(--sa-border);">
                        <form method="POST" action="{{ route('super-admin.restaurants.update', $restaurant) }}" class="space-y-3">
                            @csrf
                            @method('PUT')
                            <select name="current_plan_id"
                                    class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                    style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);">
                                <option value="">Aucun plan</option>
                                @foreach($plans as $plan)
                                    <option value="{{ $plan->id }}" {{ $restaurant->current_plan_id == $plan->id ? 'selected' : '' }}>
                                        {{ $plan->name }} ({{ number_format($plan->price, 0, ',', ' ') }} F)
                                    </option>
                                @endforeach
                            </select>
                            <button type="submit"
                                    class="btn btn-outline w-full"
                                    style="border-color:var(--sa-border);color:var(--sa-muted-fg);"
                                    onmouseover="this.style.background='var(--sa-muted)'" onmouseout="this.style.background='transparent'">
                                Changer le plan
                            </button>
                        </form>
                    </div>

                    <!-- Visibilité sur app.menupro.ci (is_on_platform) + catégorie de l'app -->
                    @php
                        $listingCategory = $restaurant->platform_category ?: \App\Services\PlatformListing::suggestedCategory($restaurant);
                        $gpsOk = \App\Services\PlatformListing::hasValidGps($restaurant);
                        $activeDishes = $restaurant->dishes()->where('is_active', true)->count();
                    @endphp
                    <div id="app-visibilite" class="mt-4 pt-4 border-t" style="border-color:var(--sa-border);">
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <p class="text-xs font-medium" style="color:var(--sa-muted-fg);">Visible sur app.menupro.ci</p>
                            @if($restaurant->is_on_platform)
                                <span class="badge bg-emerald-50 text-emerald-700 border border-emerald-200">Visible</span>
                            @else
                                <span class="badge" style="background:var(--sa-muted);color:var(--sa-muted-fg);">Non visible</span>
                            @endif
                        </div>
                        <ul class="mb-3 space-y-1 text-xs" style="color:var(--sa-muted-fg);">
                            <li>{{ $gpsOk ? '✓' : '✗' }} Position GPS {{ $gpsOk ? 'renseignée' : 'manquante (le commerçant la place dans Paramètres)' }}</li>
                            <li>{{ $activeDishes > 0 ? '✓' : '!' }} {{ $activeDishes }} plat(s) actif(s){{ $activeDishes === 0 ? ' : un commerce sans plat n\'est pas affiché dans l\'app' : '' }}</li>
                        </ul>
                        <form method="POST" action="{{ route('super-admin.restaurants.platform', $restaurant) }}" class="space-y-3">
                            @csrf
                            <label class="block text-xs" style="color:var(--sa-muted-fg);" for="platform_category">Catégorie affichée dans l'app</label>
                            <select id="platform_category" name="platform_category"
                                    class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                    style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);">
                                @foreach(\App\Services\PlatformListing::CATEGORIES as $value => $label)
                                    <option value="{{ $value }}" @selected($listingCategory === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @if($restaurant->is_on_platform)
                                <div class="grid grid-cols-2 gap-2">
                                    <button type="submit" name="visible" value="1" class="btn btn-outline w-full" style="border-color:var(--sa-border);color:var(--sa-fg);">Changer la catégorie</button>
                                    <button type="submit" name="visible" value="0" class="btn btn-outline w-full" style="border-color:var(--sa-danger);color:var(--sa-danger);">Retirer de l'app</button>
                                </div>
                            @else
                                <button type="submit" name="visible" value="1" class="btn w-full bg-emerald-600 text-white hover:bg-emerald-700" @disabled(!$gpsOk)>
                                    Rendre visible sur app.menupro.ci
                                </button>
                            @endif
                        </form>
                    </div>

                    <!-- Prolonger / Renouveler l'abonnement (sans Lygos) -->
                    <div class="mt-4 pt-4 border-t" style="border-color:var(--sa-border);">
                        <p class="text-sm mb-3" style="color:var(--sa-muted-fg);">Paiement reçu hors plateforme (dépôt Jeko, espèces, Wave…) ou geste commercial : prolongez manuellement. Le montant reçu alimente le journal des transactions et le MRR.</p>
                        <form method="POST" action="{{ route('super-admin.restaurants.extend-subscription', $restaurant) }}" class="space-y-3">
                            @csrf
                            <div>
                                <label class="block text-xs font-medium mb-1" style="color:var(--sa-muted-fg);">Plan</label>
                                <select name="plan_id" required
                                        class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                        style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);">
                                    @foreach($plans as $plan)
                                        <option value="{{ $plan->id }}" {{ $restaurant->current_plan_id == $plan->id ? 'selected' : '' }}>
                                            {{ $plan->name }} ({{ number_format($plan->price, 0, ',', ' ') }} F)
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium mb-1" style="color:var(--sa-muted-fg);">Durée (jours)</label>
                                <input type="number" name="days" min="1" max="365" value="30" required
                                       class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                       style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);"
                                       placeholder="30">
                            </div>
                            {{-- Paiement reçu hors plateforme : apparaît dans le journal des transactions et le MRR --}}
                            <div x-data="{ amount: '{{ old('amount_received', '') }}' }" class="space-y-3 p-3 rounded-lg" style="border:1px dashed var(--sa-border);">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label class="block text-xs font-medium mb-1" style="color:var(--sa-muted-fg);">Montant reçu (F) — 0 = offert</label>
                                        <input type="number" name="amount_received" min="0" step="1" required x-model="amount"
                                               class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                               style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);"
                                               placeholder="Ex : 5000">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium mb-1" style="color:var(--sa-muted-fg);">Moyen</label>
                                        <select name="received_via" :required="amount !== '' && Number(amount) > 0" :disabled="amount !== '' && Number(amount) === 0"
                                                class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                                style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);">
                                            <option value="">— Choisir —</option>
                                            @foreach(\App\Services\LedgerService::MANUAL_PAYMENT_METHODS as $key => $method)
                                                <option value="{{ $key }}" @selected(old('received_via') === $key)>{{ $method['label'] }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium mb-1" style="color:var(--sa-muted-fg);">Référence (transaction, reçu…)</label>
                                        <input type="text" name="payment_reference" maxlength="120" value="{{ old('payment_reference') }}"
                                               class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                               style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);"
                                               placeholder="Ex : ID du dépôt Jeko">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium mb-1" style="color:var(--sa-muted-fg);">Date du paiement</label>
                                        <input type="date" name="paid_on" max="{{ now()->toDateString() }}" value="{{ old('paid_on', now()->toDateString()) }}"
                                               class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                               style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);">
                                    </div>
                                </div>
                                <p x-show="amount !== '' && Number(amount) === 0" x-cloak class="text-xs font-semibold text-amber-600">
                                    🎁 Prolongation OFFERTE (geste commercial) : aucun encaissement, marquée « offert » dans le journal.
                                </p>
                            </div>
                            @if($errors->any())
                                <div class="text-xs text-red-600">{{ $errors->first() }}</div>
                            @endif
                            <div>
                                <label class="block text-xs font-medium mb-1" style="color:var(--sa-muted-fg);">Raison (obligatoire)</label>
                                <input type="text" name="reason" required maxlength="255"
                                       class="w-full h-10 px-4 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                       style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);"
                                       placeholder="Ex: Renouvellement manuel, Lygos indisponible">
                            </div>
                            <button type="submit" class="btn btn-primary w-full">
                                Prolonger l'abonnement
                            </button>
                        </form>
                    </div>
                @endif
            </div>

            <!-- Demo Mode -->
            <div class="border border-purple-200 rounded-xl p-6" style="background:var(--sa-card);">
                <div class="flex items-center justify-between mb-2">
                    <h2 class="text-lg font-semibold" style="color:var(--sa-fg);">Mode Démo</h2>
                    @if($restaurant->is_demo)
                        <span class="badge bg-purple-50 text-purple-700 border border-purple-200">Actif</span>
                    @endif
                </div>
                <p class="text-sm mb-4" style="color:var(--sa-muted-fg);">Les comptes démo sont utilisés par l'équipe pour les démonstrations terrain. Ils sont exclus des statistiques globales.</p>
                <form method="POST" action="{{ route('super-admin.restaurants.toggle-demo', $restaurant) }}">
                    @csrf
                    <button type="submit" class="btn w-full {{ $restaurant->is_demo ? 'btn-outline border-purple-300 text-purple-600 hover:bg-purple-50' : 'bg-purple-600 text-white hover:bg-purple-700' }}">
                        <svg class="w-5 h-5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                        </svg>
                        {{ $restaurant->is_demo ? 'Désactiver le mode démo' : 'Activer le mode démo' }}
                    </button>
                </form>
            </div>

            <!-- Danger Zone -->
            <div class="border border-red-200 rounded-xl p-6" style="background:var(--sa-card);">
                <h2 class="text-lg font-semibold text-red-600 mb-4">Zone dangereuse</h2>
                <div class="space-y-3">
                    <form method="POST" action="{{ route('super-admin.restaurants.impersonate', $restaurant) }}">
                        @csrf
                        <button type="submit"
                                class="btn btn-outline w-full"
                                style="border-color:var(--sa-border);color:var(--sa-muted-fg);"
                                onmouseover="this.style.background='var(--sa-muted)'" onmouseout="this.style.background='transparent'">
                            Connexion en tant que
                        </button>
                    </form>
                    <form method="POST" action="{{ route('super-admin.restaurants.destroy', $restaurant) }}"
                          onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer ce restaurant ? Cette action est irréversible.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-ghost w-full text-red-600 hover:bg-red-50">
                            Supprimer le restaurant
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Suspend Modal -->
    <div id="suspendModal" class="hidden fixed inset-0 z-50 overflow-y-auto">
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="fixed inset-0 bg-black/50" onclick="document.getElementById('suspendModal').classList.add('hidden')"></div>
            <div class="relative w-full max-w-md rounded-2xl shadow-xl border" style="background:var(--sa-card);border-color:var(--sa-border);">
                <div class="p-6 border-b" style="border-color:var(--sa-border);">
                    <h2 class="text-xl font-bold" style="color:var(--sa-fg);">Suspendre le restaurant</h2>
                </div>
                <form method="POST" action="{{ route('super-admin.restaurants.suspend', $restaurant) }}" class="p-6 space-y-4">
                    @csrf
                    <div>
                        <label class="block text-sm font-medium mb-2" style="color:var(--sa-muted-fg);">Raison de la suspension *</label>
                        <textarea name="reason" required rows="4"
                                  class="w-full px-4 py-2 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary-500"
                                  style="background:var(--sa-muted);border:1px solid var(--sa-border);color:var(--sa-fg);"
                                  placeholder="Expliquez pourquoi ce restaurant est suspendu..."></textarea>
                    </div>
                    <div class="flex gap-3 pt-4">
                        <button type="button"
                                onclick="document.getElementById('suspendModal').classList.add('hidden')"
                                class="flex-1 h-10 px-4 rounded-lg font-medium transition-colors"
                                style="background:var(--sa-muted);color:var(--sa-fg);"
                                onmouseover="this.style.background='var(--sa-border)'" onmouseout="this.style.background='var(--sa-muted)'">
                            Annuler
                        </button>
                        <button type="submit" class="flex-1 h-10 px-4 bg-yellow-500 text-white rounded-lg font-medium hover:bg-yellow-600 transition-colors">
                            Suspendre
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.admin-super>

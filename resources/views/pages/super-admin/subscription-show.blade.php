<x-layouts.admin-super title="Détail Abonnement">
    <!-- Header -->
    <div class="flex items-center justify-between mb-8">
        <div>
            <a href="{{ route('super-admin.subscriptions.index') }}" class="text-primary-400 hover:text-primary-300 text-sm mb-2 inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                </svg>
                Retour à la liste
            </a>
            <h1 class="text-2xl font-bold" style="color:var(--sa-fg);">Détail de l'abonnement #{{ $subscription->id }}</h1>
            <p class="mt-1" style="color:var(--sa-muted-fg);">Informations complètes sur cet abonnement.</p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Main Info -->
        <div class="lg:col-span-2 space-y-6">
            <!-- Subscription Details -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Informations de l'abonnement</h2>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Statut</p>
                        <p class="mt-1">
                            @switch($subscription->status->value)
                                @case('active') <span class="badge bg-emerald-50 text-emerald-700">Actif</span> @break
                                @case('trial') <span class="badge bg-blue-50 text-blue-700">Essai</span> @break
                                @case('expired') <span class="badge bg-red-50 text-red-700">Expiré</span> @break
                                @case('cancelled') <span class="badge" style="background:var(--sa-muted);color:var(--sa-muted-fg);">Annulé</span> @break
                                @default <span class="badge bg-amber-50 text-amber-700">En attente de paiement</span>
                            @endswitch
                        </p>
                    </div>
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Plan</p>
                        <p class="mt-1 font-medium" style="color:var(--sa-fg);">{{ $subscription->plan->name }}</p>
                    </div>
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Période de facturation</p>
                        <p class="mt-1 capitalize" style="color:var(--sa-fg);">{{ $subscription->billing_period ?? 'N/A' }}</p>
                    </div>
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Réduction</p>
                        <p class="mt-1" style="color:var(--sa-fg);">{{ $subscription->discount_percentage ?? 0 }}%</p>
                    </div>
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Date de début</p>
                        <p class="mt-1" style="color:var(--sa-fg);">{{ $subscription->starts_at?->format('d/m/Y H:i') ?? 'Non démarré' }}</p>
                    </div>
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Date de fin</p>
                        <p class="mt-1" style="color:var(--sa-fg);">{{ $subscription->ends_at?->format('d/m/Y H:i') ?? '—' }}</p>
                    </div>
                    @if(in_array($subscription->status->value, ['active', 'trial'], true) && $subscription->ends_at)
                        <div>
                            <p class="text-sm" style="color:var(--sa-muted-fg);">Jours restants</p>
                            @php $left = $subscription->days_remaining; @endphp
                            <p class="mt-1" style="color:var(--sa-fg);">{{ $left }} jour{{ $left > 1 ? 's' : '' }}</p>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Payment Info -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Informations de paiement</h2>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Montant payé</p>
                        <p class="mt-1 text-xl font-bold text-emerald-600">{{ number_format($subscription->amount_paid, 0, ',', ' ') }} FCFA</p>
                        @if((int) $subscription->setup_fee_amount > 0)
                            <p class="text-xs" style="color:var(--sa-muted-fg);">dont {{ number_format($subscription->setup_fee_amount, 0, ',', ' ') }} F d'installation clé en main (hors MRR)</p>
                        @endif
                    </div>
                    @if($subscription->addons->isNotEmpty())
                        <div>
                            <p class="text-sm" style="color:var(--sa-muted-fg);">Add-ons</p>
                            <p class="mt-1" style="color:var(--sa-fg);">{{ $subscription->addons->count() }} add-on(s)</p>
                        </div>
                    @endif
                    @if($subscription->payment_reference)
                        <div>
                            <p class="text-sm" style="color:var(--sa-muted-fg);">Référence</p>
                            <p class="mt-1 font-mono text-sm" style="color:var(--sa-fg);">{{ $subscription->payment_reference }}</p>
                        </div>
                    @endif
                    @if($subscription->payment_method)
                        <div>
                            <p class="text-sm" style="color:var(--sa-muted-fg);">Méthode</p>
                            <p class="mt-1 capitalize" style="color:var(--sa-fg);">{{ $subscription->payment_method }}</p>
                        </div>
                    @endif
                </div>
            </div>

            {{-- Paiement bloqué : diagnostic Jeko + validation manuelle --}}
            @php
                $meta = $subscription->payment_metadata ?? [];
                $manualInfo = $meta['manual'] ?? null;
                $manualService = app(\App\Services\ManualSubscriptionPayment::class);
                $fmtDate = fn ($iso) => $iso ? \Carbon\Carbon::parse($iso)->format('d/m/Y H:i') : null;
            @endphp
            @if($manualService->canValidate($subscription) || $manualInfo)
            <div id="paiement" class="border-2 shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:{{ \App\Services\ManualSubscriptionPayment::isDeclared($subscription) ? 'var(--sa-warning)' : 'var(--sa-border)' }};">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Paiement : diagnostic et validation</h2>

                @foreach(['success' => 'text-emerald-700 bg-emerald-50', 'error' => 'text-red-700 bg-red-50'] as $flash => $cls)
                    @if(session($flash))<p class="mb-4 p-3 rounded-lg text-sm font-medium {{ $cls }}">{{ session($flash) }}</p>@endif
                @endforeach

                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                    <div><dt style="color:var(--sa-muted-fg);">Paiement Jeko lancé</dt>
                        <dd style="color:var(--sa-fg);">{{ $fmtDate($meta['initiated_at'] ?? null) ?? 'jamais' }}@if(!empty($meta['jeko_operator'])) · {{ $meta['jeko_operator'] }}@endif</dd></div>
                    <div><dt style="color:var(--sa-muted-fg);">Référence Jeko</dt>
                        <dd class="font-mono" style="color:var(--sa-fg);">{{ $meta['jeko_reference'] ?? '—' }}</dd></div>
                    <div><dt style="color:var(--sa-muted-fg);">Retour du commerçant</dt>
                        <dd style="color:var(--sa-fg);">{{ isset($meta['return_issue']) ? '« ' . $meta['return_issue'] . ' » le ' . $fmtDate($meta['returned_at'] ?? null) : 'aucun' }}</dd></div>
                    <div><dt style="color:var(--sa-muted-fg);">Webhook Jeko</dt>
                        <dd style="color:var(--sa-fg);">{{ isset($meta['webhook_received_at']) ? ($meta['webhook_status'] ?? '?') . ' le ' . $fmtDate($meta['webhook_received_at']) : 'jamais reçu' }}</dd></div>
                </dl>
                @if(($meta['return_issue'] ?? null) === 'succes' && empty($meta['webhook_received_at']))
                    <p class="mt-3 text-sm text-amber-800 bg-amber-50 rounded-lg p-3">Le commerçant est revenu de Jeko avec « succès » mais Jeko n'a jamais notifié MenuPro. Vérifiez la transaction dans le tableau de bord Jeko, puis validez ci-dessous.</p>
                @endif

                @if($manualInfo)
                    <div class="mt-5 p-4 rounded-lg" style="background:var(--sa-muted);">
                        <p class="font-semibold" style="color:var(--sa-fg);">
                            Transfert déclaré par le commerçant
                            @if(($manualInfo['status'] ?? '') === 'validated') — <span class="text-emerald-700">validé</span>
                            @elseif(($manualInfo['status'] ?? '') === 'rejected') — <span class="text-red-700">refusé</span>
                            @endif
                        </p>
                        <p class="mt-1 text-sm" style="color:var(--sa-fg);">
                            {{ \App\Services\ManualSubscriptionPayment::OPERATORS[$manualInfo['operator'] ?? ''] ?? '?' }}
                            · depuis le {{ $manualInfo['payer_phone'] ?? '?' }}
                            · réf. <span class="font-mono">{{ $manualInfo['transaction_ref'] ?? '?' }}</span>
                            · le {{ $fmtDate($manualInfo['declared_at'] ?? null) }}
                        </p>
                        <p class="mt-1 text-xs" style="color:var(--sa-muted-fg);">Motif attendu : {{ \App\Services\ManualSubscriptionPayment::transferReference($subscription) }} · montant {{ number_format($subscription->amount_paid, 0, ',', ' ') }} F</p>
                        @if(!empty($manualInfo['reject_reason']))<p class="mt-1 text-xs text-red-700">Motif du refus : {{ $manualInfo['reject_reason'] }}</p>@endif
                    </div>
                @endif

                @if($manualService->canValidate($subscription))
                    <div class="mt-5 grid gap-3 sm:grid-cols-2">
                        <form method="POST" action="{{ route('super-admin.subscriptions.validate-payment', $subscription) }}"
                              onsubmit="return confirm('Confirmer que {{ number_format($subscription->amount_paid, 0, ',', ' ') }} F ont bien été reçus ? L\'abonnement sera activé.');">
                            @csrf
                            <label class="block text-sm mb-1" style="color:var(--sa-muted-fg);" for="transaction_ref">Référence de l'encaissement</label>
                            <input id="transaction_ref" name="transaction_ref" maxlength="80" value="{{ $manualInfo['transaction_ref'] ?? '' }}"
                                   class="w-full h-10 rounded-lg px-3 text-sm mb-2" style="border:1px solid var(--sa-border);background:var(--sa-card);color:var(--sa-fg);" placeholder="Ex. référence Wave / Jeko">
                            <button type="submit" class="w-full h-10 rounded-lg text-sm font-semibold bg-emerald-600 text-white hover:bg-emerald-700">Valider le paiement et activer</button>
                        </form>
                        @if(\App\Services\ManualSubscriptionPayment::isDeclared($subscription))
                            <form method="POST" action="{{ route('super-admin.subscriptions.reject-payment', $subscription) }}">
                                @csrf
                                <label class="block text-sm mb-1" style="color:var(--sa-muted-fg);" for="reason">Motif du refus (facultatif)</label>
                                <input id="reason" name="reason" maxlength="255" class="w-full h-10 rounded-lg px-3 text-sm mb-2" style="border:1px solid var(--sa-border);background:var(--sa-card);color:var(--sa-fg);" placeholder="Ex. transfert introuvable">
                                <button type="submit" class="w-full h-10 rounded-lg text-sm font-semibold border" style="border-color:var(--sa-danger);color:var(--sa-danger);">Refuser la déclaration</button>
                            </form>
                        @endif
                    </div>
                @endif
            </div>
            @endif

            <!-- Add-ons -->
            @if($subscription->addons->isNotEmpty())
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Add-ons</h2>
                <div class="space-y-3">
                    @foreach($subscription->addons as $addon)
                        <div class="flex items-center justify-between p-3 rounded-lg" style="background:var(--sa-muted);">
                            <div>
                                <p class="font-medium" style="color:var(--sa-fg);">{{ $addon->name }}</p>
                                <p class="text-sm" style="color:var(--sa-muted-fg);">{{ $addon->description }}</p>
                            </div>
                            <p class="font-medium" style="color:var(--sa-fg);">{{ number_format($addon->price, 0, ',', ' ') }} FCFA/mois</p>
                        </div>
                    @endforeach
                </div>
            </div>
            @endif
        </div>

        <!-- Sidebar -->
        <div class="space-y-6">
            <!-- Restaurant Info -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Restaurant</h2>
                <div class="space-y-3">
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Nom</p>
                        <p class="mt-1 font-medium" style="color:var(--sa-fg);">{{ $subscription->restaurant->name }}</p>
                    </div>
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Email</p>
                        <p class="mt-1" style="color:var(--sa-fg);">{{ $subscription->restaurant->email }}</p>
                    </div>
                    <div>
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Téléphone</p>
                        <p class="mt-1" style="color:var(--sa-fg);">{{ $subscription->restaurant->phone ?? 'N/A' }}</p>
                    </div>
                    <div class="pt-3 border-t" style="border-color:var(--sa-border);">
                        <a href="{{ route('super-admin.restaurants.show', $subscription->restaurant) }}"
                           class="btn btn-primary btn-sm w-full">
                            Voir le restaurant
                        </a>
                    </div>
                </div>
            </div>

            <!-- Payment History -->
            <div class="border shadow-sm rounded-xl p-6" style="background:var(--sa-card);border-color:var(--sa-border);">
                <h2 class="text-lg font-semibold mb-4" style="color:var(--sa-fg);">Historique des paiements</h2>
                <div class="space-y-3 max-h-96 overflow-y-auto">
                    @forelse($paymentHistory as $payment)
                        <div class="p-3 rounded-lg" style="background:var(--sa-muted);">
                            <div class="flex items-center justify-between mb-2">
                                <p class="text-sm font-medium" style="color:var(--sa-fg);">{{ $payment->plan->name }}</p>
                                <p class="text-sm text-emerald-600">{{ number_format($payment->amount_paid, 0, ',', ' ') }} F</p>
                            </div>
                            <div class="flex items-center justify-between">
                                <p class="text-xs" style="color:var(--sa-muted-fg);">{{ $payment->created_at->format('d/m/Y') }}</p>
                                @if($payment->status->value === 'active')
                                    <span class="badge bg-emerald-50 text-emerald-700 text-xs">Actif</span>
                                @elseif($payment->status->value === 'expired')
                                    <span class="badge bg-red-50 text-red-700 text-xs">Expiré</span>
                                @else
                                    <span class="badge bg-amber-50 text-amber-700 text-xs">En attente</span>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-sm" style="color:var(--sa-muted-fg);">Aucun historique disponible.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</x-layouts.admin-super>

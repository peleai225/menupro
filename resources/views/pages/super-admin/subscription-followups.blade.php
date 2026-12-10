<x-layouts.admin-super title="Relances abonnements">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-8">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="{{ route('super-admin.subscriptions.index') }}" class="transition-colors" style="color:var(--sa-muted-fg);" aria-label="Retour aux abonnements">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </a>
                <h1 class="text-2xl font-bold" style="color:var(--sa-fg);">Relances abonnements</h1>
            </div>
            <p class="mt-1 ml-8" style="color:var(--sa-muted-fg);">Les commerces à appeler pour qu'ils paient. Notez chaque appel : toute l'équipe voit qui a été contacté et ce qui a été dit.</p>
        </div>
    </div>

    @if(session('success'))
        <div class="mb-6 p-4 rounded-xl border" style="background:#f0fdf4;border-color:#86efac;color:#166534;" role="status">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="mb-6 p-4 rounded-xl border" style="background:#fef2f2;border-color:#fca5a5;color:#991b1b;" role="alert">{{ $errors->first() }}</div>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-5 gap-4 mb-8">
        @foreach([
            ['Finit sous 7 jours', $stats['expiring'], '#d97706'],
            ['Paiement bloqué', $stats['pending'], '#dc2626'],
            ['Expirés (90 j)', $stats['expired'], '#6b7280'],
            ['À rappeler aujourd\'hui', $stats['due_today'], '#2563eb'],
            ['Jamais appelés', $stats['never'], '#7c3aed'],
        ] as [$label, $value, $color])
            <div class="rounded-xl p-5 border shadow-sm" style="background:var(--sa-card);border-color:var(--sa-border);">
                <p class="text-sm" style="color:var(--sa-muted-fg);">{{ $label }}</p>
                <p class="text-3xl font-bold mt-1" style="color:{{ $color }};">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    @if($refusedCount > 0)
        <p class="mb-6 text-sm" style="color:var(--sa-muted-fg);">
            @if($showRefused)
                {{ $refusedCount }} commerce(s) « pas intéressé » affichés.
                <a href="{{ route('super-admin.subscriptions.followups.index') }}" class="underline">Les masquer</a>
            @else
                {{ $refusedCount }} commerce(s) « pas intéressé » masqués.
                <a href="{{ route('super-admin.subscriptions.followups.index', ['refus' => 1]) }}" class="underline">Les afficher</a>
            @endif
        </p>
    @endif

    @foreach([
        'expiring' => ['Essai ou abonnement qui se termine sous 7 jours', 'Le plus important : appelez avant la coupure.'],
        'pending'  => ['Paiement lancé mais jamais confirmé', 'Le commerçant a voulu payer : aidez-le à finir (Jeko, paiement manuel).'],
        'expired'  => ['Expirés ces 90 derniers jours', 'Leurs clients ne peuvent plus commander en ligne.'],
    ] as $kind => [$title, $hint])
        <section class="mb-10">
            <h2 class="text-lg font-bold" style="color:var(--sa-fg);">{{ $title }} <span style="color:var(--sa-muted-fg);">({{ $groups[$kind]->count() }})</span></h2>
            <p class="text-sm mb-4" style="color:var(--sa-muted-fg);">{{ $hint }}</p>

            @forelse($groups[$kind] as $row)
                @php($r = $row['restaurant'])
                @php($s = $row['subscription'])
                <div id="r{{ $r->id }}" class="rounded-xl border shadow-sm p-4 mb-3" style="background:var(--sa-card);border-color:{{ $row['due'] ? '#2563eb' : 'var(--sa-border)' }};" x-data="{ open: false }">
                    <div class="flex flex-col lg:flex-row lg:items-center gap-4">
                        <div class="flex-1 min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ route('super-admin.restaurants.show', $r) }}" class="font-semibold hover:underline" style="color:var(--sa-fg);">{{ $r->name }}</a>
                                <span class="text-xs px-2 py-0.5 rounded-full" style="background:var(--sa-bg);color:var(--sa-muted-fg);">{{ $row['is_trial'] ? 'Essai' : ($s->plan?->name ?? 'Abonnement') }}</span>
                                @if($row['due'])<span class="text-xs px-2 py-0.5 rounded-full text-white" style="background:#2563eb;">À rappeler</span>@endif
                            </div>
                            <p class="text-sm mt-1" style="color:var(--sa-muted-fg);">
                                {{ $r->city ?: 'Ville non renseignée' }}
                                @if($r->owner) · {{ $r->owner->name }} @endif
                                · {{ $row['phone'] ?: 'Pas de numéro' }}
                                ·
                                @if($kind === 'pending')
                                    paiement lancé le {{ $s->created_at->format('d/m/Y') }}{{ $s->amount_paid > 0 ? ' (' . number_format($s->amount_paid, 0, ',', ' ') . ' F)' : '' }}
                                @elseif($kind === 'expiring')
                                    fin le {{ $s->ends_at->format('d/m/Y') }} ({{ $s->ends_at->diffForHumans() }})
                                @else
                                    expiré le {{ $s->ends_at->format('d/m/Y') }}
                                @endif
                            </p>
                            <p class="text-sm mt-1" style="color:var(--sa-fg);">
                                @if($row['last'])
                                    Dernière relance : <strong>{{ $row['last']->outcomeLabel() }}</strong>
                                    le {{ $row['last']->created_at->format('d/m/Y H:i') }}
                                    @if($row['last']->user) par {{ $row['last']->user->name }} @endif
                                    @if($row['last']->next_contact_on) · rappel le {{ $row['last']->next_contact_on->format('d/m/Y') }} @endif
                                    @if($row['count'] > 1) · {{ $row['count'] }} relances @endif
                                    @if($row['last']->note)<br><span style="color:var(--sa-muted-fg);">« {{ $row['last']->note }} »</span>@endif
                                @else
                                    <span style="color:#7c3aed;">Jamais appelé</span>
                                @endif
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2 shrink-0">
                            @if($row['tel'])
                                <a href="tel:{{ $row['tel'] }}" class="h-10 px-4 inline-flex items-center rounded-lg border text-sm font-medium" style="border-color:var(--sa-border);color:var(--sa-fg);">Appeler</a>
                            @endif
                            @if($row['whatsapp'])
                                <a href="{{ $row['whatsapp'] }}" target="_blank" rel="noopener" class="h-10 px-4 inline-flex items-center rounded-lg text-sm font-medium text-white" style="background:#16a34a;">WhatsApp</a>
                            @endif
                            <button type="button" @click="open = !open" :aria-expanded="open.toString()" class="h-10 px-4 inline-flex items-center rounded-lg text-sm font-medium text-white" style="background:#6366f1;">Noter l'appel</button>
                        </div>
                    </div>

                    <form x-show="open" x-cloak method="POST" action="{{ route('super-admin.subscriptions.followups.store', [$r] + ($showRefused ? ['refus' => 1] : [])) }}" class="mt-4 pt-4 border-t grid grid-cols-1 md:grid-cols-4 gap-3" style="border-color:var(--sa-border);">
                        @csrf
                        <div>
                            <label for="outcome-{{ $r->id }}" class="block text-sm mb-1" style="color:var(--sa-muted-fg);">Résultat</label>
                            <select id="outcome-{{ $r->id }}" name="outcome" required class="w-full h-10 px-3 rounded-lg border text-sm" style="background:var(--sa-bg);border-color:var(--sa-border);color:var(--sa-fg);">
                                @foreach($outcomes as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="md:col-span-2">
                            <label for="note-{{ $r->id }}" class="block text-sm mb-1" style="color:var(--sa-muted-fg);">Note (ce qui a été dit)</label>
                            <input id="note-{{ $r->id }}" type="text" name="note" maxlength="1000" placeholder="Ex. : paie vendredi par Wave" class="w-full h-10 px-3 rounded-lg border text-sm" style="background:var(--sa-bg);border-color:var(--sa-border);color:var(--sa-fg);">
                        </div>
                        <div>
                            <label for="next-{{ $r->id }}" class="block text-sm mb-1" style="color:var(--sa-muted-fg);">Rappeler le</label>
                            <input id="next-{{ $r->id }}" type="date" name="next_contact_on" min="{{ today()->toDateString() }}" class="w-full h-10 px-3 rounded-lg border text-sm" style="background:var(--sa-bg);border-color:var(--sa-border);color:var(--sa-fg);">
                        </div>
                        <div class="md:col-span-4">
                            <button type="submit" class="h-10 px-6 rounded-lg text-white text-sm font-medium" style="background:#6366f1;">Enregistrer</button>
                        </div>
                    </form>
                </div>
            @empty
                <p class="text-sm p-4 rounded-xl border" style="background:var(--sa-card);border-color:var(--sa-border);color:var(--sa-muted-fg);">Personne à relancer ici.</p>
            @endforelse
        </section>
    @endforeach
</x-layouts.admin-super>

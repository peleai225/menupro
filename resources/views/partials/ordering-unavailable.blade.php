{{--
    Commande en ligne impossible sur /r/{slug} : raison + boutons Appeler / WhatsApp.
    Paramètres : $restaurant, $reason (Restaurant::onlineOrderingUnavailableReason()), $compact (panier).
--}}
@php
    $compact = $compact ?? false;
    $tel = preg_replace('/[^0-9+]/', '', (string) $restaurant->phone);
    $wa = $restaurant->whatsappDigits();
    $waText = urlencode('Bonjour, je voudrais passer une commande chez ' . $restaurant->name . ' (vu sur MenuPro).');
@endphp
<div role="status" class="{{ $compact ? '' : 'rounded-2xl bg-amber-50 border border-amber-200 p-4 sm:p-5' }}">
    <div class="flex items-start gap-3 {{ $compact ? 'mb-3' : '' }}">
        <svg class="w-5 h-5 text-amber-600 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
        </svg>
        <div class="min-w-0">
            <p class="font-semibold text-neutral-900 text-sm sm:text-base">Commande en ligne indisponible</p>
            <p class="text-sm text-neutral-600 mt-0.5">
                {{ $reason }}
                @if($tel || $wa)
                    Pour commander, appelez ou écrivez directement.
                @else
                    Pour commander, adressez-vous directement sur place.
                @endif
            </p>
        </div>
    </div>
    @if($tel || $wa)
        <div class="grid {{ $tel && $wa ? 'grid-cols-2' : 'grid-cols-1' }} gap-2 {{ $compact ? '' : 'mt-4 sm:max-w-md' }}">
            @if($tel)
                <a href="tel:{{ $tel }}"
                   class="min-h-[44px] inline-flex items-center justify-center gap-2 rounded-xl text-white text-sm font-bold"
                   style="background-color: {{ $restaurant->primary_color ?? '#f97316' }};">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                    Appeler
                </a>
            @endif
            @if($wa)
                <a href="https://wa.me/{{ $wa }}?text={{ $waText }}" target="_blank" rel="noopener noreferrer"
                   class="min-h-[44px] inline-flex items-center justify-center gap-2 rounded-xl bg-[#1DA851] hover:bg-[#178F44] text-white text-sm font-bold">
                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 0C5.373 0 0 5.373 0 12c0 2.625.846 5.059 2.284 7.034L.789 23.492a.5.5 0 00.611.611l4.458-1.495A11.952 11.952 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 22c-2.34 0-4.508-.768-6.258-2.066l-.438-.338-2.652.889.889-2.652-.338-.438A9.964 9.964 0 012 12C2 6.477 6.477 2 12 2s10 4.477 10 10-4.477 10-10 10z"/></svg>
                    WhatsApp
                </a>
            @endif
        </div>
    @endif
</div>

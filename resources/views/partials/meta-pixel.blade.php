{{--
    Meta Pixel — réglages : Super admin → Paramètres → Marketing (App\Support\MetaPixel).
    $scope : 'site' (accueil, tarifs, contact, inscription) ou 'storefront' (/r/*, /commander).

    Respect du bandeau cookies (cookie « menupro_cookie_consent ») :
      - « accepted »       → pixel chargé ;
      - « essential_only » → rien n'est chargé ;
      - pas encore de choix → chargé seulement si le visiteur clique « Accepter »
        (événement « menupro:cookie-consent » envoyé par le bandeau).
    Pas de <noscript> : l'image de suivi partirait sans consentement.
--}}
@php
    $scope = $scope ?? 'site';
    $pixelOn = $scope === 'storefront' ? \App\Support\MetaPixel::onStorefronts() : \App\Support\MetaPixel::enabled();
@endphp
@if($pixelOn)
    <script>
        (function () {
            {{-- JSON_HEX_TAG : aucune valeur ne peut fermer la balise <script> --}}
            var cfg = {!! json_encode([
                'id' => \App\Support\MetaPixel::pixelId(),
                'events' => \App\Support\MetaPixel::pageEvents(),
                'allowed' => \App\Support\MetaPixel::events(),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!};
            window.MenuProPixel = { allowed: cfg.allowed };

            function consent() {
                var row = document.cookie.split('; ').find(function (r) { return r.indexOf('menupro_cookie_consent=') === 0; });
                return row ? decodeURIComponent(row.split('=')[1]) : null;
            }

            var loaded = false;
            function load() {
                if (loaded) return;
                loaded = true;
                !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
                n.callMethod.apply(n,arguments):n.queue.push(arguments)};
                if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
                n.queue=[];t=b.createElement(e);t.async=!0;
                t.src=v;s=b.getElementsByTagName(e)[0];
                s.parentNode.insertBefore(t,s)}(window, document,'script',
                'https://connect.facebook.net/en_US/fbevents.js');
                fbq('init', cfg.id);
                cfg.events.forEach(function (e) {
                    var params = e.params && !Array.isArray(e.params) ? e.params : {};
                    if (e.event_id) fbq('track', e.event, params, { eventID: e.event_id });
                    else fbq('track', e.event, params);
                });
            }

            var choice = consent();
            if (choice === 'accepted') {
                load();
            } else if (!choice) {
                window.addEventListener('menupro:cookie-consent', function (e) {
                    if (e.detail === 'accepted') load();
                });
            }
        })();
    </script>
@endif

{{--
    Google Analytics 4 (gtag.js), chargé tout de suite en async dans le <head> — sans attendre
    l'événement « load » (les visiteurs qui repartent avant n'étaient jamais comptés).
    ID : GOOGLE_ANALYTICS_ID (config support.google_analytics_id), sinon réglage super admin
    « google_analytics_id ». Seul un ID de flux GA4 « G-XXXXXXX » est accepté : un ID GTM-…
    chargé via gtag/js n'envoie aucune donnée si le conteneur n'a pas de balise GA4.
--}}
@php
    $gaId = trim((string) config('support.google_analytics_id', ''));
    if (!preg_match('/^G-[A-Z0-9]+$/i', $gaId)) {
        try {
            $gaId = trim((string) \App\Models\SystemSetting::get('google_analytics_id', ''));
        } catch (\Throwable $e) {
            $gaId = '';
        }
    }
    $gaId = preg_match('/^G-[A-Z0-9]+$/i', $gaId) ? strtoupper($gaId) : '';
@endphp
@if($gaId)
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ $gaId }}"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        window.gtag = gtag;
        gtag('js', new Date());
        gtag('config', '{{ $gaId }}');
    </script>
@endif

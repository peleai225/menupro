<?php

return [
    'whatsapp' => env('SUPPORT_WHATSAPP', '+2250000000000'),
    'email' => env('SUPPORT_EMAIL', 'support@menupro.ci'),

    // Adresse affichée sur /contact et destinataire du formulaire de contact
    'contact_email' => env('CONTACT_EMAIL', 'contact@menupro.ci'),

    // Bouton WhatsApp flottant des pages publiques (vitrine, /r/*, /commander)
    'floating_whatsapp' => env('FLOATING_WHATSAPP', '2250501862640'),

    // Google Analytics 4 : ID de flux web « G-XXXXXXX ». Prioritaire sur le réglage super admin.
    // Un ID GTM-… n'est pas accepté ici : gtag/js ne fonctionne qu'avec un ID G-….
    'google_analytics_id' => env('GOOGLE_ANALYTICS_ID', ''),
];

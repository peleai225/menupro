<?php

return [
    'whatsapp' => env('SUPPORT_WHATSAPP', '+2250000000000'),
    'email' => env('SUPPORT_EMAIL', 'support@menupro.ci'),

    // Adresse affichée sur /contact et destinataire du formulaire de contact
    'contact_email' => env('CONTACT_EMAIL', 'contact@menupro.ci'),

    // Bouton WhatsApp flottant des pages publiques (vitrine, /r/*, /commander)
    'floating_whatsapp' => env('FLOATING_WHATSAPP', '2250501862640'),

    // Paiement manuel des abonnements (secours quand Jeko n'aboutit pas) : numéros MenuPro qui
    // reçoivent le transfert. Un opérateur sans numéro n'est pas proposé ; aucun numéro = option masquée.
    // Le commerçant déclare son transfert, un super admin le valide (ManualSubscriptionPayment).
    'manual_payment' => [
        'wave' => env('MANUAL_PAYMENT_WAVE', ''),
        'orange_money' => env('MANUAL_PAYMENT_ORANGE_MONEY', ''),
        'holder' => env('MANUAL_PAYMENT_HOLDER', 'MenuPro'),
    ],

    // Google Analytics 4 : ID de flux web « G-XXXXXXX ». Prioritaire sur le réglage super admin.
    // Un ID GTM-… n'est pas accepté ici : gtag/js ne fonctionne qu'avec un ID G-….
    'google_analytics_id' => env('GOOGLE_ANALYTICS_ID', ''),

    // Meta Pixel : géré dans Super admin → Paramètres → Marketing (App\Support\MetaPixel).
    // Cette valeur ne sert que de secours quand le champ « ID Pixel » du back-office est vide.
    'meta_pixel_id' => env('META_PIXEL_ID', ''),
];

<?php

return [

    // Jetons des applications (Sanctum) : refusés puis supprimés après ce nombre de jours sans
    // utilisation (expiration glissante, App\Support\ApiTokens). Un utilisateur actif reste connecté.
    'api_token_idle_days' => (int) env('API_TOKEN_IDLE_DAYS', 90),

];

<?php

namespace App\Support;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * Jetons des applications (client app.menupro.ci, livreur) : Sanctum, stockés hachés (SHA-256).
 *
 * Expiration glissante : un jeton inutilisé depuis plus de config('security.api_token_idle_days')
 * jours est refusé (l'utilisateur actif n'est jamais déconnecté), puis supprimé par
 * `jetons:nettoyer`. Changement de mot de passe ou compte désactivé : jetons révoqués (User).
 */
class ApiTokens
{
    public static function idleDays(): int
    {
        return max(1, (int) config('security.api_token_idle_days', 90));
    }

    public static function isFresh(PersonalAccessToken $token): bool
    {
        $lastActivity = $token->last_used_at ?? $token->created_at;

        return $lastActivity !== null && $lastActivity->gt(now()->subDays(self::idleDays()));
    }

    /** Supprime les jetons inactifs ; renvoie le nombre supprimé. */
    public static function pruneIdle(): int
    {
        $limit = now()->subDays(self::idleDays());

        return PersonalAccessToken::query()
            ->where(fn ($q) => $q->where('last_used_at', '<', $limit)
                ->orWhere(fn ($q) => $q->whereNull('last_used_at')->where('created_at', '<', $limit)))
            ->delete();
    }
}

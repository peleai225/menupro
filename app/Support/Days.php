<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Jours restants affichés aux humains : entiers, jamais négatifs.
 *
 * Carbon 3 : diffInDays() renvoie un flottant SIGNÉ ($fin->diffInDays(now()) = -28.02…),
 * d'où le « -28.02221796897 jour(s) restant(s) » de l'admin. On compte en jours
 * calendaires (aujourd'hui → jour de fin) : 0 = expire aujourd'hui.
 */
final class Days
{
    public static function left(?CarbonInterface $end, ?CarbonInterface $from = null): int
    {
        if ($end === null) {
            return 0;
        }

        $from = ($from ?? now())->copy()->startOfDay();

        return max(0, (int) round($from->diffInDays($end->copy()->startOfDay(), false)));
    }
}

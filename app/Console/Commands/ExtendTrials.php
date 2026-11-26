<?php

namespace App\Console\Commands;

use App\Enums\SubscriptionStatus;
use App\Models\Restaurant;
use App\Models\Subscription;
use Illuminate\Console\Command;

/**
 * Aligne les essais sur la durée promise (config('plans.trial_days'), 30 jours).
 *
 * - Essais EN COURS plus courts (anciennes règles 7/14 j) : fin repoussée à début + 30 j.
 * - Essais pas encore démarrés (en attente de validation) : trial_days remis à 30.
 * - --inclure-expires : rouvre les essais clos par l'ancienne règle alors que début + 30 j
 *   n'est pas encore passé (et seulement si le commerce n'a aucun autre abonnement valide).
 *
 * Idempotent. Ne touche jamais aux abonnements payants.
 */
class ExtendTrials extends Command
{
    protected $signature = 'abonnements:prolonger-essais
                            {--dry-run : Afficher les changements sans les appliquer}
                            {--inclure-expires : Rouvrir aussi les essais expirés trop tôt (début + 30 j pas encore passé)}';

    protected $description = 'Met les essais gratuits à la durée promise (30 jours)';

    public function handle(): int
    {
        $days = (int) config('plans.trial_days', 30);
        $dryRun = (bool) $this->option('dry-run');
        $changed = 0;

        // 1. Essais pas encore démarrés : la durée sera appliquée à l'approbation
        $frozen = Subscription::withoutGlobalScopes()
            ->where('is_trial', true)
            ->where('status', SubscriptionStatus::TRIAL)
            ->whereNull('starts_at')
            ->where(fn ($q) => $q->whereNull('trial_days')->orWhere('trial_days', '!=', $days));
        $frozenCount = (clone $frozen)->count();
        if ($frozenCount) {
            $this->line("  {$frozenCount} essai(s) en attente de validation → trial_days = {$days}");
            $changed += $frozenCount;
            if (!$dryRun) {
                $frozen->update(['trial_days' => $days]);
            }
        }

        // 2. Essais en cours (et, en option, expirés trop tôt)
        $statuses = $this->option('inclure-expires')
            ? [SubscriptionStatus::TRIAL, SubscriptionStatus::EXPIRED]
            : [SubscriptionStatus::TRIAL];

        $trials = Subscription::withoutGlobalScopes()
            ->with('restaurant')
            ->where('is_trial', true)
            ->whereIn('status', $statuses)
            ->whereNotNull('starts_at')
            ->whereNotNull('ends_at')
            ->where('amount_paid', 0)
            ->get();

        foreach ($trials as $trial) {
            $promisedEnd = $trial->starts_at->copy()->addDays($days);

            if ($trial->ends_at->gte($promisedEnd) || $promisedEnd->isPast()) {
                continue;
            }

            $reopen = $trial->status === SubscriptionStatus::EXPIRED;
            if ($reopen && ($trial->restaurant === null || Subscription::hasOtherValidFor($trial->restaurant_id, $trial->id))) {
                continue;
            }

            $changed++;
            $this->line(sprintf(
                '  #%d %s : %s → %s%s',
                $trial->id,
                $trial->restaurant?->name ?? 'restaurant supprimé',
                $trial->ends_at->format('d/m/Y'),
                $promisedEnd->format('d/m/Y'),
                $reopen ? ' (essai rouvert)' : ''
            ));

            if ($dryRun) {
                continue;
            }

            if ($reopen) {
                // Rouvre l'essai et débloque les commandes (activateExclusively garde le statut TRIAL)
                $trial->activateExclusively([
                    'status' => SubscriptionStatus::TRIAL,
                    'trial_days' => $days,
                    'ends_at' => $promisedEnd,
                    'reminder_sent_at' => null,
                    'expired_notification_sent_at' => null,
                ]);
                continue;
            }

            $trial->update(['trial_days' => $days, 'ends_at' => $promisedEnd]);

            $restaurant = $trial->restaurant;
            if ($restaurant instanceof Restaurant
                && ($restaurant->subscription_ends_at === null || $restaurant->subscription_ends_at->lt($promisedEnd))) {
                $restaurant->update(['subscription_ends_at' => $promisedEnd]);
            }
        }

        $this->info(($dryRun ? '[dry-run] ' : '') . "{$changed} essai(s) mis à {$days} jours.");

        return self::SUCCESS;
    }
}

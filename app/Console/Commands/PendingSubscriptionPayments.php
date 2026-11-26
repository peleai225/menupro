<?php

namespace App\Console\Commands;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use Illuminate\Console\Command;

/**
 * Diagnostic des paiements d'abonnement bloqués « En attente » (lecture seule) : pour chacun,
 * où le parcours s'est arrêté — paiement Jeko jamais lancé, commerçant jamais revenu, revenu
 * avec « succès » sans webhook (Jeko n'a pas prévenu : URL de webhook / signature), etc.
 */
class PendingSubscriptionPayments extends Command
{
    protected $signature = 'abonnements:paiements-en-attente';

    protected $description = 'Liste les paiements d\'abonnement en attente et l\'étape où chacun s\'est arrêté';

    public function handle(): int
    {
        $pending = Subscription::withoutGlobalScopes()
            ->with(['restaurant', 'plan'])
            ->where('status', SubscriptionStatus::PENDING)
            ->where('amount_paid', '>', 0)
            ->latest('id')
            ->get();

        if ($pending->isEmpty()) {
            $this->info('Aucun paiement d\'abonnement en attente.');

            return self::SUCCESS;
        }

        $this->table(
            ['#', 'Commerce', 'Plan', 'Montant', 'Créé le', 'Lancé (Jeko)', 'Retour', 'Webhook', 'Transfert', 'Diagnostic'],
            $pending->map(function (Subscription $s) {
                $m = $s->payment_metadata ?? [];

                return [
                    $s->id,
                    $s->restaurant?->name ?? '—',
                    $s->plan?->name ?? '—',
                    number_format((int) $s->amount_paid, 0, ',', ' ') . ' F',
                    $s->created_at?->format('d/m H:i'),
                    isset($m['initiated_at']) ? \Carbon\Carbon::parse($m['initiated_at'])->format('d/m H:i') : 'non',
                    $m['return_issue'] ?? '—',
                    $m['webhook_status'] ?? 'jamais',
                    $m['manual']['status'] ?? '—',
                    $this->diagnosis($m),
                ];
            })->all()
        );

        $this->line('Valider un paiement reçu : fiche de l\'abonnement dans l\'admin (Abonnements → Paiement en attente).');

        return self::SUCCESS;
    }

    private function diagnosis(array $m): string
    {
        return match (true) {
            ($m['manual']['status'] ?? null) === 'declared' => 'transfert déclaré : à valider',
            empty($m['initiated_at']) => 'page Jeko jamais ouverte',
            isset($m['webhook_received_at']) => 'webhook reçu (' . ($m['webhook_status'] ?? '?') . ')',
            ($m['return_issue'] ?? null) === 'succes' => 'payé ? Jeko n\'a pas notifié : vérifier chez Jeko',
            ($m['return_issue'] ?? null) === 'echec' => 'échec côté Jeko / opérateur',
            default => 'abandonné sur la page Jeko',
        };
    }
}

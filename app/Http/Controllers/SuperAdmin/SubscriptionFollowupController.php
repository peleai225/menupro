<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Enums\RestaurantStatus;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\SubscriptionFollowup;
use App\Services\PlatformMetrics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * « Relances » : les commerces à appeler pour qu'ils paient leur abonnement.
 *
 *  - expiring : essai ou abonnement qui se termine dans les 7 jours ;
 *  - pending  : paiement lancé mais jamais confirmé (30 derniers jours) ;
 *  - expired  : plus d'abonnement valide, fin dans les 90 derniers jours.
 *
 * Chaque appel est noté (résultat, note, date de rappel) pour que l'équipe
 * sache qui a été appelé, quand, et ce qui a été dit.
 */
class SubscriptionFollowupController extends Controller
{
    public const EXPIRING_DAYS = 7;
    public const PENDING_DAYS = 30;
    public const EXPIRED_DAYS = 90;

    public function index(Request $request, PlatformMetrics $metrics): View
    {
        $validIds = $metrics->latestValidSubscriptions()->pluck('restaurant_id')->unique();

        // 1. Se termine bientôt (dernier abonnement valide, essais inclus)
        $expiring = $metrics->expiringSubscriptions(self::EXPIRING_DAYS)->load('restaurant.owner')
            ->map(fn (Subscription $s) => $this->row('expiring', $s));

        // 2. Paiement lancé, jamais confirmé
        $pending = $metrics->subscriptions()
            ->where('subscriptions.status', SubscriptionStatus::PENDING->value)
            ->where('subscriptions.created_at', '>=', now()->subDays(self::PENDING_DAYS))
            ->whereNotIn('subscriptions.restaurant_id', $validIds->all())
            ->with(['restaurant.owner', 'plan'])
            ->latest('subscriptions.created_at')
            ->get()
            ->unique('restaurant_id')
            ->map(fn (Subscription $s) => $this->row('pending', $s));

        // 3. Expirés récemment (hors commerces déjà listés en « paiement en attente »)
        $expired = $metrics->subscriptions()
            ->whereIn('subscriptions.status', [
                SubscriptionStatus::ACTIVE->value,
                SubscriptionStatus::TRIAL->value,
                SubscriptionStatus::EXPIRED->value,
            ])
            ->whereNotNull('subscriptions.ends_at')
            ->whereBetween('subscriptions.ends_at', [now()->subDays(self::EXPIRED_DAYS), now()])
            ->whereNotIn('subscriptions.restaurant_id', $validIds->merge($pending->pluck('restaurant.id'))->all())
            ->with(['restaurant.owner', 'plan'])
            ->orderByDesc('subscriptions.ends_at')
            ->get()
            ->unique('restaurant_id')
            ->filter(fn (Subscription $s) => $s->restaurant && $s->restaurant->status !== RestaurantStatus::PENDING)
            ->map(fn (Subscription $s) => $this->row('expired', $s));

        $rows = $expiring->concat($pending)->concat($expired)
            ->filter(fn (array $row) => $row['restaurant'] !== null)
            ->values();

        // Dernière relance + nombre de relances, en une requête
        $followups = SubscriptionFollowup::with('user')
            ->whereIn('restaurant_id', $rows->pluck('restaurant.id')->all())
            ->latest()
            ->latest('id')
            ->get()
            ->groupBy('restaurant_id');

        $rows = $rows->map(function (array $row) use ($followups) {
            $history = $followups->get($row['restaurant']->id, collect());
            $row['last'] = $history->first();
            $row['count'] = $history->count();
            $row['due'] = $row['last']?->next_contact_on && $row['last']->next_contact_on->lte(today());

            return $row;
        });

        $showRefused = $request->boolean('refus');
        $refusedCount = $rows->filter(fn ($r) => $r['last']?->outcome === 'not_interested')->count();
        if (!$showRefused) {
            $rows = $rows->reject(fn ($r) => $r['last']?->outcome === 'not_interested');
        }

        $groups = [
            'expiring' => $rows->where('kind', 'expiring')->values(),
            'pending'  => $rows->where('kind', 'pending')->values(),
            'expired'  => $rows->where('kind', 'expired')->values(),
        ];

        $stats = [
            'expiring'  => $groups['expiring']->count(),
            'pending'   => $groups['pending']->count(),
            'expired'   => $groups['expired']->count(),
            'due_today' => $rows->where('due', true)->count(),
            'never'     => $rows->where('count', 0)->count(),
        ];

        return view('pages.super-admin.subscription-followups', [
            'groups' => $groups,
            'stats' => $stats,
            'refusedCount' => $refusedCount,
            'showRefused' => $showRefused,
            'outcomes' => SubscriptionFollowup::OUTCOMES,
        ]);
    }

    public function store(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(SubscriptionFollowup::OUTCOMES))],
            'note' => ['nullable', 'string', 'max:1000'],
            'next_contact_on' => ['nullable', 'date', 'after_or_equal:today'],
        ], [
            'outcome.required' => 'Choisissez le résultat de l\'appel.',
            'next_contact_on.after_or_equal' => 'La date de rappel ne peut pas être dans le passé.',
        ]);

        SubscriptionFollowup::create($data + [
            'restaurant_id' => $restaurant->id,
            'user_id' => $request->user()->id,
        ]);

        return redirect()
            ->to(route('super-admin.subscriptions.followups.index', $request->only('refus')) . '#r' . $restaurant->id)
            ->with('success', "Relance de « {$restaurant->name} » enregistrée.");
    }

    /**
     * Une ligne de la liste : commerce, téléphone, lien WhatsApp avec un message prêt.
     */
    private function row(string $kind, Subscription $subscription): array
    {
        $restaurant = $subscription->restaurant;
        $phone = $restaurant?->phone ?: $restaurant?->owner?->phone;

        return [
            'kind' => $kind,
            'restaurant' => $restaurant,
            'subscription' => $subscription,
            'is_trial' => $subscription->is_trial || $subscription->status === SubscriptionStatus::TRIAL,
            'phone' => $phone,
            'tel' => $phone ? preg_replace('/[^\d+]/', '', $phone) : null,
            'whatsapp' => $restaurant ? self::whatsappLink($phone, $this->message($kind, $restaurant, $subscription)) : null,
        ];
    }

    private function message(string $kind, Restaurant $restaurant, Subscription $subscription): string
    {
        $name = $restaurant->owner?->first_name ?: $restaurant->name;
        $url = route('restaurant.subscription');

        return match ($kind) {
            'expiring' => "Bonjour {$name}, c'est l'équipe MenuPro. Votre "
                . (($subscription->is_trial || $subscription->status === SubscriptionStatus::TRIAL) ? 'essai gratuit' : 'abonnement')
                . " pour {$restaurant->name} se termine le {$subscription->ends_at->format('d/m/Y')}. "
                . "Pour continuer à recevoir vos commandes, vous pouvez payer ici : {$url}. On peut vous aider si besoin.",
            'pending' => "Bonjour {$name}, c'est l'équipe MenuPro. Nous avons vu que votre paiement pour {$restaurant->name} "
                . "n'est pas allé au bout. Avez-vous rencontré un problème ? On peut vous aider à le finaliser.",
            default => "Bonjour {$name}, c'est l'équipe MenuPro. L'abonnement de {$restaurant->name} est arrivé à son terme "
                . "et vos clients ne peuvent plus commander en ligne. Voulez-vous le réactiver ? Vous pouvez payer ici : {$url}.",
        };
    }

    /**
     * Lien wa.me (gratuit : ouvre WhatsApp sur le téléphone de l'admin). Les numéros
     * ivoiriens à 10 chiffres (07…, 05…, 01…) reçoivent l'indicatif 225.
     */
    public static function whatsappLink(?string $phone, string $message): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && !str_starts_with($digits, '225')) {
            $digits = '225' . $digits;
        }

        return 'https://wa.me/' . $digits . '?text=' . rawurlencode($message);
    }
}

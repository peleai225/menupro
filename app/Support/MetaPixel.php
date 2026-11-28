<?php

namespace App\Support;

use App\Models\SystemSetting;
use Illuminate\Support\Str;

/**
 * Meta Pixel (Facebook) — tout se règle dans Super admin → Paramètres → Marketing :
 * ID du pixel, activation, présence sur les pages des commerces (/r/*) et événements envoyés.
 * META_PIXEL_ID (.env) ne sert que de secours si le champ du back-office est vide.
 *
 * Le pixel n'est chargé qu'après « Accepter » dans le bandeau cookies (partials/meta-pixel).
 */
class MetaPixel
{
    /** Événements réglables dans le back-office, avec leur déclencheur. */
    public const EVENTS = [
        'PageView' => 'Chaque page publique',
        'ViewContent' => 'Page Tarifs',
        'Lead' => 'Formulaire de contact envoyé',
        'CompleteRegistration' => "Inscription d'un commerce terminée",
    ];

    public const DEFAULT_EVENTS = ['PageView', 'ViewContent', 'Lead', 'CompleteRegistration'];

    /** Clé de session des événements à envoyer sur la page suivante (après une redirection). */
    public const SESSION_KEY = 'meta_pixel_events';

    public static function pixelId(): string
    {
        $id = trim((string) self::setting('facebook_pixel_id', ''));
        if ($id === '') {
            $id = trim((string) config('support.meta_pixel_id', ''));
        }

        // Un ID de pixel Meta ne contient que des chiffres : toute autre valeur est ignorée
        return preg_match('/^\d{10,20}$/', $id) ? $id : '';
    }

    public static function enabled(): bool
    {
        return (bool) self::setting('meta_pixel_enabled', true) && self::pixelId() !== '';
    }

    /** Pixel sur les pages des commerces (/r/*, /commander). */
    public static function onStorefronts(): bool
    {
        return self::enabled() && (bool) self::setting('meta_pixel_storefronts', true);
    }

    /** @return list<string> */
    public static function events(): array
    {
        $events = self::setting('meta_pixel_events', self::DEFAULT_EVENTS);

        return array_values(array_intersect(array_keys(self::EVENTS), is_array($events) ? $events : []));
    }

    public static function tracks(string $event): bool
    {
        return in_array($event, self::events(), true);
    }

    /**
     * Événement à envoyer au prochain affichage de page (après la redirection d'un formulaire).
     * Envoyé une seule fois : la session flash disparaît après la page suivante.
     */
    public static function flash(string $event, array $params = []): void
    {
        if (!self::enabled() || !self::tracks($event)) {
            return;
        }

        $queued = session()->get(self::SESSION_KEY, []);
        $queued[] = ['event' => $event, 'params' => $params, 'event_id' => (string) Str::uuid()];
        session()->flash(self::SESSION_KEY, $queued);
    }

    /**
     * Événements de la page courante : PageView, ViewContent sur /tarifs, puis ceux mis en attente.
     *
     * @return list<array{event: string, params: array, event_id: string|null}>
     */
    public static function pageEvents(): array
    {
        $events = [];

        if (self::tracks('PageView')) {
            $events[] = ['event' => 'PageView', 'params' => [], 'event_id' => null];
        }
        if (self::tracks('ViewContent') && request()->routeIs('pricing')) {
            $events[] = ['event' => 'ViewContent', 'params' => ['content_name' => 'Tarifs', 'content_category' => 'pricing'], 'event_id' => null];
        }

        foreach ((array) session()->get(self::SESSION_KEY, []) as $queued) {
            if (is_array($queued) && self::tracks($queued['event'] ?? '')) {
                $events[] = $queued;
            }
        }

        return $events;
    }

    private static function setting(string $key, mixed $default): mixed
    {
        try {
            return SystemSetting::get($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
    }
}

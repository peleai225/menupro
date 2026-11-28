<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class SystemSetting extends Model
{
    /**
     * Secrets chiffrés en base (APP_KEY) : une sauvegarde ou une fuite de la table ne les expose pas.
     * Toujours enregistrés avec le type « encrypted », quel que soit le type demandé à set().
     */
    public const SECRET_KEYS = [
        'wave_api_key', 'wave_webhook_secret', 'smtp_password', 'whatsapp_api_key',
        'twilio_auth_token', 'pusher_secret', 'firebase_server_key', 'firebase_service_account_json',
        'moneyfusion_api_key', 'elevenlabs_api_key', 'geoapify_api_key',
    ];

    protected $fillable = [
        'key',
        'value',
        'type',
        'description',
    ];

    /**
     * Get a setting value by key.
     * Le résultat est mis en cache 5 minutes pour éviter une requête SQL par appel
     * (81 occurrences dans l'application, ~40 dans settings() seul).
     */
    public static function get(string $key, $default = null)
    {
        $setting = Cache::remember('system_setting_' . $key, 300, function () use ($key) {
            return static::where('key', $key)->first();
        });

        if (!$setting) {
            return $default;
        }

        return match ($setting->type) {
            'boolean' => filter_var($setting->value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $setting->value,
            'json' => json_decode($setting->value, true),
            'encrypted' => static::decrypt($key, $setting->value, $default),
            default => $setting->value,
        };
    }

    private static function decrypt(string $key, ?string $value, mixed $default): mixed
    {
        if ($value === null || $value === '') {
            return $default;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            // APP_KEY changée ou valeur corrompue : on ne renvoie jamais le texte chiffré
            Log::warning("SystemSetting: secret « {$key} » illisible (APP_KEY changée ?)");
            return $default;
        }
    }

    /**
     * Set a setting value by key.
     */
    public static function set(string $key, $value, string $type = 'string', string $description = null): self
    {
        $setting = static::firstOrNew(['key' => $key]);

        if (in_array($key, self::SECRET_KEYS, true)) {
            $type = 'encrypted';
        }

        $setting->value = match ($type) {
            'boolean' => $value ? '1' : '0',
            'integer' => (string) $value,
            'json' => json_encode($value),
            'encrypted' => (string) $value === '' ? '' : Crypt::encryptString((string) $value),
            default => (string) $value,
        };

        $setting->type = $type;
        if ($description) {
            $setting->description = $description;
        }

        $setting->save();

        // Invalider le cache pour cette clé après écriture
        Cache::forget('system_setting_' . $key);

        return $setting;
    }

    /**
     * Check if a setting exists.
     */
    public static function has(string $key): bool
    {
        // Réutilise le cache — si l'entrée est cachée et non-null, elle existe
        $cached = Cache::get('system_setting_' . $key);
        if ($cached !== null) {
            return true;
        }

        return static::where('key', $key)->exists();
    }
}

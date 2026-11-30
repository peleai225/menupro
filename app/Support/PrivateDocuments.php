<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pièces d'identité et justificatifs (CNI et permis des livreurs, pièce des agents Commando /
 * CRM, RCCM des commerces) : stockés hors du dossier public (disque « local »), consultables
 * uniquement par un lien signé qui expire (LINK_MINUTES).
 *
 * Les fichiers envoyés avant cette protection sont encore sur le disque « public » : ils restent
 * lisibles par le même lien, et `documents:securiser` les déplace vers le disque privé.
 */
class PrivateDocuments
{
    public const DISK = 'local';

    public const LEGACY_DISK = 'public';

    public const LINK_MINUTES = 10;

    /** Dossiers autorisés : un lien signé ne peut servir que des pièces justificatives. */
    private const ALLOWED_PREFIXES = ['drivers/cni/', 'drivers/license/', 'crm/agents/', 'commando/agents/', 'restaurants/'];

    public static function store(UploadedFile $file, string $folder): string
    {
        return $file->store(trim($folder, '/'), self::DISK);
    }

    /** Lien temporaire vers le document, null s'il n'existe pas. */
    public static function url(?string $path): ?string
    {
        if (!$path || !self::diskFor($path)) {
            return null;
        }

        return URL::temporarySignedRoute(
            'private-documents.show',
            now()->addMinutes(self::LINK_MINUTES),
            ['p' => rtrim(strtr(base64_encode($path), '+/', '-_'), '=')]
        );
    }

    public static function decodePath(string $encoded): ?string
    {
        $path = base64_decode(strtr($encoded, '-_', '+/'), true);

        return is_string($path) && self::isAllowed($path) ? $path : null;
    }

    public static function isAllowed(string $path): bool
    {
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\')) {
            return false;
        }

        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                // Commerces : seulement leurs justificatifs, jamais logo / bannière / plats
                return $prefix !== 'restaurants/' || str_contains($path, '/documents/');
            }
        }

        return false;
    }

    /** Disque qui contient le fichier (privé d'abord, ancien emplacement public ensuite). */
    public static function diskFor(string $path): ?string
    {
        foreach ([self::DISK, self::LEGACY_DISK] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    public static function response(string $path): Response
    {
        $disk = self::diskFor($path);
        abort_unless($disk, 404);

        return Storage::disk($disk)->response($path, basename($path), [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk(self::DISK)->delete($path);
            Storage::disk(self::LEGACY_DISK)->delete($path);
        }
    }

    /** Déplace un fichier de l'ancien emplacement public vers le disque privé. */
    public static function moveFromPublic(string $path): bool
    {
        $public = Storage::disk(self::LEGACY_DISK);
        if (!$public->exists($path)) {
            return false;
        }

        $stream = $public->readStream($path);
        $written = Storage::disk(self::DISK)->writeStream($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        if (!$written || !Storage::disk(self::DISK)->exists($path)) {
            return false;
        }

        return $public->delete($path);
    }
}

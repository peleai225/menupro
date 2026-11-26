<?php

namespace App\Console\Commands;

use App\Services\ImageOptimizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Regénère les logos et bannières déjà en ligne en WebP compressé (même règle qu'à l'upload :
 * ImageOptimizer, logos 512 px, bannières 1200 px, < 150 Ko).
 *
 * Idempotent : une image déjà en WebP, assez petite et légère est laissée telle quelle.
 * Le nouveau fichier est écrit sous un nouveau nom (les caches navigateur / service worker de
 * l'ancien ne posent pas de problème). Les anciens fichiers sont conservés, sauf --delete-old.
 */
class CompressPublicImages extends Command
{
    protected $signature = 'images:compresser
                            {--dry-run : Afficher ce qui serait fait sans rien modifier}
                            {--delete-old : Supprimer les anciens fichiers une fois remplacés}';

    protected $description = 'Compresse en WebP les logos et bannières des commerces et les bannières promo déjà en ligne';

    /** [table, colonne, taille max en px] */
    private const TARGETS = [
        ['restaurants', 'logo_path', 512],
        ['restaurants', 'banner_path', ImageOptimizer::MAX_DIMENSION],
        ['promo_banners', 'image_path', ImageOptimizer::MAX_DIMENSION],
    ];

    public function handle(ImageOptimizer $optimizer): int
    {
        if (!$optimizer->isAvailable()) {
            $this->error('GD avec le support WebP est requis (imagewebp introuvable).');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $disk = Storage::disk('public');
        $stats = ['compressed' => 0, 'skipped' => 0, 'missing' => 0, 'failed' => 0, 'saved' => 0];

        foreach (self::TARGETS as [$table, $column, $maxDimension]) {
            $this->info("{$table}.{$column} (max {$maxDimension} px)");

            DB::table($table)->whereNotNull($column)->where($column, '!=', '')
                ->orderBy('id')
                ->select(['id', $column])
                ->chunkById(100, function ($rows) use ($table, $column, $maxDimension, $optimizer, $disk, $dryRun, &$stats) {
                    foreach ($rows as $row) {
                        $path = $row->{$column};

                        if (!$disk->exists($path)) {
                            $stats['missing']++;
                            $this->line("  <comment>absent</comment>  #{$row->id} {$path}");
                            continue;
                        }

                        $binary = $disk->get($path);
                        $size = strlen($binary);

                        if ($this->alreadyOptimized($binary, $size, $maxDimension)) {
                            $stats['skipped']++;
                            continue;
                        }

                        $webp = $optimizer->toWebp($binary, $maxDimension);
                        if ($webp === null || strlen($webp) >= $size) {
                            $stats['failed']++;
                            $this->line("  <comment>ignoré</comment>  #{$row->id} {$path} (illisible ou pas plus léger)");
                            continue;
                        }

                        $dir = dirname($path);
                        $newPath = ($dir === '.' ? '' : $dir . '/') . Str::uuid() . '.webp';
                        $stats['compressed']++;
                        $stats['saved'] += $size - strlen($webp);
                        $this->line(sprintf('  #%d %s : %d Ko → %d Ko', $row->id, $path, $size / 1024, strlen($webp) / 1024));

                        if ($dryRun) {
                            continue;
                        }

                        $disk->put($newPath, $webp);
                        // Requête directe : pas d'événements ni de updated_at modifié
                        DB::table($table)->where('id', $row->id)->update([$column => $newPath]);

                        if ($this->option('delete-old')) {
                            $disk->delete($path);
                        }
                    }
                }, 'id');
        }

        $this->newLine();
        $this->info(sprintf(
            '%s%d compressée(s), %d déjà optimisée(s), %d fichier(s) absent(s), %d ignorée(s) — %d Ko gagnés.',
            $dryRun ? '[dry-run] ' : '',
            $stats['compressed'], $stats['skipped'], $stats['missing'], $stats['failed'], $stats['saved'] / 1024
        ));

        return self::SUCCESS;
    }

    private function alreadyOptimized(string $binary, int $size, int $maxDimension): bool
    {
        if ($size > ImageOptimizer::MAX_BYTES) {
            return false;
        }

        $info = @getimagesizefromstring($binary);

        return $info !== false
            && ($info['mime'] ?? '') === 'image/webp'
            && max($info[0], $info[1]) <= $maxDimension;
    }
}

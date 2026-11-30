<?php

namespace App\Console\Commands;

use App\Models\CommandoAgent;
use App\Models\Crm\CommercialProfile;
use App\Models\DeliveryDriver;
use App\Models\Restaurant;
use App\Support\PrivateDocuments;
use Illuminate\Console\Command;

/**
 * Déplace les pièces justificatives déjà envoyées (CNI, permis, pièce d'identité, RCCM) du
 * dossier public vers le stockage privé. Sans risque à relancer : un fichier déjà déplacé est ignoré.
 */
class SecurePrivateDocuments extends Command
{
    protected $signature = 'documents:securiser {--dry-run : Affiche les fichiers concernés sans rien déplacer}';

    protected $description = 'Déplace les pièces d\'identité et RCCM du dossier public vers le stockage privé';

    public function handle(): int
    {
        $paths = collect()
            ->merge(DeliveryDriver::query()->pluck('cni_photo_path'))
            ->merge(DeliveryDriver::query()->pluck('license_photo_path'))
            ->merge(CommandoAgent::query()->pluck('id_document_path'))
            ->merge(CommercialProfile::query()->pluck('id_document_path'))
            ->merge(Restaurant::withoutGlobalScopes()->pluck('rccm_document_path'))
            ->filter()
            ->unique()
            ->filter(fn ($path) => PrivateDocuments::isAllowed($path));

        $moved = $missing = $already = 0;
        foreach ($paths as $path) {
            $disk = PrivateDocuments::diskFor($path);
            if ($disk === PrivateDocuments::DISK) {
                $already++;
                continue;
            }
            if ($disk === null) {
                $missing++;
                continue;
            }
            if ($this->option('dry-run')) {
                $this->line("À déplacer : {$path}");
                $moved++;
                continue;
            }
            PrivateDocuments::moveFromPublic($path) ? $moved++ : $this->warn("Échec : {$path}");
        }

        $verb = $this->option('dry-run') ? 'à déplacer' : 'déplacé(s)';
        $this->info("{$moved} document(s) {$verb}, {$already} déjà privé(s), {$missing} introuvable(s).");

        return self::SUCCESS;
    }
}

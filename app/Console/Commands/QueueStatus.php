<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * État des files de tâches (connexion « database ») : jobs en attente, en cours et échoués
 * par file, plus ancien job en attente, et files qui ne sont PAS traitées par le worker
 * (config queue.worker_queues). Lecture seule.
 *
 * Contexte : en octobre 2026 le cron ne traitait que default,notifications — les
 * reversements (payouts) et l'intégration Jeko (payments) restaient bloqués sans bruit.
 */
class QueueStatus extends Command
{
    protected $signature = 'files:etat';

    protected $description = 'Affiche les jobs en attente et échoués par file, et les files non traitées par le worker';

    public function handle(): int
    {
        $connection = config('queue.default');
        if (config("queue.connections.{$connection}.driver") !== 'database') {
            $this->warn("La file utilise le pilote « {$connection} » : cette commande ne lit que le pilote database.");

            return self::SUCCESS;
        }

        $workerQueues = config('queue.worker_queues', []);
        $jobsTable = config("queue.connections.{$connection}.table", 'jobs');
        $failedTable = config('queue.failed.table', 'failed_jobs');

        $pending = Schema::hasTable($jobsTable)
            ? DB::table($jobsTable)
                ->selectRaw('queue, COUNT(*) as total, SUM(CASE WHEN reserved_at IS NULL THEN 0 ELSE 1 END) as running, MIN(available_at) as oldest')
                ->groupBy('queue')->get()->keyBy('queue')
            : collect();
        $failed = Schema::hasTable($failedTable)
            ? DB::table($failedTable)->selectRaw('queue, COUNT(*) as total, MAX(failed_at) as last_failed')
                ->groupBy('queue')->get()->keyBy('queue')
            : collect();

        $queues = collect($workerQueues)->merge($pending->keys())->merge($failed->keys())->unique()->values();
        $now = now()->getTimestamp();
        $unhandled = [];

        $rows = $queues->map(function (string $queue) use ($pending, $failed, $workerQueues, $now, &$unhandled) {
            $p = $pending->get($queue);
            $f = $failed->get($queue);
            $handled = in_array($queue, $workerQueues, true);
            $waiting = $p ? (int) $p->total - (int) $p->running : 0;
            if (!$handled && $waiting > 0) {
                $unhandled[] = $queue;
            }

            return [
                $queue,
                $handled ? 'oui' : 'NON',
                $waiting,
                $p ? (int) $p->running : 0,
                $p && $p->oldest ? $this->age($now - (int) $p->oldest) : '—',
                $f ? (int) $f->total : 0,
                $f && $f->last_failed ? \Carbon\Carbon::parse($f->last_failed)->format('d/m H:i') : '—',
            ];
        })->all();

        $this->table(['File', 'Traitée', 'En attente', 'En cours', 'Plus ancien', 'Échoués', 'Dernier échec'], $rows);

        if ($unhandled) {
            $this->error('Jobs en attente dans des files non traitées par le worker : ' . implode(', ', $unhandled));
        }

        $this->line('Files du worker : ' . implode(',', $workerQueues));
        $this->line('Ligne cron worker : ' . self::workerCronLine());
        $this->line('Détail des échecs : php artisan queue:failed — relancer : php artisan queue:retry all');

        return self::SUCCESS;
    }

    /** Ligne cron cPanel recommandée pour le worker (flock : jamais deux workers en même temps). */
    public static function workerCronLine(string $home = '/home/menupro1', string $php = '/usr/local/bin/php'): string
    {
        $queues = implode(',', config('queue.worker_queues', []));

        return "* * * * * cd {$home}/MenuPro && /usr/bin/flock -n /tmp/menupro-queue.lock {$php} artisan queue:work database --queue={$queues} --tries=3 --max-time=55 --sleep=3 >> /dev/null 2>&1";
    }

    private function age(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return match (true) {
            $seconds < 120 => $seconds . ' s',
            $seconds < 7200 => intdiv($seconds, 60) . ' min',
            $seconds < 172800 => intdiv($seconds, 3600) . ' h',
            default => intdiv($seconds, 86400) . ' j',
        };
    }
}

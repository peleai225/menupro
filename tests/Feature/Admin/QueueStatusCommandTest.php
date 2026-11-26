<?php

namespace Tests\Feature\Admin;

use App\Console\Commands\QueueStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * files:etat — files du worker (default, notifications, payments, payouts) et jobs bloqués
 * dans une file que le cron ne traite pas.
 */
class QueueStatusCommandTest extends TestCase
{
    use RefreshDatabase;

    private function job(string $queue, ?int $reservedAt = null): void
    {
        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => $reservedAt,
            'available_at' => now()->subMinutes(30)->getTimestamp(),
            'created_at' => now()->subMinutes(30)->getTimestamp(),
        ]);
    }

    public function test_worker_handles_the_four_queues_used_by_the_code(): void
    {
        $this->assertSame(['default', 'notifications', 'payments', 'payouts'], config('queue.worker_queues'));

        $line = QueueStatus::workerCronLine();
        $this->assertStringContainsString('--queue=default,notifications,payments,payouts', $line);
        $this->assertStringContainsString('flock -n', $line);
        $this->assertStringContainsString('cd /home/menupro1/MenuPro', $line);
    }

    public function test_it_lists_pending_and_failed_jobs_per_queue_and_flags_unhandled_queues(): void
    {
        config(['queue.default' => 'database']);
        $this->job('payouts');
        $this->job('payouts');
        $this->job('payments', now()->getTimestamp());
        $this->job('stale_avant_2026_10_24');
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'payouts',
            'payload' => '{}',
            'exception' => 'Erreur Jeko',
            'failed_at' => now(),
        ]);

        $this->artisan('files:etat')
            ->expectsTable(
                ['File', 'Traitée', 'En attente', 'En cours', 'Plus ancien', 'Échoués', 'Dernier échec'],
                [
                    ['default', 'oui', 0, 0, '—', 0, '—'],
                    ['notifications', 'oui', 0, 0, '—', 0, '—'],
                    ['payments', 'oui', 0, 1, '30 min', 0, '—'],
                    ['payouts', 'oui', 2, 0, '30 min', 1, now()->format('d/m H:i')],
                    ['stale_avant_2026_10_24', 'NON', 1, 0, '30 min', 0, '—'],
                ]
            )
            ->expectsOutputToContain('non traitées par le worker : stale_avant_2026_10_24')
            ->assertSuccessful();
    }
}

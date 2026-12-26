<?php

namespace Modules\DeviceSubscriptions\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\DeviceSubscriptions\Application\Services\DeviceAppCatalog;
use Modules\DeviceSubscriptions\Application\Services\SyncChangeService;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;

/**
 * Prunes each business's sync change log of rows older than the retention window
 * (ADR 0011, Decision 14). Scheduled daily (see the module's Routes/console.php);
 * also runnable on demand with `--days=` to override the configured window.
 *
 * The window is set per app, because each app promises its users its own number of
 * days ({@see DeviceAppCatalog::syncRetentionDays()}). An app at 0 keeps its whole log.
 *
 * The oplog would otherwise grow unbounded — a busy shop writes on the order of a
 * thousand rows a day, most never read again after the first pull. Pruning bounds
 * that; a device offline longer than the window re-bootstraps from a snapshot
 * rather than replaying history that no longer exists.
 */
class PruneSyncChangesCommand extends Command
{
    protected $signature = 'device-subscriptions:prune-sync-changes {--days= : Use this window (days) for every app}';

    protected $description = 'Prune sync change-log rows older than the retention window.';

    public function handle(SyncChangeService $changes, DeviceAppCatalog $apps): int
    {
        $option = $this->option('days');

        /** @var array<string, int> $pruned rows removed per app */
        $pruned = [];

        DeviceBusiness::query()
            ->select('id', 'app_name')
            ->chunkById(100, function ($businesses) use ($changes, $apps, $option, &$pruned): void {
                foreach ($businesses as $business) {
                    $days = $option !== null ? (int) $option : $apps->syncRetentionDays($business->app_name);
                    $removed = $days > 0 ? $changes->prune($business->id, Carbon::now()->subDays($days)) : 0;

                    $label = $days > 0 ? "{$business->app_name}, older than {$days} day(s)" : "{$business->app_name}, retention is off";
                    $pruned[$label] = ($pruned[$label] ?? 0) + $removed;
                }
            });

        foreach ($pruned as $label => $total) {
            $this->info("{$label}: pruned {$total} sync change(s).");
        }

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;

/**
 * Artisan command to populate the local cached Graylog source inventory.
 *
 * Schedule via cron (e.g. every 5-10 minutes) for large fleets (1,000-10,000+ devices)
 * so Fleet Overview renders instantaneously without hitting Graylog's bucket cap.
 */
final class SyncInventoryCommand extends Command
{
    protected $signature = 'graylog:sync-inventory
        {--range=3600 : Lookback window in seconds (300..604800)}
        {--limit=5000 : Maximum buckets requested in the global Graylog aggregation pass (500..10000)}
        {--reset-silence : Explicitly reset log-silence learning state when changing --range}';

    protected $description = 'Sync Graylog 7 source counts into the local cached inventory for fast, exhaustive Fleet Overview audits';

    public function handle(GraylogDataService $service): int
    {
        $range = (int) $this->option('range');
        $limit = (int) $this->option('limit');
        $resetSilence = (bool) $this->option('reset-silence');

        $this->info("Syncing Graylog 7 source inventory (range={$range}s, global limit={$limit})...");

        $locked = CacheManager::withLock('sync_inventory', 300, static fn (): array => CacheManager::withConcurrencyLimit('scheduled', static fn (): array => $service->syncSourceInventory($range, $limit, null, null, null, null, $resetSilence), 300));
        if (! $locked['acquired']) {
            $this->warn('Another graylog:sync-inventory process holds the distributed lock. Skipping overlapping run.');

            return self::SUCCESS;
        }
        $slot = $locked['result'];
        if (is_array($slot) && empty($slot['acquired'])) {
            $this->warn('Scheduled concurrency limit reached. Skipping run.');

            return self::SUCCESS;
        }
        $result = is_array($slot) ? ($slot['result'] ?? []) : [];

        if (! empty($result['error'])) {
            $this->error((string) $result['error']);

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Enabled devices: %d | Sources indexed: %d | Batched fallback candidates: %d | Truncated: %s',
            (int) ($result['devices_total'] ?? 0),
            (int) ($result['sources_indexed'] ?? 0),
            (int) ($result['batched_candidates'] ?? 0),
            ! empty($result['truncated']) ? 'yes' : 'no'
        ));
        $this->line('Saved to: '.(string) ($result['path'] ?? ''));

        $silence = is_array($result['silence'] ?? null) ? $result['silence'] : [];
        if (! empty($silence['enabled'])) {
            if (! empty($silence['warning'])) {
                $this->warn('Log silence monitor: '.(string) $silence['warning']);
            }
            $this->line(sprintf(
                'Log silence monitor: tracked %d | learning %d | silent %d | not monitored %d | events written %d',
                (int) ($silence['tracked'] ?? 0),
                (int) ($silence['learning'] ?? 0),
                (int) ($silence['silent'] ?? 0),
                (int) ($silence['not_monitored'] ?? 0),
                (int) ($silence['events_written'] ?? 0)
            ));
        }

        if (! empty($result['errors'])) {
            foreach ($result['errors'] as $err) {
                $this->warn((string) $err);
            }

            return ! empty($result['written']) ? self::SUCCESS : self::FAILURE;
        }

        $this->info('Graylog source inventory synced successfully.');

        return self::SUCCESS;
    }
}

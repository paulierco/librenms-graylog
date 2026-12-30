<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\EventIngestionService;

/**
 * Artisan command to ingest Graylog 7 Events/Alerts into LibreNMS Eventlog idempotently.
 */
final class IngestEventsCommand extends Command
{
    protected $signature = 'graylog:ingest-events
        {--range=900 : Lookback window in seconds (60..86400)}
        {--limit=50 : Max events to inspect per run (1..100)}';

    protected $description = 'Ingest Graylog 7 Events/Alerts into LibreNMS Eventlog (deduplicated by Graylog event ID)';

    public function handle(EventIngestionService $service): int
    {
        $range = (int) $this->option('range');
        $limit = (int) $this->option('limit');

        $locked = CacheManager::withLock('ingest_events', 180, static fn (): array => $service->ingestRecentFromGraylog($range, $limit));
        if (! $locked['acquired']) {
            $this->warn('Another graylog:ingest-events process holds the distributed lock. Skipping overlapping run.');

            return self::SUCCESS;
        }
        $res = $locked['result'];
        $failed = (int) ($res['failed'] ?? 0);
        if (! $res['ok'] && $failed === 0) {
            $this->error((string) ($res['error'] ?? 'Failed to ingest Graylog events.'));

            return self::FAILURE;
        }

        $summary = sprintf(
            'Graylog events processed: %d | Newly ingested: %d | Duplicates skipped: %d | Failed: %d',
            (int) ($res['total'] ?? 0),
            (int) ($res['ingested'] ?? 0),
            (int) ($res['duplicates'] ?? 0),
            $failed
        );

        if ($failed > 0 || ! $res['ok']) {
            $this->error($summary);
            if (! empty($res['error'])) {
                $this->error((string) $res['error']);
            }

            return self::FAILURE;
        }

        $this->info($summary);

        return self::SUCCESS;
    }
}

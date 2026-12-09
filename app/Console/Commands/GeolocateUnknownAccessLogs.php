<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use React\EventLoop\Loop;
use React\Http\Browser;

/**
 * Backfills country/city for access_logs rows with country UNKNOWN (the
 * queue-recovery rows) on a ReactPHP event loop, so the work is paced in
 * small non-blocking ticks and a long run cannot hog the database or CPU:
 *  - phase 1 reuses locations of IPs this hub already geolocated (one small
 *    indexed chunk per tick);
 *  - phase 2 resolves the rest via ip-api.com batch lookups with async HTTP
 *    (100 IPs/request, max 15 requests/minute).
 * Resumable: rows keep country UNKNOWN until resolved; unresolvable IPs are
 * marked UNRESOLVED so they are never retried.
 */
class GeolocateUnknownAccessLogs extends Command
{
    protected $signature = 'access-logs:geolocate-unknown
        {--limit-ips=0 : Stop after resolving this many IPs via the API (0 = all)}
        {--skip-api : Only run the free pass that reuses already-known IPs}
        {--api-interval=4.2 : Seconds between API batches (15/min allowed)}';

    protected $description = 'Backfill geo data for UNKNOWN access_logs rows asynchronously (ReactPHP event loop; reuse pass + rate-limited ip-api.com batches)';

    private const BATCH = 100;      // ip-api.com batch max

    private const REUSE_CHUNK = 500; // known IPs re-applied per tick

    private int $reusedRows = 0;

    private int $resolvedIps = 0;

    private int $updatedRows = 0;

    private int $failedBatches = 0;

    private ?string $reuseCursor = '';

    private string $apiCursor = '';

    public function handle(): int
    {
        // One resolver per hub at a time: the scheduler, a manual run and a
        // long backfill must never stack API consumers on the shared rate limit.
        $lock = \Illuminate\Support\Facades\Cache::lock('geolocate-unknown-run', 3 * 3600);
        if (! $lock->get()) {
            $this->info('Another geolocation run is active; skipping.');

            return self::SUCCESS;
        }

        try {
            return $this->runBackfill();
        } finally {
            $lock->release();
        }
    }

    protected function runBackfill(): int
    {
        $start = DB::table('access_logs')->where('country', 'UNKNOWN')->count();
        $this->info("UNKNOWN rows at start: {$start}");
        if ($start === 0) {
            return self::SUCCESS;
        }

        $loop = Loop::get();
        $browser = (new Browser($loop))->withTimeout(20);
        $limitIps = (int) $this->option('limit-ips');
        $interval = max(4.0, (float) $this->option('api-interval'));

        // Phase 1: one small indexed chunk per tick, rescheduled until done.
        $this->info('Phase 1: reusing IPs this hub already geolocated…');
        $reuseTick = function () use (&$reuseTick, $loop, $browser, $interval, $limitIps) {
            if ($this->reuseChunk()) {
                $loop->addTimer(0.05, $reuseTick); // yield between chunks

                return;
            }
            $this->newLine();
            $this->info("Phase 1 done: {$this->reusedRows} rows filled from known IPs");
            if (! $this->option('skip-api')) {
                $this->startApiPhase($loop, $browser, $interval, $limitIps);
            }
        };
        $loop->futureTick($reuseTick);

        $loop->run();

        $left = DB::table('access_logs')->where('country', 'UNKNOWN')->count();
        $this->newLine();
        $this->info('UNKNOWN rows remaining: '.$left.' (resolved '.($start - $left).' this run)');

        return self::SUCCESS;
    }

    /** @return bool true while there are more known-IP chunks to apply */
    protected function reuseChunk(): bool
    {
        $known = DB::table('access_logs')
            ->whereNotIn('country', ['UNKNOWN', 'UNRESOLVED', ''])
            ->when($this->reuseCursor !== '', fn ($q) => $q->where('ip_address', '>', $this->reuseCursor))
            ->select('ip_address', DB::raw('MAX(id) as id'))
            ->groupBy('ip_address')
            ->orderBy('ip_address')
            ->limit(self::REUSE_CHUNK)
            ->get();

        if ($known->isEmpty()) {
            return false;
        }
        $this->reuseCursor = (string) $known->last()->ip_address;

        $sources = DB::table('access_logs')
            ->whereIn('id', $known->pluck('id'))
            ->get(['ip_address', 'country', 'city', 'lat', 'long']);
        foreach ($sources as $src) {
            $this->reusedRows += DB::table('access_logs')
                ->where('country', 'UNKNOWN')
                ->where('ip_address', $src->ip_address)
                ->update([
                    'country' => $src->country,
                    'city' => $src->city,
                    'lat' => $src->lat,
                    'long' => $src->long,
                ]);
        }
        $this->output->write("\r  reused rows updated: {$this->reusedRows}   ");

        return true;
    }

    protected function startApiPhase($loop, Browser $browser, float $interval, int $limitIps): void
    {
        $this->info('Phase 2: resolving remaining IPs via ip-api.com (async, '.round(60 / $interval, 1).' batches/min)…');

        $inFlight = false;
        $timer = $loop->addPeriodicTimer($interval, function () use (&$timer, &$inFlight, $loop, $browser, $limitIps) {
            if ($inFlight) {
                return; // never overlap requests; keeps us inside the rate limit
            }
            if ($limitIps > 0 && $this->resolvedIps >= $limitIps) {
                $this->finishApiPhase($loop, $timer, "stopped at --limit-ips={$limitIps}");

                return;
            }

            // Cursor pagination: never rescan resolved ranges for the next batch.
            $ips = DB::table('access_logs')
                ->where('country', 'UNKNOWN')
                ->when($this->apiCursor !== '', fn ($q) => $q->where('ip_address', '>', $this->apiCursor))
                ->distinct()
                ->orderBy('ip_address')
                ->limit(self::BATCH)
                ->pluck('ip_address')
                ->all();
            if ($ips === [] && $this->apiCursor !== '') {
                $this->apiCursor = ''; // wrap once for rows that appeared behind the cursor

                return;
            }
            if ($ips === []) {
                $this->finishApiPhase($loop, $timer, 'no UNKNOWN IPs left');

                return;
            }
            $this->apiCursor = (string) end($ips);

            $inFlight = true;
            $browser->post(
                'http://ip-api.com/batch?fields=status,countryCode,city,lat,lon,query',
                ['Content-Type' => 'application/json'],
                json_encode(array_values($ips))
            )->then(
                function ($response) use (&$inFlight) {
                    $inFlight = false;
                    $this->failedBatches = 0;
                    $this->applyApiResults((array) json_decode((string) $response->getBody(), true));
                },
                function (\Throwable $e) use (&$inFlight, &$timer, $loop) {
                    $inFlight = false;
                    $this->failedBatches++;
                    Log::warning('geolocate-unknown: batch failed', ['error' => $e->getMessage()]);
                    if ($this->failedBatches >= 5) {
                        $this->finishApiPhase($loop, $timer, 'too many consecutive API failures — re-run later to resume');
                    }
                }
            );
        });
    }

    /** @param  list<array<string, mixed>>  $results */
    protected function applyApiResults(array $results): void
    {
        foreach ($results as $hit) {
            $ip = (string) ($hit['query'] ?? '');
            if ($ip === '') {
                continue;
            }
            $country = strtoupper(trim((string) ($hit['countryCode'] ?? '')));
            $values = ($hit['status'] ?? '') === 'success' && $country !== ''
                ? [
                    'country' => $country,
                    'city' => (string) ($hit['city'] ?? ''),
                    'lat' => isset($hit['lat']) ? (string) $hit['lat'] : '',
                    'long' => isset($hit['lon']) ? (string) $hit['lon'] : '',
                ]
                : ['country' => 'UNRESOLVED'];

            $this->updatedRows += DB::table('access_logs')
                ->where('country', 'UNKNOWN')
                ->where('ip_address', $ip)
                ->update($values);
            $this->resolvedIps++;
        }
        $this->output->write("\r  ips resolved: {$this->resolvedIps}  rows updated: {$this->updatedRows}   ");
    }

    protected function finishApiPhase($loop, $timer, string $reason): void
    {
        $loop->cancelTimer($timer);
        $this->newLine();
        $this->info("Phase 2 finished ({$reason}): {$this->resolvedIps} IPs resolved, {$this->updatedRows} rows updated");
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeolocateUnknownAccessLogs extends Command
{
    protected $signature = 'access-logs:geolocate-unknown
        {--limit-ips=0 : Stop after resolving this many IPs via the API (0 = all)}
        {--skip-api : Only run the free pass that reuses already-known IPs}';

    protected $description = 'Backfill country/city for access_logs rows with country UNKNOWN (queue-recovery rows): first reuse IPs this hub already geolocated, then resolve the rest via ip-api.com batch lookups';

    private const BATCH = 100;           // ip-api.com batch max

    private const DELAY_SECONDS = 4.2;   // 15 batch requests/min allowed

    public function handle(): int
    {
        $start = DB::table('access_logs')->where('country', 'UNKNOWN')->count();
        $this->info("UNKNOWN rows at start: {$start}");

        $this->reuseKnownIps();

        if (! $this->option('skip-api')) {
            $this->resolveViaApi((int) $this->option('limit-ips'));
        }

        $left = DB::table('access_logs')->where('country', 'UNKNOWN')->count();
        $this->info('UNKNOWN rows remaining: '.$left.' (resolved '.($start - $left).')');

        return self::SUCCESS;
    }

    /** Free pass: an IP geolocated before Aug 2026 keeps the same location. */
    protected function reuseKnownIps(): void
    {
        $this->info('Phase 1: reusing IPs this hub already geolocated…');
        $updated = 0;

        DB::table('access_logs')
            ->whereNotIn('country', ['UNKNOWN', ''])
            ->select('ip_address', DB::raw('MAX(id) as id'))
            ->groupBy('ip_address')
            ->orderBy('ip_address')
            ->chunk(2000, function ($known) use (&$updated) {
                $sources = DB::table('access_logs')
                    ->whereIn('id', $known->pluck('id'))
                    ->get(['ip_address', 'country', 'city', 'lat', 'long']);
                foreach ($sources as $src) {
                    $updated += DB::table('access_logs')
                        ->where('country', 'UNKNOWN')
                        ->where('ip_address', $src->ip_address)
                        ->update([
                            'country' => $src->country,
                            'city' => $src->city,
                            'lat' => $src->lat,
                            'long' => $src->long,
                        ]);
                }
                $this->output->write("\r  reused rows updated: {$updated}   ");
            });

        $this->newLine();
        $this->info("Phase 1 done: {$updated} rows filled from known IPs");
    }

    protected function resolveViaApi(int $limitIps): void
    {
        $this->info('Phase 2: resolving remaining IPs via ip-api.com (batch, rate-limited)…');
        $resolvedIps = 0;
        $updatedRows = 0;
        $failedBatches = 0;

        while (true) {
            if ($limitIps > 0 && $resolvedIps >= $limitIps) {
                $this->newLine();
                $this->info("Stopping at --limit-ips={$limitIps}");
                break;
            }

            $ips = DB::table('access_logs')
                ->where('country', 'UNKNOWN')
                ->distinct()
                ->orderBy('ip_address')
                ->limit(self::BATCH)
                ->pluck('ip_address')
                ->all();
            if ($ips === []) {
                break;
            }

            try {
                $response = Http::timeout(20)->post(
                    'http://ip-api.com/batch?fields=status,countryCode,city,lat,lon,query',
                    array_values($ips)
                );
                if (! $response->ok()) {
                    throw new \RuntimeException('HTTP '.$response->status());
                }
                $results = $response->json();
            } catch (\Throwable $e) {
                $failedBatches++;
                Log::warning('geolocate-unknown: batch failed', ['error' => $e->getMessage()]);
                if ($failedBatches >= 5) {
                    $this->error('Too many consecutive API failures; stopping (re-run later to resume).');

                    return;
                }
                sleep(30);

                continue;
            }
            $failedBatches = 0;

            foreach ((array) $results as $hit) {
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
                    // Unresolvable (reserved ranges, defunct ranges): mark so we don't retry forever.
                    : ['country' => 'UNRESOLVED'];

                $updatedRows += DB::table('access_logs')
                    ->where('country', 'UNKNOWN')
                    ->where('ip_address', $ip)
                    ->update($values);
                $resolvedIps++;
            }

            $this->output->write("\r  ips resolved: {$resolvedIps}  rows updated: {$updatedRows}   ");
            usleep((int) (self::DELAY_SECONDS * 1_000_000));
        }

        $this->newLine();
        $this->info("Phase 2 done: {$resolvedIps} IPs resolved, {$updatedRows} rows updated");
    }
}

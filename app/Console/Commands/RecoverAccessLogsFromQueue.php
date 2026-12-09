<?php

namespace App\Console\Commands;

use App\Jobs\AccessLogJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverAccessLogsFromQueue extends Command
{
    protected $signature = 'access-logs:recover-from-queue
        {--chunk=2000 : Jobs examined per round}
        {--dry-run : Count what would be recovered without writing or deleting}';

    protected $description = 'Replay stuck AccessLogJob queue entries into access_logs with their original dates (no per-visit geo lookups)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(100, (int) $this->option('chunk'));

        $recovered = 0;
        $skipped = 0;
        $deletedJobs = 0;
        $byMonth = [];
        $lastId = 0;

        while (true) {
            $jobs = DB::table('jobs')
                ->where('id', '>', $lastId)
                ->whereNull('reserved_at')
                ->where('payload', 'like', '%AccessLogJob%')
                ->orderBy('id')
                ->limit($chunk)
                ->get(['id', 'payload', 'created_at']);

            if ($jobs->isEmpty()) {
                break;
            }
            $lastId = (int) $jobs->last()->id;

            $rows = [];
            $doneIds = [];
            foreach ($jobs as $job) {
                $doneIds[] = (int) $job->id;
                $parsed = $this->extract((string) $job->payload);
                if ($parsed === null || $this->isPrivateIp($parsed['ip'])) {
                    $skipped++;

                    continue;
                }

                $when = date('Y-m-d H:i:s', (int) $job->created_at);
                $byMonth[substr($when, 0, 7)] = ($byMonth[substr($when, 0, 7)] ?? 0) + 1;
                $rows[] = [
                    'ip_address' => $parsed['ip'],
                    'country' => 'UNKNOWN', // geo deliberately skipped: 1.25M ipinfo calls would take weeks and smash rate limits
                    'city' => '',
                    'lat' => '',
                    'long' => '',
                    'publication_id' => $parsed['publication_id'],
                    'user_id' => $parsed['user_id'],
                    'created_at' => $when,
                    'updated_at' => $when,
                ];
            }

            if (! $dryRun) {
                DB::transaction(function () use ($rows, $doneIds, &$recovered, &$deletedJobs) {
                    foreach (array_chunk($rows, 500) as $batch) {
                        DB::table('access_logs')->insert($batch);
                        $recovered += count($batch);
                    }
                    $deletedJobs += DB::table('jobs')->whereIn('id', $doneIds)->delete();
                });
            } else {
                $recovered += count($rows);
            }

            $this->output->write("\r  processed up to job #{$lastId}  recovered={$recovered}  skipped={$skipped}   ");
        }

        $this->newLine();
        ksort($byMonth);
        foreach ($byMonth as $month => $count) {
            $this->line("  {$month}: {$count}");
        }
        $this->info(($dryRun ? '[DRY RUN] would recover ' : 'recovered ').$recovered
            ." visits, skipped {$skipped} (private IP / unreadable), "
            .($dryRun ? 'no jobs deleted' : "removed {$deletedJobs} queue rows"));

        return self::SUCCESS;
    }

    /**
     * @return array{ip: string, user_id: ?string, publication_id: ?int}|null
     */
    protected function extract(string $payload): ?array
    {
        try {
            $decoded = json_decode($payload);
            $command = $decoded->data->command ?? null;
            if (! is_string($command)) {
                return null;
            }
            $job = unserialize($command);
            if (! $job instanceof AccessLogJob) {
                return null;
            }

            [$ip, $request, $userId] = (function () {
                return [$this->ip_address ?? '', $this->request ?? null, $this->userId ?? null];
            })->call($job);

            $publicationId = null;
            if (is_array($request) && isset($request['id']) && is_numeric($request['id'])) {
                $publicationId = (int) $request['id'];
            }

            $ip = trim((string) $ip);
            if ($ip === '') {
                return null;
            }

            return [
                'ip' => $ip,
                'user_id' => ($userId !== null && $userId !== '') ? (string) $userId : null,
                'publication_id' => $publicationId,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function isPrivateIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}

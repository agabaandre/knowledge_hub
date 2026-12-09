<?php

namespace App\Jobs;

use App\Models\AccessLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class AccessLogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    
    private $ip_address;

    /** @var array|\Illuminate\Http\Request */
    private $request;

    /** @var int|string|null Authenticated user id when the hit was logged (queue workers have no session). */
    private $userId;

    /** @var string|null Browser user agent (bots are flagged, not dropped). */
    private $userAgent;

    /** @var string|null Session visit key; repeat hits update last_activity_at on this row. */
    private $visitKey;

    /**
     * Create a new job instance.
     *
     * @param  array|\Illuminate\Http\Request  $request
     */
    public function __construct($ip, $request, $userId = null, $userAgent = null, $visitKey = null)
    {
        $this->ip_address = $ip;
        $this->request = $request;
        $this->userId = $userId;
        $this->userAgent = $userAgent;
        $this->visitKey = $visitKey;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        try{
            // Skip private/local IPs. Bots are LOGGED but flagged, so the
            // dashboard can exclude them without losing the audit trail.
            if ($this->isPrivateIp($this->ip_address)) {
                return;
            }

            // Never call a geo API inline: a blocking lookup per visit stalls
            // the queue worker. Known IPs reuse their last location via one
            // indexed query; new IPs are stored as UNKNOWN and resolved in
            // batches by the async (ReactPHP) access-logs:geolocate-unknown
            // command the scheduler runs.
            $country = 'UNKNOWN';
            $city = '';
            $lat = '';
            $long = '';
            try {
                $known = \Illuminate\Support\Facades\DB::table('access_logs')
                    ->where('ip_address', $this->ip_address)
                    ->whereNotIn('country', ['UNKNOWN', 'UNRESOLVED', ''])
                    ->orderByDesc('id')
                    ->first(['country', 'city', 'lat', 'long']);
                if ($known) {
                    $country = (string) $known->country;
                    $city = (string) ($known->city ?? '');
                    $lat = (string) ($known->lat ?? '');
                    $long = (string) ($known->long ?? '');
                }
            } catch (\Throwable $e) {
                Log::debug('Geo reuse lookup failed', ['ip' => $this->ip_address, 'error' => $e->getMessage()]);
            }

            // Infer resource info from request
            $publicationId = null;
            try {
                if (is_array($this->request)) {
                    $publicationId = $this->request['id'] ?? null;
                } elseif ($this->request instanceof \Illuminate\Http\Request) {
                    $publicationId = $this->request->input('id');
                    if (!$publicationId) {
                        $path = $this->request->path();
                        if (stripos($path, 'records/resource') !== false) {
                            $publicationId = $this->request->query('id');
                            if (! $publicationId && preg_match('#records/resource/([\w\-]+)#', $path, $matches)) {
                                $publicationId = \App\Models\Publication::query()
                                    ->where('slug', $matches[1])
                                    ->value('id');
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                // ignore
            }

            $locationLog = new AccessLog();
            $locationLog->ip_address = $this->ip_address;
            $locationLog->country    = $country ?: 'UNKNOWN';
            $locationLog->city       = $city ?: '';
            $locationLog->lat        = $lat ?: '';
            $locationLog->long       = $long ?: '';
            $locationLog->publication_id = $publicationId;
            $uid = $this->userId ?? optional(current_user())->id;
            $locationLog->user_id = $uid !== null && $uid !== '' ? (string) $uid : null;

            $ua = $this->userAgent;
            if ($ua === null && $this->request instanceof \Illuminate\Http\Request) {
                $ua = (string) $this->request->header('User-Agent');
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('access_logs', 'is_bot')) {
                $locationLog->user_agent = $ua !== null ? mb_substr((string) $ua, 0, 500) : null;
                $locationLog->is_bot = \App\Support\BotDetector::isBot($ua ?? ($this->legacyUa() ?: null));
                $locationLog->session_key = $this->visitKey;
                $locationLog->last_activity_at = now();
            }

            // Best-effort save without crashing
            try {
                $locationLog->save();
                if ($publicationId && is_numeric($publicationId)) {
                    publication_touch_last_visited((int) $publicationId);
                }
            } catch (\Throwable $e) {
                Log::debug('AccessLog save failed', ['error' => $e->getMessage()]);
            }

        } catch(\Throwable $exception){
            Log::debug('AccessLogJob exception', ['error' => $exception->getMessage()]);
        }
    }

    private function isPrivateIp($ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return true;
        $long = ip2long($ip);
        // 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 127.0.0.0/8
        $private = (
            ($long >= ip2long('10.0.0.0')    && $long <= ip2long('10.255.255.255')) ||
            ($long >= ip2long('172.16.0.0')  && $long <= ip2long('172.31.255.255')) ||
            ($long >= ip2long('192.168.0.0') && $long <= ip2long('192.168.255.255')) ||
            ($long >= ip2long('127.0.0.0')   && $long <= ip2long('127.255.255.255'))
        );
        return $private;
    }

    /** Old queued payloads sometimes carried the UA inside the request array. */
    private function legacyUa(): string
    {
        try {
            if ($this->request instanceof \Illuminate\Http\Request) {
                return (string) $this->request->header('User-Agent');
            }
            if (is_array($this->request)) {
                return (string) ($this->request['HTTP_USER_AGENT'] ?? '');
            }
        } catch (\Throwable $e) {
        }

        return '';
    }

}


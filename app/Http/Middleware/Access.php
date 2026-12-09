<?php

namespace App\Http\Middleware;

use App\Jobs\AccessLogJob;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Access
{
    /** Seconds between activity pings per session (keeps DB writes rare). */
    private const ACTIVITY_PING_SECONDS = 120;

    public function handle(Request $request, Closure $next)
    {
        $ip = config('app.debug') ? '127:0:0:1' : $request->ip();

        // One access_logs row per (ip, user) session; repeat requests only
        // refresh last_activity_at so time-on-site can be measured.
        $userId = auth()->id();
        $sessionKey = 'access_logged_'.md5($ip.'_'.($userId ?? 'guest'));

        if (! session()->has($sessionKey)) {
            $logData = $request->all();

            unset($logData['cover']);
            unset($logData['files']);
            unset($logData['attachments']);
            unset($logData['file']);
            unset($logData['image']);
            unset($logData['photo']);
            unset($logData['logo']);
            unset($logData['favicon']);
            unset($logData['spotlight_banner']);
            unset($logData['flag']);

            $visitKey = (string) Str::uuid();
            AccessLogJob::dispatch($ip, $logData, $userId, (string) $request->userAgent(), $visitKey);

            session()->put($sessionKey, $visitKey);
            session()->put($sessionKey.'_ping', time());
        } else {
            $this->recordActivity($sessionKey);
        }

        return $next($request);
    }

    /**
     * At most one indexed UPDATE per session every ACTIVITY_PING_SECONDS;
     * failures never affect the request.
     */
    protected function recordActivity(string $sessionKey): void
    {
        try {
            $lastPing = (int) session()->get($sessionKey.'_ping', 0);
            if (time() - $lastPing < self::ACTIVITY_PING_SECONDS) {
                return;
            }
            session()->put($sessionKey.'_ping', time());

            $visitKey = (string) session()->get($sessionKey);
            if ($visitKey === '' || ! str_contains($visitKey, '-')) {
                return; // legacy boolean marker from before this change
            }

            DB::table('access_logs')
                ->where('session_key', $visitKey)
                ->update(['last_activity_at' => now()]);
        } catch (\Throwable $e) {
            // Logging must never break the page.
        }
    }
}

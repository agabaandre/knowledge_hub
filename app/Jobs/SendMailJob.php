<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\User;

class SendMailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The shared Africa CDC Email Server allows 60 requests/min on
     * /integrations/send; several hubs send through it, so each hub
     * paces itself well below that.
     */
    private const SENDS_PER_MINUTE = 25;

    private const LIMITER_KEY = 'mail-http-send-pace';

    /**
     * Create a new job instance.
     *
     * @return void
     */
    private $data;
    
    public function __construct($data)
    {
        $this->data = $data;
        // Set queue to 'default' via the trait's method
        $this->onQueue('default');
    }

    /**
     * Mail jobs released by the pacer must survive many attempts; retry
     * on a time budget instead of an attempt count.
     *
     * @return \DateTimeInterface
     */
    public function retryUntil()
    {
        return now()->addHours(6);
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        // Pace sends so the shared mail server's rate limit is never hit.
        // Cache may be unwritable for some CLI users; pacing is then skipped
        // and the 429 handler below still protects us.
        try {
            if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts(self::LIMITER_KEY, self::SENDS_PER_MINUTE)) {
                $this->release(\Illuminate\Support\Facades\RateLimiter::availableIn(self::LIMITER_KEY) + random_int(1, 15));

                return;
            }
            \Illuminate\Support\Facades\RateLimiter::hit(self::LIMITER_KEY, 60);
        } catch (\Throwable $e) {
            \Log::warning('SendMailJob: rate limiter unavailable, sending unpaced: '.$e->getMessage());
        }

        // Long-lived queue workers keep the config from their boot; re-apply
        // the admin-configured mail driver and credentials for every send.
        try {
            \App\Support\EmailConfig::clearCache();
            \App\Support\EmailConfig::applyRuntimeConfig();
        } catch (\Throwable $e) {
            \Log::warning('SendMailJob: could not refresh email runtime config: '.$e->getMessage());
        }

        $request = is_array($this->data) ? (object) $this->data : $this->data;
        $to = $request->email ?? $request->to ?? null;
        if (!$to) {
            \Log::error('SendMailJob: no recipient (email/to) in payload', ['data_keys' => array_keys((array) $request)]);
            throw new \RuntimeException('No recipient email in mail job payload.');
        }
        \Log::info('SendMailJob: sending to recipient', ['to' => $to, 'subject' => $request->subject ?? $request->title ?? '']);
        $result = send_email($request);

        if (is_array($result) && isset($result['success']) && $result['success'] === false) {
            $message = $result['message'] ?? 'Email sending failed';
            if (str_contains($message, '429') || stripos($message, 'Too Many') !== false) {
                \Log::warning('SendMailJob: mail server rate limit hit, retrying later', ['to' => $to]);
                $this->release(90 + random_int(0, 60));

                return;
            }
            \Log::error('SendMailJob: send_email failed', ['to' => $to, 'message' => $message]);
            throw new \RuntimeException($message);
        }

        $user = User::where('email', $to)->first();
        
        if($user && $user->fcm_token){
            sendPushNotification($request->subject,html_to_text($request->body),$user->fcm_token);
        }
    }
}

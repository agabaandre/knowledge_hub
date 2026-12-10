<?php

namespace App\Support;

/**
 * Answers one question: can this hub actually deliver an email right now?
 *
 * Email verification (registration and social login) is only enforced when
 * this returns true; otherwise accounts are auto-verified so users are never
 * locked out by a missing or broken mail channel.
 */
class EmailDeliverability
{
    public static function canSendEmail(): bool
    {
        try {
            // Runtime email config is applied every boot by AppServiceProvider
            // (and re-applied by SendMailJob), so config() is current here.
            $driver = (string) config('emails.driver', 'smtp');

            if ($driver === 'http') {
                return (new \App\Services\HttpNotificationsMailClient())->isConfigured();
            }

            if ($driver === 'exchange') {
                $exchange = (array) config('exchange-email', []);

                return ! empty($exchange['tenant_id'])
                    && ! empty($exchange['client_id'])
                    && ! empty($exchange['client_secret']);
            }

            if ($driver === 'log') {
                // Mail is written to the log file; no user ever receives a link.
                return false;
            }

            if (EmailDrivers::usesApi($driver)) {
                return (new \App\Services\TransactionalMailClient())->isConfigured($driver);
            }

            // smtp or other transport-based mailers: a host must be configured.
            $host = (string) (config('mail.mailers.smtp.host') ?: config('mail.host', ''));

            return $host !== '';
        } catch (\Throwable $e) {
            \Log::warning('EmailDeliverability check failed: '.$e->getMessage());

            return false;
        }
    }
}

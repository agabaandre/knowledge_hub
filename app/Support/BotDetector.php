<?php

namespace App\Support;

/**
 * Classifies a visit's user agent as automated traffic. Visits are still
 * logged (bots are flagged, not dropped) so totals can be audited, but the
 * dashboard metrics exclude is_bot rows to avoid over-reporting.
 */
final class BotDetector
{
    /** Substrings that identify crawlers, scrapers, previews and monitors. */
    private const PATTERNS = [
        'bot', 'spider', 'crawl', 'slurp', 'curl', 'wget', 'python', 'scrapy',
        'httpclient', 'okhttp', 'go-http-client', 'java/', 'libwww', 'aiohttp',
        'node-fetch', 'axios', 'guzzle', 'headless', 'phantomjs', 'puppeteer',
        'playwright', 'selenium', 'lighthouse', 'pagespeed', 'pingdom',
        'uptime', 'monitor', 'statuscake', 'site24x7', 'facebookexternalhit',
        'bingpreview', 'whatsapp', 'telegrambot', 'slackbot', 'discordbot',
        'embedly', 'quora link preview', 'validator', 'archive.org',
        'semrush', 'ahrefs', 'mj12', 'dotbot', 'petalbot', 'bytespider',
        'gptbot', 'ccbot', 'claudebot', 'perplexity', 'dataforseo', 'zoominfo',
    ];

    public static function isBot(?string $userAgent): bool
    {
        $ua = strtolower(trim((string) $userAgent));
        if ($ua === '') {
            return true; // real browsers always send a user agent
        }

        foreach (self::PATTERNS as $pattern) {
            if (str_contains($ua, $pattern)) {
                return true;
            }
        }

        return false;
    }
}

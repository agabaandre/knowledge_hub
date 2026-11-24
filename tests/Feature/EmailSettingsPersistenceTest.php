<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Repositories\SettingsRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Regression: every general settings save used to rewrite email_driver with
 * the submitted value defaulting to 'exchange', so saving any other Configure
 * tab reset a database-stored driver choice.
 */
class EmailSettingsPersistenceTest extends TestCase
{
    use DatabaseTransactions;

    private function applyEmail(Setting $settings, array $input): void
    {
        $method = new \ReflectionMethod(SettingsRepository::class, 'applyEmailSettings');
        $method->setAccessible(true);
        $method->invoke(app(SettingsRepository::class), $settings, Request::create('/admin/settings', 'POST', $input));
    }

    public function test_saving_without_the_email_form_keeps_the_stored_driver(): void
    {
        $settings = Setting::where('status', 'active')->first() ?: Setting::query()->first();
        $this->assertNotNull($settings);

        $settings->email_driver = 'smtp';

        // A save from another Configure tab carries no email fields at all.
        $this->applyEmail($settings, ['site_name' => 'Hub']);

        $this->assertSame('smtp', $settings->email_driver, 'driver untouched by unrelated saves');
    }

    public function test_submitting_the_email_form_still_updates_the_driver(): void
    {
        $settings = Setting::where('status', 'active')->first() ?: Setting::query()->first();
        $this->assertNotNull($settings);

        $this->applyEmail($settings, ['email_driver' => 'smtp']);

        // Stored as an override (or null when it equals the .env default).
        $envDriver = \App\Support\EmailConfig::envDriverFromEnv();
        $expected = $envDriver === 'smtp' ? null : 'smtp';
        $this->assertSame($expected, $settings->email_driver);
    }
}

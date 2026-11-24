<?php

namespace Tests\Feature;

use App\Repositories\SettingsRepository;
use App\Support\SsoConfig;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Regression: saving the social-login form a second time (e.g. to flip an
 * Enable switch) used to erase the stored credentials, because
 * applyRuntimeConfig() had copied them into config('services.*') and the
 * resolver then mistook them for .env values.
 */
class SsoSettingsPersistenceTest extends TestCase
{
    use DatabaseTransactions;

    private function saveSso(array $input): void
    {
        $request = Request::create('/admin/configure/sso', 'POST', $input);
        app(SettingsRepository::class)->saveSsoIntegrations($request);
        SsoConfig::clearCache();
    }

    public function test_credentials_survive_a_second_save_after_runtime_config_applied(): void
    {
        $clientId = 'test-google-client-'.uniqid();

        $this->saveSso([
            'google_client_id' => $clientId,
            'google_client_secret' => 'test-secret-123',
            'enable_google_login' => '1',
        ]);

        $this->assertTrue(SsoConfig::providerConfigured('google'), 'configured after first save');

        // What every request does at boot — previously poisoned the resolver.
        SsoConfig::applyRuntimeConfig();

        // Second save: same client id, blank secret (masked field), toggling enable.
        $this->saveSso([
            'google_client_id' => $clientId,
            'google_client_secret' => '',
            'enable_google_login' => '1',
        ]);

        // The DB override must survive — in-process config can mask its loss,
        // but the next request would resolve from an empty .env and fail.
        $stored = \Illuminate\Support\Facades\DB::table('setting')
            ->where('status', 'active')->value('google_client_id')
            ?? \Illuminate\Support\Facades\DB::table('setting')->value('google_client_id');
        $this->assertSame($clientId, (string) $stored, 'client id survives resave in the database');

        $this->assertSame($clientId, (string) SsoConfig::resolve('GOOGLE_CLIENT_ID', 'google_client_id', ''), 'client id resolves after resave');
        $this->assertTrue(SsoConfig::providerConfigured('google'), 'still configured after resave');
        $this->assertTrue(SsoConfig::providerAvailable('google'), 'available: enabled + configured');
    }

    public function test_disabled_or_unconfigured_providers_are_not_available(): void
    {
        $this->saveSso([
            'google_client_id' => 'test-google-client-'.uniqid(),
            'google_client_secret' => 'test-secret-123',
            'enable_google_login' => '0',
        ]);

        $this->assertTrue(SsoConfig::providerConfigured('google'));
        $this->assertFalse(SsoConfig::providerLoginEnabled('google'), 'switch off = disabled');
        $this->assertFalse(SsoConfig::providerAvailable('google'), 'disabled provider is not available');
    }
}

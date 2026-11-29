<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SiteSettingSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function cmsHeaders(): array
    {
        Permission::findOrCreate('landing-cms.manage', 'web');

        $user = User::factory()->create();
        $user->givePermissionTo('landing-cms.manage');

        return ['Authorization' => 'Bearer '.$this->apiTokenFor($user)];
    }

    public function test_general_settings_update_clears_all_arbitrary_javascript(): void
    {
        $headers = $this->cmsHeaders();

        SiteSetting::current()->update([
            'analytics_script' => '<script>window.oldAnalytics = true</script>',
            'pixel_script' => '<script>window.oldPixel = true</script>',
            'custom_js' => 'window.oldCustom = true',
        ]);

        $payload = [
            'site_name' => 'Duta Indah Residences',
            'logo_media_id' => null,
            'default_theme' => 'system',
            'primary_color' => '#0f766e',
            'secondary_color' => '#f59e0b',
            'default_language' => 'id',
            'maintenance_mode' => false,
            'maintenance_message' => null,
            'custom_css' => 'body { color: #111; }',
            'analytics_script' => '<script>window.attackerAnalytics = true</script>',
            'pixel_script' => '<script>window.attackerPixel = true</script>',
            'custom_js' => 'window.attackerCustom = true',
        ];

        $this->putJson('/api/v1/cms/settings/general', $payload, $headers)
            ->assertOk();

        $setting = SiteSetting::current();
        $this->assertNull($setting->analytics_script);
        $this->assertNull($setting->pixel_script);
        $this->assertNull($setting->custom_js);
        $this->assertSame('body { color: #111; }', $setting->custom_css);
    }

    public function test_api_responses_include_content_security_policy(): void
    {
        $headers = $this->cmsHeaders();

        $response = $this->getJson('/api/v1/cms/settings/general', $headers)->assertOk();

        $policy = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($policy);
        $this->assertStringContainsString("script-src 'self'", $policy);
    }
}

<?php

namespace Tests\Feature;

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\MediaProcessingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class MediaUploadSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function cmsHeaders(): array
    {
        Permission::findOrCreate('landing-cms.manage', 'web');

        $user = User::factory()->create();
        $user->givePermissionTo('landing-cms.manage');

        return ['Authorization' => 'Bearer '.$this->apiTokenFor($user)];
    }

    public function test_upload_is_reencoded_as_webp_with_a_server_generated_name(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('malicious.php', 200, 150);

        $media = app(MediaProcessingService::class)->storeUploadedFile($file);

        $this->assertSame('image/webp', $media->mime_type);
        $this->assertStringEndsWith('.webp', $media->path);
        $this->assertStringNotContainsString('malicious', $media->path);
        Storage::disk('public')->assertExists($media->path);
        $this->assertIsArray($media->variants);
    }

    public function test_media_endpoint_rejects_mime_outside_the_allowlist(): void
    {
        Storage::fake('public');
        $headers = $this->cmsHeaders();

        $file = UploadedFile::fake()->create('malware.exe', 100, 'application/x-msdownload');

        $this->postJson('/api/v1/cms/media', [
            'file' => $file,
            'alt_text' => 'Invalid upload',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertSame(0, MediaAsset::count());
    }

    public function test_media_pagination_is_capped_at_100(): void
    {
        $headers = $this->cmsHeaders();

        $response = $this->getJson('/api/v1/cms/media?per_page=1000', $headers)->assertOk();

        $this->assertLessThanOrEqual(100, $response->json('meta.per_page'));
    }

    public function test_media_pagination_contract_exposes_items_and_meta_at_response_root(): void
    {
        $headers = $this->cmsHeaders();

        MediaAsset::create([
            'disk' => 'public',
            'mime_type' => 'image/webp',
            'path' => 'media/1.webp',
        ]);
        MediaAsset::create([
            'disk' => 'public',
            'mime_type' => 'image/webp',
            'path' => 'media/2.webp',
        ]);

        $response = $this->getJson('/api/v1/cms/media?per_page=24', $headers)
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 24)
            ->assertJsonPath('meta.total', 2);

        $this->assertCount(2, $response->json('data'));
        $this->assertNull($response->json('data.data'));
    }
}

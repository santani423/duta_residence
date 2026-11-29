<?php

namespace Tests\Feature;

use App\Models\LandingContactMessage;
use App\Models\LandingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LandingCmsAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_contact_form_saves_a_valid_message(): void
    {
        RateLimiter::clear('landing-contact:'.sha1('127.0.0.1|visitor@example.com'));

        $this->postJson('/api/v1/landing/contact', [
            'name' => 'Pengunjung Kawasan',
            'email' => 'visitor@example.com',
            'phone' => '081234567890',
            'subject' => 'Informasi fasilitas',
            'message' => 'Saya ingin mengetahui jadwal kunjungan fasilitas kawasan.',
        ], ['HTTP_X_FORWARDED_FOR' => '127.0.0.1'])->assertCreated();

        $this->assertDatabaseHas('landing_contact_messages', [
            'email' => 'visitor@example.com',
            'subject' => 'Informasi fasilitas',
            'status' => 'new',
        ]);
        $this->assertSame(1, LandingContactMessage::count());
    }

    public function test_public_contact_form_rejects_honeypot_and_invalid_payload(): void
    {
        $this->postJson('/api/v1/landing/contact', [
            'name' => 'A',
            'email' => 'invalid',
            'phone' => '1',
            'subject' => 'x',
            'message' => 'short',
            'website' => 'spam.example',
        ], ['HTTP_X_FORWARDED_FOR' => '127.0.0.2'])->assertUnprocessable();

        $this->assertSame(0, LandingContactMessage::count());
    }

    public function test_public_event_detail_rejects_draft_and_rejects_inactive(): void
    {
        $draft = LandingEvent::query()->create([
            'title' => 'Rapat Kawasan',
            'slug' => 'rapat-kawasan',
            'status' => 'draft',
            'is_active' => true,
        ]);
        $this->getJson('/api/v1/landing/events/'.$draft->slug)->assertNotFound();

        $inactive = LandingEvent::query()->create([
            'title' => 'Acara Lama',
            'slug' => 'acara-lama',
            'status' => 'published',
            'is_active' => false,
        ]);
        $this->getJson('/api/v1/landing/events/'.$inactive->slug)->assertNotFound();

        $published = LandingEvent::query()->create([
            'title' => 'Festival Kawasan',
            'slug' => 'festival-kawasan',
            'status' => 'published',
            'is_active' => true,
        ]);
        $this->getJson('/api/v1/landing/events/'.$published->slug)->assertOk()
            ->assertJsonPath('data.slug', 'festival-kawasan');
    }
}

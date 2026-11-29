<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Keystone\Admin\Models\ContentAsset;
use Tests\TestCase;

class LocalSiteResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app->instance('env', 'local');
        config(['keystone.modules.mfa' => false, 'services.keystone.url' => 'http://kirbycreative.local/api',
            'services.keystone.token' => 'test-token', 'app.url' => 'http://client.kirbycreative.local']);
        Http::preventStrayRequests();
    }

    public function test_reset_removes_content_and_restarts_onboarding_without_removing_accounts(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('content/test.txt', 'Test content');
        $owner = User::factory()->create(['role' => 'owner', 'onboarded' => true]);
        $loginBefore = $owner->getRawOriginal();
        $owner->onboardingState()->update(['company_name' => 'Old brand']);
        ContentAsset::create(['user_id' => $owner->id, 'title' => 'Test', 'type' => 'document', 'disk' => 'local',
            'path' => 'content/test.txt', 'original_filename' => 'test.txt', 'mime_type' => 'text/plain',
            'size' => 12, 'ingestion_status' => 'processed']);
        Cache::put('canonical-site.published', ['old' => true]);
        Http::fake(['*/local-site/reset' => Http::response(['reset' => true])]);

        $this->actingAs($owner)->get(route('admin.local-reset.show'))->assertOk()->assertSee('Type RESET');
        $this->post(route('admin.local-reset.store'), ['confirmation' => 'RESET'])
            ->assertRedirect(route('keystone.admin.onboarding.show'));

        $this->assertDatabaseCount('users', 1);
        $this->assertFalse($owner->fresh()->onboarded);
        foreach (['name', 'email', 'password', 'role', 'remember_token', 'mfa_secret', 'mfa_confirmed_at'] as $field) {
            $this->assertSame($loginBefore[$field] ?? null, $owner->fresh()->getRawOriginal($field), $field.' must survive a site reset.');
        }
        $this->assertAuthenticatedAs($owner);
        $this->assertDatabaseCount('onboardings', 0);
        $this->assertDatabaseCount('content_assets', 0);
        Storage::disk('local')->assertMissing('content/test.txt');
        $this->assertFalse(Cache::has('canonical-site.published'));
        Http::assertSent(fn ($request) => $request->hasHeader('X-Keystone-Site-Url', 'http://client.kirbycreative.local')
            && $request['confirmation'] === 'RESET');
    }

    public function test_invalid_confirmation_and_service_failure_keep_local_data(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'onboarded' => true]);
        $owner->onboardingState()->update(['company_name' => 'Keep me']);
        $this->actingAs($owner)->post(route('admin.local-reset.store'), ['confirmation' => 'reset'])
            ->assertSessionHasErrors('confirmation');
        Http::assertNothingSent();
        Http::fake(['*/local-site/reset' => Http::response(['message' => 'Busy'], 409)]);
        $this->post(route('admin.local-reset.store'), ['confirmation' => 'RESET'])
            ->assertSessionHasErrors('confirmation');
        $this->assertTrue($owner->fresh()->onboarded);
        $this->assertDatabaseHas('onboardings', ['company_name' => 'Keep me']);
    }

    public function test_guests_non_owners_and_non_local_environments_cannot_reset(): void
    {
        $this->post(route('admin.local-reset.store'), ['confirmation' => 'RESET'])->assertRedirect(route('login'));
        $editor = User::factory()->create(['role' => 'editor']);
        $this->actingAs($editor)->post(route('admin.local-reset.store'), ['confirmation' => 'RESET'])->assertForbidden();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->app->instance('env', 'production');
        $this->actingAs($owner)->post(route('admin.local-reset.store'), ['confirmation' => 'RESET'])->assertNotFound();
        $this->app->instance('env', 'local');
        config(['services.keystone.url' => 'https://kirbycreative.co/api']);
        $this->post(route('admin.local-reset.store'), ['confirmation' => 'RESET'])->assertForbidden();
        Http::assertNothingSent();
    }
}

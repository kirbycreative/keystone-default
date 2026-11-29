<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BrandStyleGuideTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['keystone.modules.mfa' => false, 'services.keystone.url' => 'https://kirbycreative.example/api',
            'services.keystone.token' => 'test-token', 'app.url' => 'https://client.example']);
        Http::preventStrayRequests();
    }

    public function test_brand_generation_requires_approval_and_preserves_the_current_inputs(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'onboarded' => false]);
        $user->onboardingState()->update(['step' => 2, 'current_section' => 2, 'dns_verified' => true]);
        $stage = 'style_guide_review';
        Http::fake(function ($request) use (&$stage) {
            if (str_ends_with($request->url(), 'style-guide-decision')) {
                $stage = 'style_guide_approved';
            }

            return Http::response(['submission' => ['id' => 'BRAND01', 'status' => 'processing', 'stage' => $stage,
                'result' => ['style_guide' => ['summary' => 'Warm and welcoming']]]], 200);
        });
        $details = ['company_name' => 'Northstar', 'company_description' => 'Coffee',
            'business_category' => 'Cafe', 'region' => 'Austin', 'region_scope' => 'regional',
            'ideal_customer' => 'Local professionals', 'brand_personality_voice' => 'Welcoming',
            'primary_color' => '#123456', 'secondary_color' => '#abcdef', 'primary_colors' => ['#123456', '#abcdef']];

        $this->actingAs($user)->get(route('keystone.admin.onboarding.show'))->assertOk()
            ->assertSee('id="brand-style-guide"', false)->assertSee('Generate style guide');
        $this->postJson(route('keystone.admin.onboarding.brand'), $details)->assertOk()
            ->assertJsonPath('approved', false)->assertJsonPath('guide.summary', 'Warm and welcoming');
        $this->assertSame(2, $user->onboardingState()->current_section);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['phase'] === 'brand'
            && data_get($request->data(), 'audience.ideal_customer') === 'Local professionals'
            && data_get($request->data(), 'brand.personality_voice') === 'Welcoming');
        $this->postJson(route('keystone.admin.onboarding.brand'), $details + ['_action' => 'continue'])->assertUnprocessable();
        $this->postJson(route('keystone.admin.onboarding.style-guide-decision'), ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('approved', true);
        $this->postJson(route('keystone.admin.onboarding.brand'), $details + ['_action' => 'continue'])
            ->assertOk()->assertJsonPath('continue', true);
        $this->assertSame(3, $user->onboardingState()->current_section);
        $details['ideal_customer'] = 'Different audience';
        $this->postJson(route('keystone.admin.onboarding.brand'), $details + ['_action' => 'continue'])->assertUnprocessable();
        $this->assertSame(2, $user->onboardingState()->current_section);
    }

    public function test_later_steps_cannot_bypass_brand_approval(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'onboarded' => false]);
        $user->onboardingState()->update(['step' => 5, 'dns_verified' => true]);
        $this->actingAs($user)->putJson(route('keystone.admin.onboarding.current-section'), ['current_section' => 3])->assertUnprocessable();
        $this->postJson(route('keystone.admin.onboarding.inspiration'), ['inspiration_domains' => []])->assertUnprocessable();
        $this->postJson(route('keystone.admin.onboarding.materials'))->assertUnprocessable();
        Http::assertNothingSent();
    }
}

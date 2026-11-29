<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Keystone\Admin\Services\KeystoneApiService;
use Tests\TestCase;

class StyleGuideDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_html_guide_is_saved_downloadable_and_updated_on_revision(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $onboarding = $user->onboardingState();
        $onboarding->update(['company_name' => 'Example Brand', 'generation_remote_id' => 'guide-123']);
        $remote = ['submission' => ['stage' => 'style_guide_review', 'status' => 'processing', 'style_guide_preview_html' => '<html>First guide</html>', 'result' => ['style_guide' => ['summary' => 'First guide']]]];
        $api = $this->mock(KeystoneApiService::class);
        $api->shouldReceive('onboardingCompletion')->with('guide-123')->times(4)->andReturn($remote, $remote, $remote, array_replace_recursive($remote, ['submission' => ['style_guide_preview_html' => '<html>Revised guide</html>']]));
        $this->actingAs($user)->withSession(['mfa_passed' => true]);
        $this->getJson(route('keystone.admin.onboarding.brand-guide'))->assertOk()->assertJsonStructure(['downloadHtmlUrl']);
        $directory = 'assets/style-guides/'.$onboarding->getKey();
        Storage::disk('public')->assertExists([$directory.'/style-guide.html']);
        $this->get(route('keystone.admin.onboarding.brand-guide-download'))->assertDownload('example-brand-style-guide.html');
        $this->get(route('keystone.admin.onboarding.brand-guide-download'))->assertDownload('example-brand-style-guide.html');
        $this->getJson(route('keystone.admin.onboarding.brand-guide'))->assertOk();
        Storage::disk('public')->assertMissing([$directory.'/style-guide.pdf', $directory.'/style-guide.json']);
        $this->assertSame('<html>Revised guide</html>', Storage::disk('public')->get($directory.'/style-guide.html'));
    }

    public function test_download_requires_sign_in(): void
    {
        $this->get(route('keystone.admin.onboarding.brand-guide-download'))->assertRedirect(route('login'));
    }
}

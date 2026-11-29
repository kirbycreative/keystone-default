<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Keystone\Admin\Http\Controllers\PageSuggestionController;
use Keystone\Admin\Models\PageSuggestion;
use Tests\TestCase;

class PageSuggestionFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_layout_review_renders_transient_previews_without_persisting_them(): void
    {
        config(['services.keystone.url' => 'http://kirbycreative.local/api', 'services.keystone.token' => 'test']);
        $user = User::factory()->create(['role' => 'owner']);
        $user->onboardingState()->update(['generation_remote_id' => 'brief', 'generation_stage' => 'page_layout_generation']);
        $result = ['page_layouts' => ['pages' => [[
            'title' => 'Home', 'strategy' => 'Introduce the business', 'sections' => [[
                'blueprint_id' => 12, 'title' => 'Hero', 'purpose' => 'Introduction', 'content_brief' => 'Welcome visitors',
            ]],
        ]]]];
        Http::fake(['*/onboarding/completions/brief' => Http::response(['submission' => [
            'stage' => 'page_layout_review', 'status' => 'processing', 'result' => $result,
            'layout_previews' => [12 => ['preview_html' => '<h1>Rendered hero</h1>', 'source_images' => []]],
        ]])]);
        $this->actingAs($user);
        \Illuminate\Support\Facades\View::share('errors', new \Illuminate\Support\ViewErrorBag());
        $request = Request::create('/admin');
        $request->setUserResolver(fn () => $user);
        $html = app(\Keystone\Admin\Http\Controllers\DashboardController::class)($request)->render();
        $this->assertStringContainsString('Ready for review', $html);
        $this->assertStringContainsString('srcdoc="&lt;h1&gt;Rendered hero&lt;/h1&gt;"', $html);
        $this->assertSame($result, $user->onboardingState()->fresh()->generation_result);
    }

    public function test_generation_needs_no_uploaded_materials(): void
    {
        config(['services.keystone.url' => 'http://kirbycreative.local/api', 'services.keystone.token' => 'test', 'app.url' => 'http://client.kirbycreative.local']);
        $user = User::factory()->create(['role' => 'owner']);
        $user->onboardingState()->update(['generation_remote_id' => 'brief']);
        Http::fake(['*/site-trees' => Http::response(['site_tree' => ['id' => 'layout', 'status' => 'queued']], 202)]);
        $request = Request::create('/admin/page-suggestions/generate', 'POST');
        $request->setUserResolver(fn () => $user);
        app(PageSuggestionController::class)->generate($request);
        Http::assertSent(fn ($request) => $request['asset_ids'] === [] && $request['base_submission_id'] === 'brief');
        $this->assertSame('queued', $user->onboardingState()->fresh()->site_layout_status);
    }

    public function test_completed_result_imports_hierarchy_and_preserves_review_decisions(): void
    {
        config(['services.keystone.url' => 'http://kirbycreative.local/api', 'services.keystone.token' => 'test', 'app.url' => 'http://client.kirbycreative.local']);
        $user = User::factory()->create(['role' => 'owner']);
        $user->onboardingState()->update(['site_layout_remote_id' => 'ready', 'site_layout_status' => 'completed']);
        Http::fake(['*/site-trees/ready' => Http::response(['site_tree' => ['status' => 'completed', 'pages' => [
            ['key' => 'home', 'title' => 'Home', 'slug' => '/', 'goal' => 'Introduce', 'rationale' => 'Help visitors understand the business before choosing a service.',
                'evidence' => [
                    ['url' => 'https://competitor.example/services', 'observation' => 'The competitor links its services directly from the home page.'],
                    ['url' => 'javascript:alert(1)', 'observation' => 'Unsafe citation'],
                    ['url' => 'https://competitor.example/empty', 'observation' => ''],
                ], 'sections' => []],
            ['key' => 'services', 'parent_key' => 'home', 'title' => 'Services', 'slug' => 'services', 'goal' => 'Explain services', 'sections' => []],
        ]]])]);
        $request = Request::create('/admin/page-suggestions');
        $request->setUserResolver(fn () => $user);
        app(PageSuggestionController::class)->index($request);
        $home = PageSuggestion::where('slug', '/')->firstOrFail();
        $this->assertSame('Help visitors understand the business before choosing a service.', $home->rationale);
        $this->assertCount(1, $home->suggested_copy['evidence']);
        $this->assertSame('https://competitor.example/services', $home->suggested_copy['evidence'][0]['url']);
        $this->assertSame($home->id, PageSuggestion::where('slug', 'services')->firstOrFail()->parent_id);
        $home->update(['status' => 'approved']);
        app(PageSuggestionController::class)->index($request);
        $this->assertSame('approved', $home->fresh()->status);
        $this->assertSame(2, PageSuggestion::count());
        $this->actingAs($user);
        \Illuminate\Support\Facades\View::share('errors', new \Illuminate\Support\ViewErrorBag());
        $html = app(PageSuggestionController::class)->index($request)->render();
        $this->assertStringContainsString('Why this page', $html);
        $this->assertStringContainsString('Supporting research', $html);
        $this->assertStringContainsString('https://competitor.example/services', $html);
        $this->assertStringContainsString('The competitor links its services directly from the home page.', $html);
        $this->assertStringNotContainsString('Unsafe citation', $html);
        $this->assertStringContainsString('Generate site tree', $html);
        $this->assertStringContainsString('Services', $html);
        $this->assertStringNotContainsString('Start review', $html);

    }
    public function test_submitting_reviewed_pages_starts_content_and_redirects_to_dashboard(): void
    {
        config(['services.keystone.url' => 'http://kirbycreative.local/api', 'services.keystone.token' => 'test', 'app.url' => 'http://client.kirbycreative.local']);
        $user = User::factory()->create(['role' => 'owner']);
        $user->onboardingState()->update(['generation_remote_id' => 'brief', 'generation_stage' => 'page_tree_review', 'site_layout_remote_id' => 'ready', 'site_layout_status' => 'completed']);
        foreach (['/' => 'approved', 'unused' => 'rejected'] as $slug => $status) {
            PageSuggestion::create(['user_id' => $user->id, 'title' => $slug, 'slug' => $slug, 'summary' => 'Page', 'rationale' => 'Needed', 'source_asset_ids' => [], 'status' => $status, 'suggested_copy' => ['layout_id' => 'ready']]);
        }
        Http::fake([
            '*/site-trees/ready' => Http::response(['site_tree' => ['status' => 'completed', 'pages' => []]]),
            '*/page-tree-decision' => Http::response(['submission' => ['stage' => 'site_build', 'status' => 'processing']]),
        ]);
        $request = Request::create('/admin/page-suggestions');
        $request->setUserResolver(fn () => $user);
        $this->actingAs($user);
        \Illuminate\Support\Facades\View::share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->assertStringContainsString('Submit approved pages and continue', app(PageSuggestionController::class)->index($request)->render());
        $this->withoutMiddleware()->actingAs($user)
            ->post(route('keystone.admin.page-suggestions.submit'))
            ->assertRedirect(route('keystone.admin.dashboard'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/page-tree-decision') && $request['site_tree_id'] === 'ready' && $request['approved_slugs'] === ['/']);
        $this->assertSame('site_build', $user->onboardingState()->fresh()->generation_stage);
    }

    public function test_submission_is_blocked_while_any_page_is_unreviewed(): void
    {
        $user = User::factory()->create(['role' => 'owner']);
        $user->onboardingState()->update(['generation_remote_id' => 'brief', 'site_layout_remote_id' => 'ready', 'site_layout_status' => 'completed']);
        PageSuggestion::create(['user_id' => $user->id, 'title' => 'Home', 'slug' => '/', 'summary' => 'Page', 'rationale' => 'Needed', 'source_asset_ids' => [], 'status' => 'suggested', 'suggested_copy' => ['layout_id' => 'ready']]);
        Http::fake();
        $this->withoutMiddleware()->actingAs($user)
            ->from(route('keystone.admin.page-suggestions.index'))
            ->post(route('keystone.admin.page-suggestions.submit'))
            ->assertSessionHasErrors('pages');
        Http::assertNothingSent();
    }

    public function test_finished_build_shows_generated_pages_instead_of_restarting_setup(): void
    {
        config(['services.keystone.url' => 'http://kirbycreative.local/api', 'services.keystone.token' => 'test', 'app.url' => 'http://client.kirbycreative.local']);
        $user = User::factory()->create(['role' => 'owner']);
        $user->onboardingState()->update(['generation_remote_id' => 'brief', 'generation_stage' => 'site_build', 'generation_status' => 'processing']);
        Http::fake(['*/onboarding/completions/brief' => Http::response(['submission' => [
            'stage' => 'content_ready', 'status' => 'completed', 'result' => ['generated_content' => ['pages' => [[
                'key' => 'home', 'title' => 'Home', 'sections' => [
                    ['key' => 'hero', 'content' => ['heading' => 'Draft headline', 'body' => '<script>unsafe</script>', 'calls_to_action' => ['Contact us']]],
                    ['key' => 'intro', 'content' => 'Introduction copy'],
                ],
            ]]]],
        ]])]);
        $this->actingAs($user);
        \Illuminate\Support\Facades\View::share('errors', new \Illuminate\Support\ViewErrorBag());
        $request = Request::create('/admin');
        $request->setUserResolver(fn () => $user);
        $html = app(\Keystone\Admin\Http\Controllers\DashboardController::class)($request)->render();
        $this->assertStringContainsString('Your page content is ready to review.', $html);
        $this->assertStringContainsString('Draft headline', $html);
        $this->assertStringContainsString('Introduction copy', $html);
        $this->assertStringContainsString('Contact us', $html);
        $this->assertStringNotContainsString('<script>unsafe</script>', $html);
        $this->assertStringNotContainsString('Review uploads and generate page suggestions.', $html);
        $this->assertSame('content_ready', $user->onboardingState()->fresh()->generation_stage);
    }

}

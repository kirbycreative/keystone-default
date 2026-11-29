<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Keystone\Admin\Models\ContentAsset;
use Keystone\Admin\Models\Onboarding;
use Keystone\Admin\Models\PageSuggestion;
use Keystone\Admin\Services\Totp;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_lands_on_login_before_admin_panel(): void
    {
        User::factory()->create(['role' => User::ROLE_OWNER]);
        $this->fakePublishedSite();
        $this->get('/')->assertOk()->assertViewIs('site.page');
        $this->get(route('keystone.admin.dashboard'))->assertRedirect(route('login'));
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<input-text name="email"', false)
            ->assertSee('<input-text name="password"', false)
            ->assertSee('<input-checkbox name="remember"', false)
            ->assertSee('<input-button class="form-button"', false)
            ->assertSee('Reset your password');
    }

    public function test_https_proxy_headers_are_used_for_routes_and_vite_assets(): void
    {
        $response = $this
            ->withServerVariables(['REMOTE_ADDR' => '10.0.0.10'])
            ->withHeaders([
                'X-Forwarded-Host' => 'client.example.test',
                'X-Forwarded-Proto' => 'https',
            ])
            ->get('/login');

        $response->assertOk();
        $this->assertStringNotContainsString('http://client.example.test/', $response->getContent());
        $this->assertStringContainsString('https://client.example.test/build/assets/', $response->getContent());
    }

    public function test_admin_dashboard_always_loads_the_admin_stylesheet(): void
    {
        $response = $this
            ->actingAs(User::factory()->create())
            ->withSession(['mfa_passed' => true])
            ->get(route('keystone.admin.dashboard'));

        $response->assertOk();
        $this->assertStringContainsString('/build/assets/keystone-', $response->getContent());
        $response->assertSee('keystone-brand-logo', false);
        $response->assertSee('Content Library')->assertSee('Site Editor');

    }

    public function test_admin_pages_share_the_onboarding_sidebar_shell(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create())->withSession(['mfa_passed' => true]);

        foreach (['keystone.admin.dashboard', 'admin.templates.index'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee('class="sidebar-page', false)
                ->assertSee('data-admin-sidebar-toggle', false)
                ->assertSee('class="sidebar-main"', false)
                ->assertSee('aria-label="Administration"', false)
                ->assertSee('Site Editor')
                ->assertDontSee('data-onboarding-progress', false);
        }

        $this->actingAs(User::factory()->create(['onboarded' => false]))
            ->get(route('keystone.admin.onboarding.show'))->assertOk()
            ->assertSee('class="sidebar-main"', false)
            ->assertSee('aria-label="Onboarding Steps"', false)
            ->assertSee('data-onboarding-progress', false)
            ->assertDontSee('Site Editor');
    }

    public function test_mfa_setup_always_loads_the_admin_stylesheet(): void
    {
        $response = $this
            ->actingAs(User::factory()->create([
                'mfa_secret' => null,
                'mfa_confirmed_at' => null,
            ]))
            ->get(route('keystone.admin.mfa.setup'));

        $response->assertOk();
        $this->assertStringContainsString('/build/assets/keystone-', $response->getContent());
        $response->assertSee('keystone-brand-logo', false);
    }

    public function test_user_must_verify_mfa_after_logging_in(): void
    {
        $this->fakePublishedSite();
        User::factory()->create([
            'email' => 'owner@example.com',
            'password' => 'password',
        ]);

        $this->post(route('login.store'), [
            'email' => 'owner@example.com',
            'password' => 'password',
        ])->assertRedirect(route('keystone.admin.dashboard'));

        $this->get('/')->assertOk()->assertViewIs('site.page');
        $this->get(route('keystone.admin.dashboard'))->assertRedirect(route('keystone.admin.mfa.challenge'));
    }

    public function test_new_client_admin_must_set_up_mfa_before_onboarding(): void
    {
        $user = User::factory()->create([
            'onboarded' => false,
            'mfa_secret' => null,
            'mfa_confirmed_at' => null,
        ]);

        $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertRedirect(route('keystone.admin.mfa.setup'));

        $setup = $this->get(route('keystone.admin.mfa.setup'))
            ->assertOk()
            ->assertSee('Set up multi-factor authentication')
            ->assertSee('data-mfa-qr', false)
            ->assertSee('<input-code name="code" length="6" characters="numeric" format="digits"', false);

        $user->refresh();
        $code = app(Totp::class)->code($user->mfa_secret);

        $this->post(route('keystone.admin.mfa.confirm'), ['code' => $code])
            ->assertRedirect(route('keystone.admin.onboarding.show'));

        $this->assertNotNull($user->fresh()->mfa_confirmed_at);
    }

    public function test_admin_uses_keystone_styles_without_client_palette_overrides(): void
    {
        $vite = app(\Illuminate\Foundation\Vite::class);
        $vite->useHotFile(storage_path('framework/testing/no-vite-server'));
        $styles = app(\Keystone\Admin\Services\SiteStyleGuide::class);
        $variables = $styles->defaults();
        $variables['root']['colors']['--color-primary'] = '#123456';
        $styles->save($variables);
        $response = $this->actingAs(User::factory()->create(['onboarded' => false]))
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk()
            ->assertSee($vite->asset('vendor/keystone/admin/resources/css/system/style-guide-variables.css'), false)
            ->assertDontSee($vite->asset('resources/css/system/style-guide-variables.css'), false)
            ->assertDontSee('data-site-style-guide', false)
            ->assertSee('fonts.googleapis.com', false);
        $this->assertSame(5, substr_count($response->getContent(), 'data-indicator="'));
        $this->assertStringContainsString('</form>', $response->getContent());
        $this->assertSame('#123456', $styles->effective()['root']['colors']['--color-primary']);
    }

    public function test_header_hides_admin_navigation_until_onboarding_is_complete(): void
    {
        $user = User::factory()->create(['onboarded' => false]);

        $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk()
            ->assertSee('class="admin-brand"', false)
            ->assertSee($user->name)
            ->assertSee('data-indicator="5"', false)
            ->assertDontSee('Username')
            ->assertDontSee('>Dashboard<', false)
            ->assertDontSee('>Content<', false)
            ->assertDontSee('>Review<', false)
            ->assertDontSee('>Page Suggestions<', false)
            ->assertDontSee('>Templates<', false)
            ->assertSee('Log out');
    }

    public function test_the_real_site_url_skips_dns_onboarding_without_a_lookup(): void
    {
        config(['app.url' => 'http://client.kirbycreative.local']);
        $user = User::factory()->create(['onboarded' => false]);
        $user->onboardingState()->update([
            'step' => Onboarding::STEP_DNS,
            'current_section' => Onboarding::STEP_DNS,
            'dns_verified' => false,
        ]);

        $response = $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk();

        $this->assertDatabaseHas('onboardings', [
            'user_id' => $user->id,
            'step' => Onboarding::STEP_BRAND,
            'current_section' => Onboarding::STEP_BRAND,
            'dns_verified' => true,
        ]);
        $response
            ->assertSee('class="panel panel--lg step hidden" data-step="1"', false)
            ->assertSee('class="panel panel--lg step" data-step="2"', false);
    }

    public function test_a_temporary_url_keeps_dns_onboarding_active(): void
    {
        config(['app.url' => 'https://real-site.example']);
        $user = User::factory()->create(['onboarded' => false]);
        $user->onboardingState()->update([
            'step' => Onboarding::STEP_DNS,
            'current_section' => Onboarding::STEP_DNS,
            'dns_verified' => false,
        ]);

        $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk()
            ->assertSee('class="panel panel--lg step" data-step="1"', false);

        $this->assertDatabaseHas('onboardings', [
            'user_id' => $user->id,
            'step' => Onboarding::STEP_DNS,
            'current_section' => Onboarding::STEP_DNS,
            'dns_verified' => false,
        ]);
    }

    public function test_every_onboarding_step_after_the_first_has_a_non_submitting_back_button(): void
    {
        $response = $this->actingAs(User::factory()->create(['onboarded' => false]))
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk();

        $this->assertSame(4, substr_count($response->getContent(), 'data-onboarding-back>Back</button>'));
        $response
            ->assertSee('type="button" class="btn btn--ghost', false)
            ->assertSee("goToStep(Math.max(1, current - 1))", false);
    }

    public function test_inspiration_sites_use_juice_url_inputs(): void
    {
        Http::fake([
            '*/onboarding/inspiration-previews/01JRESTORED/status' => Http::response([
                'id' => '01JRESTORED',
                'status' => 'completed',
                'metadata' => [
                    'title' => 'KinderCare',
                    'description' => 'Early childhood education and care.',
                ],
                'screenshots' => [
                    'desktop' => [
                        'url' => 'https://signed.example/kindercare-desktop.png',
                        'width' => 1440,
                        'height' => 900,
                    ],
                ],
            ]),
        ]);
        $user = User::factory()->create(['onboarded' => false]);
        $user->onboardingState()->update([
            'inspiration_domains' => ['example.com'],
            'inspiration_previews' => ['https://example.com/' => '01JRESTORED'],
        ]);

        $response = $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk()
            ->assertSee('<juice-forms id="inspiration-form"', false)
            ->assertSee('data-inspection-id="01JRESTORED"', false)
            ->assertSee('KinderCare')
            ->assertSee('Early childhood education and care.')
            ->assertSee('https://signed.example/kindercare-desktop.png', false);

        $inspirationMarkup = strstr(
            strstr($response->getContent(), '<juice-forms id="inspiration-form"'),
            '<script>',
            true,
        );
        $this->assertSame(1, substr_count(
            $inspirationMarkup,
            '<input-text type="url" name="inspiration_domains[]"',
        ));
        $this->assertStringContainsString('data-inspiration-description', $inspirationMarkup);
        $this->assertStringContainsString('data-inspiration-previews', $inspirationMarkup);
        $this->assertStringContainsString('<p class="inspiration-previews__label">Previews</p>', $inspirationMarkup);
        $this->assertStringContainsString('renderInspirationDescription(entry, preview.metadata)', $response->getContent());
        $this->assertStringContainsString("preview.status === 'completed' || hasScreenshots", $response->getContent());
        $this->assertStringContainsString('function invalidateInspirationPreview(entry)', $response->getContent());
        $this->assertStringContainsString("input?.addEventListener('input'", $response->getContent());
        $this->assertStringContainsString('entry.dataset.inspectionId !== String(inspectionId)', $response->getContent());
        $this->assertStringContainsString("setPreviewStatus(entry, 'Gathering screenshots', true, 0)", $response->getContent());
        $this->assertStringContainsString("loader.className = 'inspiration-preview__loader'", $response->getContent());
        $this->assertStringContainsString("preview.current_step || 'Gathering screenshots', true, preview.progress", $response->getContent());
        $this->assertStringContainsString('function normalizeInspirationUrl(value)', $response->getContent());
        $this->assertStringContainsString('statusFailures >= 3', $response->getContent());
        $this->assertStringContainsString('function setInspirationUnavailable(entry)', $response->getContent());
        $this->assertStringContainsString("if (preview.status === 'failed') {", $response->getContent());
        $this->assertStringContainsString('setInspirationUnavailable(entry);', $response->getContent());
        $this->assertStringContainsString('This site was unavailable and was removed from your list.', $response->getContent());
        $this->assertStringContainsString("entry.classList.contains('is-unavailable')", $response->getContent());
        $this->assertStringContainsString('const suggestedSitesPerPage = 5', $response->getContent());
        $this->assertStringContainsString('data-suggested-sites-previous', $response->getContent());
        $this->assertStringContainsString('data-suggested-sites-next', $response->getContent());
        $this->assertStringContainsString('suggestedSiteRankingsMarkup(s.rankings)', $response->getContent());
        $this->assertStringContainsString('data-domain="\' + domain + \'">Use</input-button>', $response->getContent());
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer">View</a>', $response->getContent());
        $this->assertStringContainsString('data-clear-inspiration>Clear</button>', $inspirationMarkup);
        $this->assertStringContainsString('data-delete-inspiration>Delete</button>', $inspirationMarkup);
        $this->assertStringContainsString('async function persistInspirationEntries()', $response->getContent());
        $this->assertStringContainsString("--inspiration-preview-ratio", $response->getContent());
        $this->assertStringContainsString("else if (normalizeInspirationUrl(input?.value))", $response->getContent());
        $this->assertStringContainsString("startInspirationPreview(input).catch", $response->getContent());
        $response->assertSee('Add another inspiration URL', false);
    }

    public function test_inspiration_url_starts_a_responsive_preview_capture(): void
    {
        config([
            'app.url' => 'https://client.example',
            'services.keystone.url' => 'https://kirbycreative.co/api',
            'services.keystone.token' => 'site-token',
        ]);
        Http::fake([
            'https://kirbycreative.co/api/onboarding/inspiration-previews' => Http::response([
                'id' => '01JPREVIEW',
                'status' => 'queued',
            ], 202),
            'https://kirbycreative.co/api/onboarding/inspiration-previews/01JPREVIEW/status' => Http::response([
                'id' => '01JPREVIEW',
                'status' => 'completed',
                'metadata' => [
                    'title' => 'Example Site',
                    'description' => 'A description of the example site.',
                ],
                'screenshots' => [],
            ]),
        ]);
        $user = User::factory()->create(['onboarded' => false]);

        $this->actingAs($user)
            ->postJson(route('keystone.admin.onboarding.inspiration-preview'), ['url' => 'https://example.com'])
            ->assertStatus(202)
            ->assertJsonPath('id', '01JPREVIEW');

        $this->actingAs($user)
            ->getJson(route('keystone.admin.onboarding.inspiration-preview.status', ['inspection' => '01JPREVIEW']))
            ->assertOk()
            ->assertJsonPath('metadata.title', 'Example Site')
            ->assertJsonPath('metadata.description', 'A description of the example site.');

        $this->assertSame(
            ['https://example.com' => '01JPREVIEW'],
            $user->onboardingState()->fresh()->inspiration_previews,
        );
        $this->assertSame(['https://example.com'], $user->onboardingState()->fresh()->inspiration_domains);
    }

    public function test_unranked_cached_site_suggestions_are_refreshed_once_with_source_rankings(): void
    {
        config([
            'app.url' => 'https://client.example',
            'services.keystone.url' => 'https://kirbycreative.co/api',
            'services.keystone.token' => 'site-token',
        ]);
        Http::fake([
            'https://kirbycreative.co/api/ai/top_sites' => Http::response([
                'action' => 'top_sites',
                'result' => ['sites' => collect(range(1, 15))->map(fn (int $rank): array => [
                    'name' => 'Ranked Site '.$rank,
                    'domain' => 'ranked'.$rank.'.example',
                    'reason' => 'Verified search result.',
                    'rankings' => ['google' => $rank, 'brave' => 16 - $rank],
                ])->all()],
            ]),
        ]);
        $user = User::factory()->create(['onboarded' => false]);
        $user->onboardingState()->update([
            'business_category' => 'Daycare',
            'region' => 'Tampa, FL',
            'region_scope' => Onboarding::SCOPE_REGIONAL,
            'suggested_sites' => collect(range(1, 6))->map(fn (int $index): array => [
                'name' => 'Old Site '.$index,
                'domain' => 'old'.$index.'.example',
                'reason' => 'Old unranked suggestion.',
            ])->all(),
        ]);

        $this->actingAs($user)
            ->getJson(route('keystone.admin.onboarding.suggest-sites'))
            ->assertOk()
            ->assertJsonPath('sites.0.rankings.google', 1)
            ->assertJsonPath('sites.0.rankings.brave', 15);

        $this->actingAs($user)
            ->getJson(route('keystone.admin.onboarding.suggest-sites'))
            ->assertOk()
            ->assertJsonPath('sites.0.rankings.google', 1);

        Http::assertSentCount(1);
    }

    public function test_onboarding_restores_and_persists_the_exact_current_section(): void
    {
        $user = User::factory()->create(['onboarded' => false]);
        $user->onboardingState()->update([
            'step' => Onboarding::STEP_MATERIALS,
            'current_section' => Onboarding::STEP_INSPIRATION,
        ]);

        $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk()
            ->assertSee('"currentSection":3', false);

        $this->actingAs($user)
            ->putJson(route('keystone.admin.onboarding.current-section'), [
                'current_section' => Onboarding::STEP_BRAND,
            ])
            ->assertOk()
            ->assertExactJson(['ok' => true, 'currentSection' => Onboarding::STEP_BRAND]);

        $this->assertSame(Onboarding::STEP_BRAND, $user->onboardingState()->fresh()->current_section);

        $this->actingAs($user)
            ->putJson(route('keystone.admin.onboarding.current-section'), [
                'current_section' => Onboarding::STEP_LAUNCH,
            ])
            ->assertUnprocessable();

        $this->assertSame(Onboarding::STEP_BRAND, $user->onboardingState()->fresh()->current_section);
    }

    public function test_onboarding_saves_the_complete_style_guide_brief(): void
    {
        $user = User::factory()->create(['onboarded' => false]);

        $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk()
            ->assertSee('<juice-forms', false)
            ->assertSee('id="brand-form"', false)
            ->assertSee('<input-fieldset label="About the company"', false)
            ->assertSee('description="Describe what you offer and why customers choose you."', false)
            ->assertDontSee('form-fieldset', false)
            ->assertDontSee('brand-form__', false)
            ->assertDontSee('dynamic-form', false)
            ->assertDontSee('class="field', false)
            ->assertSeeInOrder([
                'About the company',
                'name="company_name"',
                'name="business_category"',
                'name="region"',
                'name="company_description"',
                'Branding',
                'name="brand_personality_voice"',
                'name="brand_styles_to_avoid"',
                'name="existing_brand_assets"',
                'name="slogans"',
                'Customer / target audience',
                'name="ideal_customer"',
                'name="region_scope"',
            ], false)
            ->assertSee('name="company_description"', false)
            ->assertSee('name="ideal_customer"', false)
            ->assertSee('name="brand_personality_voice"', false)
            ->assertSee('name="brand_styles_to_avoid"', false)
            ->assertSee('name="existing_brand_assets"', false);

        $this->actingAs($user)
            ->postJson(route('keystone.admin.onboarding.brand'), [
                'company_name' => 'Northstar Coffee',
                'business_category' => 'Specialty coffee shop',
                'company_description' => 'Small-batch coffee with neighborhood hospitality.',
                'ideal_customer' => 'Local professionals who care about quality and craft.',
                'brand_personality_voice' => 'Warm, confident, and refined.',
                'brand_styles_to_avoid' => 'Corporate language and generic stock photography.',
                'existing_brand_assets' => 'Use the licensed Sora font and existing packaging photography.',
                'slogans' => 'Better mornings start here.',
                'region' => 'Austin, TX',
                'region_scope' => Onboarding::SCOPE_REGIONAL,
                'primary_color' => '#123456',
                'secondary_color' => '#abcdef',
                'primary_colors' => ['#123456', '#abcdef', '#f4e8d0'],
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $onboarding = $user->onboarding()->firstOrFail();

        $this->assertSame('Small-batch coffee with neighborhood hospitality.', $onboarding->company_description);
        $this->assertSame('Local professionals who care about quality and craft.', $onboarding->ideal_customer);
        $this->assertSame('Warm, confident, and refined.', $onboarding->brand_personality_voice);
        $this->assertSame('Corporate language and generic stock photography.', $onboarding->brand_styles_to_avoid);
        $this->assertSame('Use the licensed Sora font and existing packaging photography.', $onboarding->existing_brand_assets);
        $this->assertSame('#123456', $onboarding->primary_color);
        $this->assertSame('#abcdef', $onboarding->secondary_color);
        $this->assertSame(['#123456', '#abcdef', '#f4e8d0'], $onboarding->primary_colors);
        $this->assertSame(Onboarding::STEP_BRAND, $onboarding->current_section);
    }

    public function test_inspiration_only_saves_draft_progress_without_starting_generation(): void
    {
        Http::fake();
        $user = User::factory()->create(['onboarded' => false]);
        $user->onboardingState()->update([
            'generation_stage' => 'style_guide_approved',
            'generation_remote_id' => '01BRANDGUIDE',
            'business_category' => 'Specialty coffee shop',
            'region' => 'Austin, TX',
        ]);

        $this->actingAs($user)
            ->postJson(route('keystone.admin.onboarding.inspiration'), [
                'inspiration_domains' => ['https://example.com/menu'],
            ])
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        Http::assertNothingSent();
        $onboarding = $user->onboardingState()->fresh();
        $this->assertSame(['https://example.com/menu'], $onboarding->inspiration_domains);
        $this->assertSame(Onboarding::STEP_MATERIALS, $onboarding->current_section);
    }

    public function test_final_onboarding_submission_uses_the_authenticated_api_without_sending_a_user_id(): void
    {
        config([
            'app.url' => 'https://northstar.example',
            'services.keystone.url' => 'https://kirbycreative.co/api',
            'services.keystone.token' => 'site-token',
        ]);

        Http::fake([
            'https://kirbycreative.co/api/onboarding/completions' => Http::response([
                'submission' => [
                    'id' => '01JONBOARDING',
                    'status' => 'queued',
                ],
            ], 202),
        ]);

        $user = User::factory()->create(['onboarded' => false]);
        $user->onboardingState()->update([
            'generation_stage' => 'style_guide_approved',
            'generation_remote_id' => '01BRANDGUIDE',
            'step' => Onboarding::STEP_LAUNCH,
            'company_name' => 'Northstar Coffee',
            'company_description' => 'Small-batch coffee with neighborhood hospitality.',
            'business_category' => 'Specialty coffee shop',
            'region' => 'Austin, TX',
            'region_scope' => Onboarding::SCOPE_REGIONAL,
            'ideal_customer' => 'Local professionals.',
            'brand_personality_voice' => 'Warm and refined.',
            'brand_styles_to_avoid' => 'Generic corporate styling.',
            'primary_color' => '#123456',
            'secondary_color' => '#abcdef',
            'primary_colors' => ['#123456', '#abcdef'],
            'inspiration_domains' => ['example.com'],
        ]);
        ContentAsset::create([
            'user_id' => $user->id,
            'title' => 'Menu',
            'type' => 'menu',
            'disk' => 'local',
            'path' => 'business-assets/menu.pdf',
            'original_filename' => 'menu.pdf',
            'mime_type' => 'application/pdf',
            'size' => 900,
            'ingestion_status' => ContentAsset::STATUS_PENDING,
            'remote_id' => 'asset-menu',
            'remote_status' => 'completed',
        ]);

        $this->actingAs($user)
            ->post(route('keystone.admin.onboarding.complete'))
            ->assertRedirect(route('keystone.admin.dashboard'));

        Http::assertSent(function (ClientRequest $request): bool {
            $payload = $request->data();

            return $request->url() === 'https://kirbycreative.co/api/onboarding/completions'
                && $request->hasHeader('Authorization', 'Bearer site-token')
                && $request->hasHeader('X-Keystone-Site-Url', 'https://northstar.example')
                && $request->hasHeader('Idempotency-Key', $payload['submission_id'])
                && ! array_key_exists('user_id', $payload)
                && ! array_key_exists('site_id', $payload)
                && ! array_key_exists('customer_id', $payload)
                && data_get($payload, 'company.name') === 'Northstar Coffee'
                && data_get($payload, 'brand.colors.primary') === '#123456'
                && data_get($payload, 'audience.reach') === Onboarding::SCOPE_REGIONAL
                && data_get($payload, 'inspiration.selected_domains') === ['example.com']
                && data_get($payload, 'materials.asset_ids') === ['asset-menu'];
        });

        $user->refresh();
        $onboarding = $user->onboardingState()->fresh();

        $this->assertTrue($user->onboarded);
        $this->assertSame('01JONBOARDING', $onboarding->generation_remote_id);
        $this->assertSame('queued', $onboarding->generation_status);
        $this->assertNotNull($onboarding->generation_started_at);
    }

    public function test_final_onboarding_submission_waits_for_a_completed_remote_asset(): void
    {
        Http::fake();
        $user = User::factory()->create(['onboarded' => false]);
        ContentAsset::create([
            'user_id' => $user->id,
            'title' => 'Menu',
            'type' => 'menu',
            'disk' => 'local',
            'path' => 'business-assets/menu.pdf',
            'original_filename' => 'menu.pdf',
            'ingestion_status' => ContentAsset::STATUS_PENDING,
            'remote_id' => null,
            'remote_status' => 'failed',
        ]);

        $this->actingAs($user)
            ->from(route('keystone.admin.onboarding.show'))
            ->post(route('keystone.admin.onboarding.complete'))
            ->assertRedirect(route('keystone.admin.onboarding.show'))
            ->assertSessionHasErrors('onboarding');

        Http::assertNothingSent();
        $this->assertFalse($user->fresh()->onboarded);
    }

    public function test_onboarding_page_does_not_wait_for_remote_asset_processing_status(): void
    {
        config([
            'app.url' => 'https://northstar.example',
            'services.keystone.url' => 'https://kirbycreative.co/api',
            'services.keystone.token' => 'site-token',
        ]);
        Http::preventStrayRequests();
        $user = User::factory()->create(['onboarded' => false]);
        $asset = ContentAsset::create([
            'user_id' => $user->id,
            'title' => 'Menu',
            'type' => 'menu',
            'disk' => 'local',
            'path' => 'business-assets/menu.pdf',
            'original_filename' => 'menu.pdf',
            'ingestion_status' => ContentAsset::STATUS_PENDING,
            'remote_id' => 'asset-menu',
            'remote_status' => 'queued',
        ]);

        $this->actingAs($user)
            ->get(route('keystone.admin.onboarding.show'))
            ->assertOk();

        $asset->refresh();
        Http::assertNothingSent();
        $this->assertSame('queued', $asset->remote_status);
        $this->assertSame(ContentAsset::STATUS_PENDING, $asset->ingestion_status);
    }

    public function test_content_stays_locked_until_the_page_tree_is_approved(): void
    {
        $user = User::factory()->create(['onboarded' => true]);
        $onboarding = $user->onboardingState();
        $onboarding->update([
            'generation_remote_id' => '01JONBOARDING',
            'generation_status' => 'processing',
            'generation_stage' => 'page_tree_review',
        ]);

        $this->actingAs($user)
            ->get(route('keystone.admin.content.index'))
            ->assertRedirect(route('keystone.admin.dashboard'))
            ->assertSessionHasErrors('build');

        $onboarding->update(['generation_stage' => 'content_ready']);

        $this->actingAs($user)
            ->get(route('keystone.admin.content.index'))
            ->assertOk();
    }

    public function test_admin_can_upload_a_private_content_asset(): void
    {
        Storage::fake('local');
        config(['keystone.client_assets.disk' => 'local']);

        $user = User::factory()->create();
        $file = UploadedFile::fake()->create('summer-menu.pdf', 128, 'application/pdf');

        $this->actingAs($user)
            ->post(route('keystone.admin.content.store'), [
                'title' => 'Summer Menu',
                'type' => 'menu',
                'notes' => 'Use this for menu sections and seasonal copy.',
                'asset' => $file,
            ])
            ->assertRedirect(route('keystone.admin.content.index'));

        $asset = ContentAsset::firstOrFail();

        $this->assertSame($user->id, $asset->user_id);
        $this->assertSame('Summer Menu', $asset->title);
        $this->assertSame('menu', $asset->type);
        $this->assertSame(ContentAsset::STATUS_PENDING, $asset->ingestion_status);
        Storage::disk('local')->assertExists($asset->path);

        $this->actingAs($user)
            ->get(route('keystone.admin.content.download', $asset))
            ->assertOk();
    }

    public function test_admin_cannot_upload_a_legacy_binary_word_document(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['onboarded' => true]);

        $this->actingAs($user)
            ->from(route('keystone.admin.content.index'))
            ->post(route('keystone.admin.content.store'), [
                'title' => 'Legacy document',
                'type' => 'document',
                'asset' => UploadedFile::fake()->create('legacy.doc', 10, 'application/msword'),
            ])
            ->assertRedirect(route('keystone.admin.content.index'))
            ->assertSessionHasErrors('asset');

        $this->assertDatabaseCount('content_assets', 0);
    }

    public function test_admin_can_review_uploads_and_generate_page_suggestions(): void
    {
        config([
            'services.keystone.url' => 'https://kirbycreative.co/api',
            'services.keystone.token' => 'client-token',
            'app.url' => 'http://client.kirbycreative.local',
        ]);
        Http::fake([
            '*/api/site-layouts' => Http::response(['site_layout' => ['id' => 'layout-1', 'status' => 'queued']], 202),
            '*/api/site-layouts/layout-1' => Http::response(['site_layout' => [
                'id' => 'layout-1',
                'status' => 'completed',
                'pages' => [
                    ['title' => 'Home', 'slug' => '/', 'goal' => 'Primary entry point.', 'sections' => [['type' => 'hero']]],
                    ['title' => 'Menu', 'slug' => '/menu', 'goal' => 'Present the menu.', 'sections' => [['type' => 'menu']]],
                    ['title' => 'Offers', 'slug' => '/offers', 'goal' => 'Present current offers.', 'sections' => [['type' => 'offers']]],
                ],
            ]]),
        ]);

        $user = User::factory()->create();
        $menu = ContentAsset::create([
            'user_id' => $user->id,
            'title' => 'Summer Menu',
            'type' => 'menu',
            'notes' => 'Use this for menu sections.',
            'disk' => 'local',
            'path' => 'business-assets/menu.pdf',
            'original_filename' => 'menu.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1200,
            'ingestion_status' => ContentAsset::STATUS_PENDING,
            'remote_id' => 'asset-menu',
            'remote_status' => 'completed',
        ]);
        $promotion = ContentAsset::create([
            'user_id' => $user->id,
            'title' => 'Holiday Ad',
            'type' => 'promotion',
            'notes' => 'Use this for seasonal offers.',
            'disk' => 'local',
            'path' => 'business-assets/holiday-ad.pdf',
            'original_filename' => 'holiday-ad.pdf',
            'mime_type' => 'application/pdf',
            'size' => 900,
            'ingestion_status' => ContentAsset::STATUS_PENDING,
            'remote_id' => 'asset-promotion',
            'remote_status' => 'completed',
        ]);

        $user->onboardingState()->update([
            'generation_remote_id' => 'submission-1',
            'generation_stage' => 'content_ready',
        ]);

        $this->actingAs($user)
            ->get(route('keystone.admin.content.review'))
            ->assertOk()
            ->assertSee('Choose the source material for page suggestions.');

        $this->actingAs($user)
            ->post(route('keystone.admin.page-suggestions.generate'), [
                'reviewed' => '1',
                'asset_ids' => [$menu->id, $promotion->id],
            ])
            ->assertRedirect(route('keystone.admin.page-suggestions.index'));

        $this->assertDatabaseHas('onboardings', ['user_id' => $user->id, 'site_layout_remote_id' => 'layout-1']);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://kirbycreative.co/api/site-layouts'
            && $request->hasHeader('Idempotency-Key')
            && $request['asset_ids'] === ['asset-menu', 'asset-promotion']
            && $request['base_submission_id'] === 'submission-1');

        $this->actingAs($user)
            ->get(route('keystone.admin.page-suggestions.index'))
            ->assertOk()
            ->assertSee('Suggested site tree')
            ->assertSee('Menu')
            ->assertSee('Offers');

        $this->assertDatabaseHas('page_suggestions', ['user_id' => $user->id, 'title' => 'Home', 'slug' => '/']);
        $this->assertDatabaseHas('page_suggestions', [
            'user_id' => $user->id,
            'title' => 'Menu',
            'slug' => 'menu',
        ]);
        $this->assertDatabaseHas('page_suggestions', [
            'user_id' => $user->id,
            'title' => 'Offers',
            'slug' => 'offers',
        ]);

    }

    public function test_generator_requires_a_reviewed_asset_selection(): void
    {
        $user = User::factory()->create();

        ContentAsset::create([
            'user_id' => $user->id,
            'title' => 'Brand Guide',
            'type' => 'brand',
            'disk' => 'local',
            'path' => 'business-assets/brand.pdf',
            'original_filename' => 'brand.pdf',
            'mime_type' => 'application/pdf',
            'size' => 900,
            'ingestion_status' => ContentAsset::STATUS_PENDING,
        ]);

        $this->actingAs($user)
            ->from(route('keystone.admin.content.review'))
            ->post(route('keystone.admin.page-suggestions.generate'), [
                'reviewed' => '1',
            ])
            ->assertRedirect(route('keystone.admin.content.review'))
            ->assertSessionHasErrors('asset_ids');
    }

    public function test_admin_can_approve_a_page_suggestion(): void
    {
        $user = User::factory()->create();
        $suggestion = PageSuggestion::create([
            'user_id' => $user->id,
            'title' => 'Menu',
            'slug' => 'menu',
            'summary' => 'Suggested menu page.',
            'rationale' => 'Menu assets were uploaded.',
            'source_asset_ids' => [],
            'suggested_copy' => ['sections' => ['Featured items']],
            'status' => PageSuggestion::STATUS_SUGGESTED,
            'sort_order' => 10,
        ]);

        $this->actingAs($user)
            ->patch(route('keystone.admin.page-suggestions.status', $suggestion), [
                'status' => PageSuggestion::STATUS_APPROVED,
            ])
            ->assertRedirect(route('keystone.admin.page-suggestions.index'));

        $suggestion->refresh();

        $this->assertSame(PageSuggestion::STATUS_APPROVED, $suggestion->status);
        $this->assertNull($suggestion->rejection_feedback);
        $this->assertNotNull($suggestion->reviewed_at);
    }

    public function test_admin_can_deny_a_page_suggestion_with_feedback(): void
    {
        $user = User::factory()->create();
        $suggestion = PageSuggestion::create([
            'user_id' => $user->id,
            'title' => 'Offers',
            'slug' => 'offers',
            'summary' => 'Suggested offers page.',
            'rationale' => 'Promotion assets were uploaded.',
            'source_asset_ids' => [],
            'suggested_copy' => ['sections' => ['Current offer']],
            'status' => PageSuggestion::STATUS_SUGGESTED,
            'sort_order' => 20,
        ]);

        $this->actingAs($user)
            ->patch(route('keystone.admin.page-suggestions.status', $suggestion), [
                'status' => PageSuggestion::STATUS_REJECTED,
                'rejection_feedback' => 'This should focus on catering instead of discounts.',
            ])
            ->assertRedirect(route('keystone.admin.page-suggestions.index'));

        $suggestion->refresh();

        $this->assertSame(PageSuggestion::STATUS_REJECTED, $suggestion->status);
        $this->assertSame('This should focus on catering instead of discounts.', $suggestion->rejection_feedback);
        $this->assertNotNull($suggestion->reviewed_at);
    }

    public function test_denied_page_suggestion_requires_feedback(): void
    {
        $user = User::factory()->create();
        $suggestion = PageSuggestion::create([
            'user_id' => $user->id,
            'title' => 'Gallery',
            'slug' => 'gallery',
            'summary' => 'Suggested gallery page.',
            'rationale' => 'Photo assets were uploaded.',
            'source_asset_ids' => [],
            'suggested_copy' => ['sections' => ['Featured images']],
            'status' => PageSuggestion::STATUS_SUGGESTED,
            'sort_order' => 30,
        ]);

        $this->actingAs($user)
            ->from(route('keystone.admin.page-suggestions.index'))
            ->patch(route('keystone.admin.page-suggestions.status', $suggestion), [
                'status' => PageSuggestion::STATUS_REJECTED,
            ])
            ->assertRedirect(route('keystone.admin.page-suggestions.index'))
            ->assertSessionHasErrors('rejection_feedback');
    }

    private function fakePublishedSite(): void
    {
        config([
            'app.url' => 'https://client.example',
            'services.keystone.url' => 'https://kirbycreative.co/api',
            'services.keystone.token' => 'site-token',
        ]);
        Http::fake(['*/site-schema/published' => Http::response([
            'site_version' => [
                'version' => 1,
                'document' => [
                    'pages' => [[
                        'id' => 'page_home',
                        'path' => '/',
                        'title' => 'Home',
                        'status' => 'enabled',
                        'seo' => ['title' => 'Home'],
                        'sections' => [],
                    ]],
                ],
            ],
        ])]);
    }
}

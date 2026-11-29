<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Keystone\Admin\Models\SectionTemplate;
use Tests\TestCase;

class InPageEditorTest extends TestCase
{
    use RefreshDatabase;

    private function setupEditor(string $role = User::ROLE_EDITOR): void
    {
        config(['services.keystone.url' => 'https://kirbycreative.co/api', 'services.keystone.token' => 'site-token']);
        $this->actingAs(User::factory()->create(['onboarded' => true, 'role' => $role]));
        SectionTemplate::create([
            'key' => 'inline-test', 'name' => 'Inline test', 'section_type' => 'hero',
            'source_type' => 'system', 'blade_view' => 'keystone::sections.animated-brand-hero',
            'schema' => ['fields' => [
                'heading' => ['type' => 'text', 'required' => true, 'maxLength' => 40],
                'body' => ['type' => 'rich_text', 'allowedTags' => ['br'], 'maxLength' => 200],
                'words' => ['type' => 'repeater', 'fields' => ['value' => ['type' => 'text', 'maxLength' => 30]]],
                'actions' => ['type' => 'repeater', 'fields' => ['label' => ['type' => 'text'], 'url' => ['type' => 'link']]],
                'image_alt' => ['type' => 'text', 'maxLength' => 180],
                'callout' => ['type' => 'group', 'fields' => ['heading' => ['type' => 'text']]],
            ]],
            'settings' => [], 'is_active' => true,
        ]);
    }

    private function draft(): array
    {
        return ['site_version' => ['checksum' => str_repeat('a', 64), 'document' => ['pages' => [[
            'id' => 'home', 'slug' => 'home', 'path' => '/', 'title' => 'Home',
            'sections' => [[
                'id' => 'hero', 'template' => 'inline-test', 'name' => 'Hero', 'enabled' => true,
                'settings' => ['id' => 'keep-this'],
                'content' => ['heading' => 'Original', 'body' => 'First<br class="mobile-line-break">second',
                    'words' => ['Possible', 'Growth'], 'actions' => [['label' => 'Go', 'url' => '/go']],
                    'image_alt' => 'Logo', 'callout' => ['heading' => 'Callout']],
            ]],
        ]]]]];
    }

    private function change(string $field, string $value): array
    {
        return ['section_id' => 'hero', 'field' => $field, 'value' => $value];
    }

    private function saveChanges(array $changes, ?string $checksum = null)
    {
        return $this->patchJson(route('keystone.admin.site-structure.inline.update'), [
            'checksum' => $checksum ?? str_repeat('a', 64), 'page_id' => 'home', 'changes' => $changes,
        ]);
    }

    public function test_saves_only_changed_fields_to_the_draft_without_publishing(): void
    {
        $this->setupEditor();
        Http::fake([
            '*/site-schema/draft' => Http::response($this->draft()),
            '*/site-schema/commands' => Http::response(['site_version' => ['checksum' => str_repeat('b', 64)]]),
        ]);
        $this->getJson(route('keystone.admin.site-structure.inline.show', ['page_path' => '/']))
            ->assertOk()->assertJsonPath('page.sections.0.id', 'hero')->assertJsonPath('schemas.inline-test.heading.maxLength', 40);
        $this->saveChanges([
            $this->change('heading', 'Edited'), $this->change('words[1]', 'Progress'),
            $this->change('actions[0].label', 'Start'), $this->change('actions[0].url', '/start'),
            $this->change('image_alt', 'Updated logo'), $this->change('callout.heading', 'Nested edit'),
        ])->assertOk()->assertJsonPath('checksum', str_repeat('b', 64));
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/commands')
            && $request['command'] === 'page.upsert'
            && data_get($request->data(), 'payload.page.sections.0.content.words.1') === 'Progress'
            && data_get($request->data(), 'payload.page.sections.0.content.callout.heading') === 'Nested edit'
            && data_get($request->data(), 'payload.page.sections.0.settings.id') === 'keep-this'
            && data_get($request->data(), 'payload.page.sections.0.content.body') === 'First<br class="mobile-line-break">second');
        Http::assertNotSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/publish'));
    }

    public function test_stale_and_invalid_changes_do_not_write(): void
    {
        $this->setupEditor();
        Http::fake(['*/site-schema/draft' => Http::response($this->draft())]);
        $this->saveChanges([$this->change('heading', 'Edit')], str_repeat('b', 64))->assertStatus(409);
        foreach ([
            $this->change('heading', str_repeat('x', 41)),
            $this->change('missing', 'Unknown'),
            $this->change('words[99]', 'Missing'),
            $this->change('actions[0].url', 'javascript:alert(1)'),
            $this->change('body', '<script>alert(1)</script>'),
        ] as $change) {
            $this->saveChanges([$change])->assertUnprocessable();
        }
        Http::assertNotSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/commands'));
    }

    public function test_rich_text_keeps_allowed_breaks_and_strips_event_attributes(): void
    {
        $this->setupEditor();
        Http::fake([
            '*/site-schema/draft' => Http::response($this->draft()),
            '*/site-schema/commands' => Http::response(['site_version' => ['checksum' => str_repeat('b', 64)]]),
        ]);
        $this->saveChanges([$this->change('body', 'New<br class="mobile-line-break" onclick="alert(1)">line')])
            ->assertOk()->assertJsonPath('page.sections.0.content.body', 'New<br class="mobile-line-break">line');
    }

    public function test_unpublished_count_compares_database_versions_and_reverts_to_zero(): void
    {
        $this->setupEditor(User::ROLE_OWNER);
        $published = $this->draft();
        $draft = $this->draft();
        $draft['site_version']['document']['pages'][0]['sections'][0]['content']['heading'] = 'Changed';
        Http::fake([
            '*/site-schema/draft' => Http::sequence()->push($draft)->push($published),
            '*/site-schema/versions' => Http::response(['site_versions' => [['id' => 'published']]]),
            '*/site-schema/published' => Http::response($published),
        ]);
        $this->getJson(route('keystone.admin.site-structure.inline.status'))->assertOk()
            ->assertJsonPath('unpublished_edits', 1)->assertJsonPath('can_publish', true);
        $this->getJson(route('keystone.admin.site-structure.inline.status'))->assertOk()->assertJsonPath('unpublished_edits', 0);
    }

    public function test_review_shows_real_before_and_after_values_and_publish_form(): void
    {
        $this->setupEditor(User::ROLE_OWNER);
        $published = $this->draft();
        $draft = $this->draft();
        $draft['site_version']['document']['pages'][0]['sections'][0]['content']['heading'] = '<New heading>';
        unset($draft['site_version']['document']['pages'][0]['sections'][0]['content']['image_alt']);
        $draft['site_version']['document']['pages'][0]['sections'][0]['content']['new_note'] = 'New content';
        Http::fake([
            '*/site-schema/draft' => Http::response($draft),
            '*/site-schema/versions' => Http::response(['site_versions' => [['id' => 'published']]]),
            '*/site-schema/published' => Http::response($published),
        ]);
        $this->get(route('keystone.admin.site-structure.inline.review'))->assertOk()
            ->assertSee('3 unpublished field changes')
            ->assertSee('Home (/) / Hero')
            ->assertSee('Original')->assertSee('&lt;New heading&gt;', false)
            ->assertDontSee('<New heading>', false)
            ->assertSee('New content')->assertSee('Added')->assertSee('Removed')->assertSee('Changed')
            ->assertSee('Publish all staged changes')
            ->assertSee('name="checksum" value="'.str_repeat('a', 64).'"', false);
        Http::assertNotSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/publish'));
    }

    public function test_viewers_cannot_load_edit_or_read_the_queue(): void
    {
        $this->setupEditor(User::ROLE_VIEWER);
        Http::fake();
        $this->getJson(route('keystone.admin.site-structure.inline.show', ['page_path' => '/']))->assertForbidden();
        $this->getJson(route('keystone.admin.site-structure.inline.status'))->assertForbidden();
        $this->get(route('keystone.admin.site-structure.inline.review'))->assertForbidden();
        $this->saveChanges([$this->change('heading', 'No')])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_shared_templates_render_section_and_nested_field_bindings(): void
    {
        $html = view('keystone::sections.metrics', [
            'section' => ['id' => 'proof'], 'settings' => [],
            'content' => ['heading' => 'Proof', 'metrics' => [['value' => '10', 'label' => 'Projects']]],
        ])->render();
        $this->assertStringContainsString('data-content-section="proof"', $html);
        $this->assertStringContainsString('data-content-listitem-inner="metrics[0].value"', $html);
        $this->assertStringContainsString('data-content-listitem-inner="metrics[0].label"', $html);
    }
}

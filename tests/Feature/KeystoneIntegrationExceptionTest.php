<?php

namespace Tests\Feature;

use Keystone\Admin\Exceptions\KeystoneIntegrationException;
use Keystone\Admin\Services\KeystoneApiService;
use Tests\TestCase;

class KeystoneIntegrationExceptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(KeystoneApiService::class, new class extends KeystoneApiService
        {
            public function siteSchemaPublished(): array
            {
                throw new KeystoneIntegrationException('The Kirby Creative service is temporarily unavailable.');
            }
        });
    }

    public function test_browser_failures_redirect_to_a_styled_login_notification(): void
    {
        $response = $this->get(route('sitemap'));

        $response
            ->assertRedirect(route('login'))
            ->assertSessionHas('warning', 'The Kirby Creative service is temporarily unavailable.');

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('flash-message warning', false)
            ->assertSee('The Kirby Creative service is temporarily unavailable.');
    }

    public function test_json_failures_return_a_structured_service_unavailable_response(): void
    {
        $this->getJson(route('sitemap'))
            ->assertStatus(503)
            ->assertExactJson([
                'message' => 'The Kirby Creative service is temporarily unavailable.',
            ]);
    }
}

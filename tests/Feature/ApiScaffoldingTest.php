<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiScaffoldingTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_reports_ok(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok');
    }

    public function test_unknown_routes_return_a_json_404_rather_than_an_html_page(): void
    {
        // Sent without an Accept header on purpose: the API must answer in JSON
        // even when a client forgets to ask for it.
        $this->get('/api/does-not-exist')
            ->assertNotFound()
            ->assertHeader('content-type', 'application/json')
            ->assertExactJson(['message' => 'Resource not found.']);
    }

    public function test_a_guest_without_an_accept_header_gets_a_json_401(): void
    {
        // Laravel would otherwise try to redirect the guest to a login route,
        // which does not exist here, and answer 500 instead of 401.
        $this->get('/api/products')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json')
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_wrong_http_verb_returns_405(): void
    {
        $this->postJson('/api/health')
            ->assertStatus(405)
            ->assertJsonPath('message', 'The requested method is not supported for this endpoint.');
    }
}

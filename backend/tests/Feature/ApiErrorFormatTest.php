<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** API errors are JSON, whether or not the client sends an Accept header. */
class ApiErrorFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_without_an_accept_header_gets_401_in_json(): void
    {
        foreach (['/api/servers', '/api/auth/user', '/api/system/version'] as $url) {
            $this->get($url, ['Accept' => ''])
                ->assertUnauthorized()
                ->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => 'Unauthenticated.']);
        }
    }

    public function test_a_guest_asking_for_html_gets_401_in_json(): void
    {
        $this->get('/api/servers', ['Accept' => 'text/html'])
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_invalid_input_without_an_accept_header_gets_422_instead_of_a_redirect(): void
    {
        $this->post('/api/auth/login', [], ['Accept' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }
}

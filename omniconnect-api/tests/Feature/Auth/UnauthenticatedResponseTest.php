<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

class UnauthenticatedResponseTest extends TestCase
{
    public function test_a_request_without_sign_in_gets_401_even_without_asking_for_json(): void
    {
        $response = $this->get('/api/v1/auth/me');

        $response->assertStatus(401)->assertJsonPath('success', false);
    }

    public function test_a_json_request_without_sign_in_gets_401(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
    }
}

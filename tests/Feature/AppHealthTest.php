<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_health_surface_is_removed(): void
    {
        $this->getJson('/app-health')->assertNotFound();
    }

    public function test_removed_app_health_surface_does_not_expose_a_payload(): void
    {
        $response = $this->getJson('/app-health')->assertNotFound();

        $response->assertDontSee('database')->assertDontSee('environment')->assertDontSee('debug');
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake([
            'api.jikan.moe/v4/top/anime*' => Http::response([
                'data' => [],
                'pagination' => ['has_next_page' => false, 'last_visible_page' => 1],
            ], 200),
        ]);

        $response = $this->get('/');

        $response->assertStatus(200);
    }
}

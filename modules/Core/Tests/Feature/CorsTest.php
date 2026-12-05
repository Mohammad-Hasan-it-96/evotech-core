<?php

namespace Modules\Core\Tests\Feature;

use Tests\TestCase;

class CorsTest extends TestCase
{
    public function test_a_production_origin_is_allowed(): void
    {
        $this->withHeaders(['Origin' => 'https://app.evotech-sys.com'])
            ->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.evotech-sys.com');
    }

    public function test_an_unknown_origin_is_not_allowed(): void
    {
        $this->withHeaders(['Origin' => 'https://evil.example'])
            ->getJson('/api/v1/health')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_extra_origins_come_from_the_environment_and_keep_the_production_list(): void
    {
        $_SERVER['CORS_EXTRA_ORIGINS'] = ' http://localhost:3000 , http://127.0.0.1:3000 ,';

        try {
            /** @var array{allowed_origins: list<string>} $config */
            $config = require base_path('config/cors.php');
        } finally {
            unset($_SERVER['CORS_EXTRA_ORIGINS']);
        }

        $this->assertSame([
            'https://evotech-sys.com',
            'https://www.evotech-sys.com',
            'https://app.evotech-sys.com',
            'http://localhost:3000',
            'http://127.0.0.1:3000',
        ], $config['allowed_origins']);
    }
}

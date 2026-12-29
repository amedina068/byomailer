<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientSideRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_makes_no_ssr_request_when_an_old_bundle_exists(): void
    {
        $bundle = tempnam(sys_get_temp_dir(), 'ssr-bundle-');
        config(['inertia.ssr.bundle' => $bundle, 'app.name' => 'Acme Mail']);
        $this->completeInstanceSetup();

        try {
            $response = $this->get('/login');
        } finally {
            unlink($bundle);
        }

        $response->assertOk();
        $response->assertSee('<title data-inertia>Acme Mail</title>', false);
    }
}

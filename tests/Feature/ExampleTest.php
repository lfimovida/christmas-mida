<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The homepage smoke test.
 *
 * The Breeze scaffold shipped this asserting 200, which never matched this
 * application: `GET /` is a redirect by design (routes/web.php:26) — to
 * /pagina-inicial for a signed-in user, to /inicio for a guest. Asserting the
 * redirect keeps the free smoke test (routes load, middleware stack boots,
 * nothing 500s at the front door) instead of deleting it.
 */
class ExampleTest extends TestCase
{
    public function test_the_homepage_redirects_a_guest_to_inicio(): void
    {
        $this->get('/')->assertRedirect('inicio');
    }
}

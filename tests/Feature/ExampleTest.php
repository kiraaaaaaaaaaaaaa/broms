<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Smoke test for the entry URLs: "/" and the login page. No database
 * fixtures are used.
 */
class ExampleTest extends TestCase
{
    /**
     * The home URL sends guests to the sign-in page (routes/web.php "/").
     */
    public function test_the_home_url_redirects_guests_to_sign_in(): void
    {
        $this->get('/')->assertRedirect(route('login'));

        $this->get('/login')->assertOk();
    }
}

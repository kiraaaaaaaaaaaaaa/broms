<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use RuntimeException;

/**
 * Track B5: sign-in page, Google sign-in failures, error pages.
 * Fixtures: ReportTestCase (the user factory's password is "password").
 */
class LoginPageTest extends ReportTestCase
{
    // Logo, Google mark and font are served from this app, not from third-party CDNs.
    public function test_sign_in_page_is_plain_and_self_hosted(): void
    {
        $html = $this->get(route('login'))
            ->assertOk()
            ->assertSee('Sign in')
            ->assertSee('action="' . route('login.store') . '"', false)
            ->assertSee('href="' . route('auth.google') . '"', false)
            ->assertSee(asset('images/mfbm.png'), false)
            ->assertSee(asset('images/google-g.svg'), false)
            ->assertSee(asset('vendor/public-sans/public-sans.css'), false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('aria-pressed="false"', false)
            ->getContent();

        // No letter tile, marketing copy, hotlinked Google mark or inline handlers.
        foreach (['brand-icon', 'Everything in one place', 'One office. One system.', 'INTEGRATED OFFICE MANAGEMENT', 'gstatic.com', 'onclick=', 'fonts.googleapis', 'cdnjs'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, "Found {$needle}");
        }

        $this->assertFileExists(public_path('images/google-g.svg'));
    }

    public function test_failed_sign_in_shows_the_error_next_to_the_email(): void
    {
        $this->from(route('login'))
            ->followingRedirects()
            ->post(route('login.store'), ['email' => $this->staff->email, 'password' => 'wrong-password'])
            ->assertOk()
            ->assertSee('role="alert"', false)
            ->assertSee('The provided credentials do not match our records.')
            ->assertSee('aria-describedby="login-error"', false)
            ->assertSee('value="' . $this->staff->email . '"', false);

        $this->assertGuest();
    }

    public function test_sign_in_still_works_and_deactivated_accounts_are_refused(): void
    {
        $this->post(route('login.store'), ['email' => $this->staff->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->staff);

        auth()->logout();

        $inactive = User::factory()->create(['is_active' => false]);
        $this->post(route('login.store'), ['email' => $inactive->email, 'password' => 'password'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_cancelled_google_sign_in_returns_to_the_sign_in_page(): void
    {
        // Socialite throws on the callback, as it does when the user cancels or the state does not match.
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andThrow(new RuntimeException('invalid state'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_error_pages_link_to_the_dashboard_with_a_back_fallback(): void
    {
        $html = $this->actingAs($this->staff)
            ->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSee('Page not found')
            ->assertSee('href="' . route('dashboard') . '"', false)
            ->assertSee('data-error-back', false)
            ->assertSee(asset('images/mfbm.png'), false)
            ->getContent();

        // The logo URL uses forward slashes, never a Windows-style path.
        $this->assertStringNotContainsString('images\\mfbm', $html);
        $this->assertStringNotContainsString('onclick=', $html);

        // No history: Back falls back to the dashboard.
        $this->assertMatchesRegularExpression('/<a href="' . preg_quote(route('dashboard'), '/') . '" class="btn btn--secondary" data-error-back>/', $html);

        $this->actingAs($this->staff)
            ->get(route('users.index'))
            ->assertForbidden()
            ->assertSee('You do not have access to this page');
    }
}

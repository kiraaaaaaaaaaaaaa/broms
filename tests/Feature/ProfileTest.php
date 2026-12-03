<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * My profile (profile.show / profile.update / profile.password).
 *
 * Fixtures: ReportTestCase. Staff Jamal Usman is in Revenue Operations
 * Sector > Revenue Operations Division > Assessment Section. The user
 * factory's password is "password".
 */
class ProfileTest extends ReportTestCase
{
    /**
     * Also checks that neither the password hash nor the plain password is printed.
     */
    public function test_profile_shows_account_and_organization_details(): void
    {
        $positionId = DB::table('positions')->insertGetId(['title' => 'Revenue Officer I', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->staff->update(['employee_no' => 'BRO-2026-0042', 'phone' => '0917 123 4567', 'position_id' => $positionId]);

        $html = $this->actingAs($this->staff)
            ->get(route('profile.show'))
            ->assertOk()
            ->assertSee('Jamal Usman')
            ->assertSee($this->staff->email)
            ->assertSee('BRO-2026-0042')
            ->assertSee('Staff')
            ->assertSee('<dt>Sector</dt>', false)
            ->assertSee('Revenue Operations Sector')
            ->assertSee('<dt>Division</dt>', false)
            ->assertSee('Revenue Operations Division')
            ->assertSee('<dt>Section</dt>', false)
            ->assertSee('Assessment Section')
            ->assertSee('Revenue Officer I')
            ->assertSee('0917 123 4567')
            ->assertSee('action="' . route('profile.update') . '"', false)
            ->assertSee('action="' . route('profile.password') . '"', false)
            ->getContent();

        $this->assertStringNotContainsString($this->staff->fresh()->getAuthPassword(), $html);
        $this->assertStringNotContainsString('value="password"', $html);
    }

    /**
     * The name is trimmed and a posted email is ignored.
     */
    public function test_profile_update_changes_name_and_phone_only(): void
    {
        $email = $this->staff->email;

        $this->actingAs($this->staff)
            ->patch(route('profile.update'), [
                'name' => '  Jamal A. Usman ',
                'phone' => '+63 917 555 0101',
                'email' => 'changed@example.org',
            ])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHas('success', 'Your profile was updated.');

        $fresh = $this->staff->fresh();
        $this->assertSame('Jamal A. Usman', $fresh->name);
        $this->assertSame('+63 917 555 0101', $fresh->phone);
        $this->assertSame($email, $fresh->email);
    }

    /**
     * An empty phone is saved as null.
     */
    public function test_profile_update_success_flash_is_rendered_once(): void
    {
        $response = $this->actingAs($this->staff)
            ->followingRedirects()
            ->patch(route('profile.update'), ['name' => 'Jamal Usman', 'phone' => ''])
            ->assertOk()
            ->assertSee('Your profile was updated.');

        $this->assertSame(1, substr_count($response->getContent(), 'Your profile was updated.'));
        $this->assertNull($this->staff->fresh()->phone);
    }

    /**
     * An invalid phone is refused too; errors use the "profile" error bag.
     */
    public function test_profile_update_requires_a_name(): void
    {
        $this->actingAs($this->staff)
            ->from(route('profile.show'))
            ->patch(route('profile.update'), ['name' => '', 'phone' => 'call me'])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['name', 'phone'], null, 'profile');

        $this->assertSame('Jamal Usman', $this->staff->fresh()->name);
    }

    public function test_password_change_with_correct_current_password(): void
    {
        $this->actingAs($this->staff)
            ->put(route('profile.password'), [
                'current_password' => 'password',
                'password' => 'new-secret-123',
                'password_confirmation' => 'new-secret-123',
            ])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Your password was changed.');

        $this->assertTrue(Hash::check('new-secret-123', $this->staff->fresh()->password));
        $this->assertAuthenticatedAs($this->staff);
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $before = $this->staff->fresh()->password;

        $this->actingAs($this->staff)
            ->from(route('profile.show'))
            ->put(route('profile.password'), [
                'current_password' => 'not-my-password',
                'password' => 'new-secret-123',
                'password_confirmation' => 'new-secret-123',
            ])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['current_password' => 'The current password is incorrect.'], null, 'password');

        $this->assertSame($before, $this->staff->fresh()->password);

        // The error is shown next to the field.
        $this->actingAs($this->staff)
            ->from(route('profile.show'))
            ->followingRedirects()
            ->put(route('profile.password'), [
                'current_password' => 'still-wrong',
                'password' => 'new-secret-123',
                'password_confirmation' => 'new-secret-123',
            ])
            ->assertOk()
            ->assertSee('id="currentPasswordError"', false)
            ->assertSee('The current password is incorrect.')
            ->assertSee('aria-invalid="true"', false);
    }

    public function test_new_password_must_be_confirmed_and_long_enough(): void
    {
        $this->actingAs($this->staff)
            ->put(route('profile.password'), [
                'current_password' => 'password',
                'password' => 'short',
                'password_confirmation' => 'different',
            ])
            ->assertSessionHasErrors(['password'], null, 'password');

        $this->assertTrue(Hash::check('password', $this->staff->fresh()->password));
    }

    /**
     * Six attempts are allowed; the seventh gets 429 Too Many Requests.
     */
    public function test_password_route_is_throttled(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($this->staff)
                ->put(route('profile.password'), ['current_password' => 'wrong', 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
                ->assertStatus(302);
        }

        $this->actingAs($this->staff)
            ->put(route('profile.password'), ['current_password' => 'wrong', 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
            ->assertStatus(429);
    }

    public function test_guests_cannot_open_the_profile(): void
    {
        $this->get(route('profile.show'))->assertRedirect(route('login'));
        $this->patch(route('profile.update'), ['name' => 'X'])->assertRedirect(route('login'));
    }
}

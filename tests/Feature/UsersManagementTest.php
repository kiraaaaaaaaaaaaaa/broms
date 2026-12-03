<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;

/**
 * Track B5: Users list (users.index). Link contract: ?status= and
 * ?role_id=none. Fixtures: ReportTestCase.
 */
class UsersManagementTest extends ReportTestCase
{
    /**
     * ?role_id=none lists accounts with no role and preselects "No role".
     */
    public function test_role_id_none_lists_only_accounts_without_a_role(): void
    {
        User::factory()->create(['name' => 'Rolando Noroles']);

        $this->actingAs($this->admin)
            ->get(route('users.index', ['role_id' => 'none']))
            ->assertOk()
            ->assertSee('Users without a role')
            ->assertSee('Rolando Noroles')
            ->assertDontSee('Jamal Usman')
            ->assertSee('<option value="none" selected>No role</option>', false);
    }

    /**
     * ?status=inactive lists deactivated accounts; the header links to the
     * active and no-role lists, with no inline scripts or native dialogs.
     */
    public function test_status_filter_and_meta_links(): void
    {
        $this->legalStaff->update(['is_active' => false]);
        User::factory()->create(['name' => 'Rolando Noroles']);

        $html = $this->actingAs($this->admin)
            ->get(route('users.index', ['status' => 'inactive']))
            ->assertOk()
            ->assertSee('Inactive users')
            ->assertSee('Omar Legal')
            ->assertDontSee('Jamal Usman')
            ->assertSee('href="' . route('users.index', ['status' => 'active']) . '"', false)
            ->assertSee('href="' . e(route('users.index', ['role_id' => 'none'])) . '"', false)
            ->assertSee('without a role')
            ->getContent();

        foreach (['onclick=', 'alert(', 'confirm(', '&times;', '+ Add User'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
    }

    /**
     * The add and edit dialogs say Sector/Section, not Office/Organizational Unit.
     */
    public function test_dialog_uses_sector_division_section_wording(): void
    {
        $this->actingAs($this->admin)
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('<dialog id="add-user"', false)
            ->assertSee('<dialog id="edit-user"', false)
            ->assertSee('>Sector<', false)
            ->assertSee('>Section<', false)
            ->assertDontSee('Organizational Unit')
            ->assertDontSee('Select Office');
    }

    /**
     * A duplicate email reopens the edit dialog for the same user with the
     * typed values and the field error, and saves nothing.
     */
    public function test_edit_after_validation_error_reopens_the_edit_dialog_for_that_user(): void
    {
        $payload = [
            '_dialog' => 'edit-user',
            'user_id' => $this->staff->id,
            'name' => 'Jamal U. Usman',
            'email' => $this->supervisor->email, // taken
            'role_ids' => [Role::where('name', 'Staff')->value('id')],
        ];

        $html = $this->actingAs($this->admin)
            ->from(route('users.index'))
            ->followingRedirects()
            ->put(route('users.update', $this->staff), $payload)
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<dialog id="edit-user"[^>]*data-open-on-load/', $html);
        $this->assertDoesNotMatchRegularExpression('/<dialog id="add-user"[^>]*data-open-on-load/', $html);
        $this->assertStringContainsString('action="' . route('users.update', $this->staff) . '"', $html);
        $this->assertStringContainsString('name="user_id" value="' . $this->staff->id . '"', $html);
        $this->assertStringContainsString('value="Jamal U. Usman"', $html);
        $this->assertStringContainsString('id="edit-user-field-email-error"', $html);
        $this->assertSame('Jamal Usman', $this->staff->fresh()->name);
    }

    /**
     * Deactivating asks for confirmation; the signed-in admin gets no deactivate action for their own account.
     */
    public function test_status_change_uses_the_two_step_confirm_and_never_for_yourself(): void
    {
        $this->actingAs($this->admin)
            ->get(route('users.index'))
            ->assertSee('data-confirm-title="Deactivate Jamal Usman?"', false)
            ->assertDontSee('Deactivate Aida Admin?');

        $this->actingAs($this->admin)
            ->from(route('users.index'))
            ->patch(route('users.toggle-status', $this->staff))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success', 'Jamal Usman deactivated. They can no longer sign in.');

        $this->assertFalse($this->staff->fresh()->is_active);
    }
}

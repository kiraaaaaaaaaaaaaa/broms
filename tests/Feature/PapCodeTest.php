<?php

namespace Tests\Feature;

use App\Models\Pap;
use App\Models\Permission;
use App\Models\Role;
use App\Services\IdGenerator;
use Illuminate\Support\Facades\DB;

/**
 * PAP codes are assigned by BROMS on save (IdGenerator, "pap"). Only
 * administrators (Roles::ADMIN or system.manage) may type or change one.
 *
 * Fixtures: ReportTestCase (divisionHead in ROD, admin, PAP-T-001/002).
 */
class PapCodeTest extends ReportTestCase
{
    /**
     * Valid paps.store/paps.update input for a new ROD PAP (no pap_code), with
     * a unique name; $overrides replaces or adds fields.
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'fiscal_year_id' => $this->ids['fy'],
            'division_id' => $this->ids['rod'],
            'fund_source_id' => $this->ids['fund'],
            'program_id' => $this->ids['program'],
            'output_category_id' => $this->ids['output'],
            'name' => 'Real Property Tax Drive '.uniqid(),
            'status_id' => DB::table('pap_statuses')->where('name', 'Ongoing')->value('id'),
            'start_date' => '2026-01-15',
            'end_date' => '2026-12-31',
        ], $overrides);
    }

    /**
     * Posts a new PAP as $user from the PAP list and returns the response.
     */
    private function store($user, array $overrides = [])
    {
        return $this->actingAs($user)->from(route('paps.index'))->post(route('paps.store'), $this->payload($overrides));
    }

    /**
     * Current year, as used in generated codes (PAP-{YYYY}-{SEQ}).
     */
    private function year(): string
    {
        return now()->format('Y');
    }

    /**
     * A typed code and the override flag are ignored for a Division Head.
     */
    public function test_non_admin_gets_the_generated_code_even_when_sending_one(): void
    {
        $this->store($this->divisionHead, ['pap_code' => 'HACKED-1', 'override_pap_code' => '1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $pap = Pap::latest('id')->firstOrFail();
        $this->assertSame("PAP-{$this->year()}-001", $pap->pap_code);
        $this->assertFalse(Pap::where('pap_code', 'HACKED-1')->exists());

        $this->store($this->divisionHead)->assertSessionHasNoErrors();
        $this->assertSame("PAP-{$this->year()}-002", Pap::latest('id')->value('pap_code'));
    }

    public function test_admin_can_override_the_code(): void
    {
        $this->store($this->admin, ['pap_code' => 'PAP-SPECIAL-9', 'override_pap_code' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertSame('PAP-SPECIAL-9', Pap::latest('id')->value('pap_code'));

        // Without ticking the box, a typed code is ignored.
        $this->store($this->admin, ['pap_code' => 'IGNORED-1'])->assertSessionHasNoErrors();
        $this->assertSame("PAP-{$this->year()}-001", Pap::latest('id')->value('pap_code'));
    }

    public function test_system_manage_permission_also_allows_overriding(): void
    {
        $role = Role::where('name', 'Division Head')->firstOrFail();
        $role->permissions()->attach(Permission::where('name', 'system.manage')->value('id'));

        $this->store($this->divisionHead->fresh(), ['pap_code' => 'DH-MANUAL-1', 'override_pap_code' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertSame('DH-MANUAL-1', Pap::latest('id')->value('pap_code'));
    }

    public function test_override_needs_a_unique_code(): void
    {
        $count = Pap::count();

        $this->store($this->admin, ['pap_code' => 'PAP-T-001', 'override_pap_code' => '1'])
            ->assertSessionHasErrors(['pap_code' => 'Another PAP already uses this code. Enter a different one.']);

        $this->store($this->admin, ['pap_code' => '', 'override_pap_code' => '1'])
            ->assertSessionHasErrors('pap_code');

        $this->assertSame($count, Pap::count());
    }

    public function test_the_sequence_skips_manually_used_codes(): void
    {
        $year = $this->year();

        $this->store($this->admin, ['pap_code' => "PAP-{$year}-002", 'override_pap_code' => '1'])->assertSessionHasNoErrors();

        // A manual code does not move the counter...
        $this->store($this->divisionHead)->assertSessionHasNoErrors();
        $this->assertSame("PAP-{$year}-001", Pap::latest('id')->value('pap_code'));

        // ...but it is never handed out again.
        $this->store($this->divisionHead)->assertSessionHasNoErrors();
        $this->assertSame("PAP-{$year}-003", Pap::latest('id')->value('pap_code'));
    }

    public function test_only_admins_can_change_the_code_when_editing(): void
    {
        $edit = fn ($user, array $overrides) => $this->actingAs($user)->put(route('paps.update', $this->papRod), $this->payload([
            'name' => $this->papRod->name,
        ] + $overrides));

        $edit($this->divisionHead, ['pap_code' => 'CHANGED-BY-HEAD'])->assertSessionHasNoErrors();
        $this->assertSame('PAP-T-001', $this->papRod->fresh()->pap_code);

        $edit($this->admin, ['pap_code' => 'PAP-T-002'])->assertSessionHasErrors('pap_code');
        $this->assertSame('PAP-T-001', $this->papRod->fresh()->pap_code);

        $edit($this->admin, ['pap_code' => 'PAP-T-100'])->assertSessionHasNoErrors();
        $this->assertSame('PAP-T-100', $this->papRod->fresh()->pap_code);
    }

    public function test_forms_show_the_automatic_code_and_the_admin_override(): void
    {
        $next = "PAP-{$this->year()}-001";

        $head = $this->actingAs($this->divisionHead)->get(route('paps.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Assigned automatically when you save', $head);
        $this->assertStringContainsString('(next: <span class="pm-mono">'.$next.'</span>)', $head);
        $this->assertStringNotContainsString('name="pap_code"', $head);
        $this->assertStringNotContainsString('Override automatic code', $head);

        $admin = $this->actingAs($this->admin)->get(route('paps.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Assigned automatically when you save', $admin);
        $this->assertStringContainsString('name="override_pap_code"', $admin);
        $this->assertStringContainsString('name="pap_code"', $admin);

        $headEdit = $this->actingAs($this->divisionHead)->get(route('paps.edit', $this->papRod))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="pap_code"', $headEdit);
        $this->assertStringContainsString('Only an administrator can change it.', $headEdit);

        $this->actingAs($this->admin)->get(route('paps.edit', $this->papRod))
            ->assertOk()
            ->assertSee('name="pap_code"', false)
            ->assertSee('value="PAP-T-001"', false);
    }

    /**
     * A format using {DIV} cannot be previewed before the division is chosen.
     */
    public function test_next_code_hint_is_hidden_when_the_format_depends_on_the_form_choices(): void
    {
        IdGenerator::save(IdGenerator::PAP, 'PAP', '{PREFIX}-{DIV}-{YYYY}-{SEQ:3}', IdGenerator::RESET_YEARLY);

        $head = $this->actingAs($this->divisionHead)->get(route('paps.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Assigned automatically when you save', $head);
        $this->assertStringNotContainsString('(next: ', $head);
        $this->assertStringContainsString('built from the division and fiscal year you choose', $head);
    }
}

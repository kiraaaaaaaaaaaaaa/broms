<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\SystemSetting;
use App\Models\Task;
use App\Models\TaskType;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use App\Services\IdGenerator;
use App\Services\SystemModeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Settings > System settings > Numbering (App\Services\IdGenerator).
 *
 * Fixtures: ReportTestCase (three tasks created without a stored number,
 * PAP-T-001 / PAP-T-002).
 */
class IdFormatTest extends ReportTestCase
{
    /**
     * Runs the migration that adds tasks.task_code and backfills it with
     * each task's printed number (the test database already has the column;
     * the migration's up() is re-run for its backfill).
     */
    private function runTaskCodeMigration(): void
    {
        (include database_path('migrations/2026_11_20_000110_add_task_code_to_tasks_table.php'))->up();
    }

    /**
     * A "Memorandum" task type whose one-step workflow sends tasks to the
     * Supervisor, so tasks.store accepts a task of this type.
     */
    private function taskType(): TaskType
    {
        $template = WorkflowTemplate::create([
            'name' => 'Supervisor review',
            'module' => 'tasks',
            'process_type' => 'task',
            'is_active' => true,
        ]);

        WorkflowStep::create([
            'workflow_template_id' => $template->id,
            'step_order' => 1,
            'step_name' => 'Supervisor review',
            'assignment_type' => 'user',
            'assignment_id' => $this->supervisor->id,
            'completion_rule' => 'all',
            'is_required' => true,
        ]);

        return TaskType::create([
            'title' => 'Memorandum',
            'workflow_template_id' => $template->id,
            'is_active' => true,
        ]);
    }

    /**
     * Creates a High-priority task under PAP-T-001 as the staff user through
     * tasks.store (which issues the control number) and returns it.
     */
    private function createTask(): Task
    {
        $type = $this->taskType();

        $this->actingAs($this->staff)->post(route('tasks.store'), [
            'pap_id' => $this->papRod->id,
            'task_type_id' => $type->id,
            'priority' => 'High',
            'assigned_users' => [$this->staff->id],
            'primary_assignee_id' => $this->staff->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Task::latest('id')->firstOrFail();
    }

    /**
     * Posts the Numbering form for $entity as the admin, coming from the
     * Numbering tab, and returns the response.
     */
    private function saveFormat(string $entity, array $input)
    {
        return $this->actingAs($this->admin)
            ->from(route('system.index', ['tab' => 'numbering']))
            ->post(route('system.numbering.update', $entity), $input + ['entity' => $entity]);
    }

    /* ------------------------------------------------------------------
     | Defaults
     * ------------------------------------------------------------------ */

    public function test_defaults_reproduce_the_current_numbers(): void
    {
        $year = now()->format('Y');
        $month = now()->format('m');

        $this->assertSame('{PREFIX}-{YYYY}-{MM}-{SEQ:4}', IdGenerator::settings(IdGenerator::INCOMING)['template']);
        $this->assertSame("I-{$year}-{$month}-0001", DB::transaction(fn () => Document::nextControlNumber('Incoming')));
        $this->assertSame("O-{$year}-{$month}-0001", DB::transaction(fn () => Document::nextControlNumber('Outgoing')));
        $this->assertSame("D-{$year}-{$month}-0001", DB::transaction(fn () => Document::nextControlNumber('Digital')));
        $this->assertSame("PAP-{$year}-001", IdGenerator::peek(IdGenerator::PAP));

        // Tasks continue after the highest printed number of the year.
        $this->runTaskCodeMigration();
        $highest = (int) Task::withTrashed()->max('id');
        $this->assertSame(sprintf('TSK-%s-%04d', $year, $highest + 1), IdGenerator::peek(IdGenerator::TASK));
    }

    public function test_backfill_stores_the_printed_task_numbers_unchanged(): void
    {
        $printed = Task::withTrashed()->get()->mapWithKeys(fn (Task $task) => [$task->id => $task->controlNumber()])->all();
        $this->assertNotEmpty($printed);

        $this->runTaskCodeMigration();

        foreach ($printed as $id => $code) {
            $this->assertSame($code, DB::table('tasks')->where('id', $id)->value('task_code'));
        }

        $year = (string) now()->year;
        $this->assertSame(max(array_keys($printed)), (int) DB::table('id_sequences')->where('entity', 'task')->where('scope_key', $year)->value('last_number'));
    }

    /* ------------------------------------------------------------------
     | Custom formats
     * ------------------------------------------------------------------ */

    public function test_custom_format_with_preview_applies_to_new_tasks_only_and_search_finds_both(): void
    {
        Carbon::setTestNow('2026-11-18 09:00:00');

        $old = $this->overdueTask->fresh();
        $oldCode = $old->controlNumber();

        $this->actingAs($this->admin)
            ->get(route('system.index', ['tab' => 'numbering']))
            ->assertOk()
            ->assertSee('Changes apply to new records only.')
            ->assertSee('Next number will be:')
            ->assertSee('data-token="{SEQ:4}"', false)
            ->assertSee('js/numbering.js', false);

        $this->saveFormat('task', ['prefix' => 'bro-tsk', 'template' => '{PREFIX}-{YY}{MM}-{SEQ:5}', 'reset' => 'monthly'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('system.index', ['tab' => 'numbering']).'#numbering-task')
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'BRO-TSK-2611-00001'));

        $this->assertSame('BRO-TSK', SystemSetting::get('numbering.task.prefix'));
        $this->assertSame('BRO-TSK-2611-00001', IdGenerator::example(IdGenerator::TASK));

        $this->actingAs($this->admin)
            ->get(route('system.index', ['tab' => 'numbering']))
            ->assertSee('BRO-TSK-2611-00001')
            ->assertSee('Custom format');

        $task = $this->createTask();
        $this->assertSame('BRO-TSK-2611-00001', $task->task_code);
        $this->assertSame('BRO-TSK-2611-00001', $task->controlNumber());

        // The older task keeps the number it always had, now stored.
        $this->assertSame($oldCode, $old->fresh()->task_code);

        // Search: the new format (leading zeros optional) and the old number.
        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'bro-tsk-2611-1']))
            ->assertRedirect(route('tasks.show', $task));

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => $oldCode]))
            ->assertRedirect(route('tasks.show', $old));

        $this->actingAs($this->staff)
            ->get(route('tasks.index', ['search' => 'BRO-TSK-2611-00001']))
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$task->id]);

        Carbon::setTestNow();
    }

    public function test_yearly_and_monthly_reset(): void
    {
        $at = fn (string $date) => DB::transaction(fn () => Document::nextControlNumber('Incoming', Carbon::parse($date)));

        // Yearly (default): the month changes, the counter does not.
        $this->assertSame('I-2026-01-0001', $at('2026-01-15'));
        $this->assertSame('I-2026-02-0002', $at('2026-02-10'));
        $this->assertSame('I-2027-01-0001', $at('2027-01-05'));

        // Monthly: back to 1 each month.
        $this->saveFormat('incoming', ['prefix' => 'IN', 'template' => '{PREFIX}-{YYYY}{MM}-{SEQ:3}', 'reset' => 'monthly'])
            ->assertSessionHasNoErrors();

        $this->assertSame('IN-202603-001', $at('2026-03-01'));
        $this->assertSame('IN-202603-002', $at('2026-03-20'));
        $this->assertSame('IN-202604-001', $at('2026-04-02'));

        // Never: one running number across years.
        $this->saveFormat('incoming', ['prefix' => 'IN', 'template' => '{PREFIX}-{SEQ:6}', 'reset' => 'never'])
            ->assertSessionHasNoErrors();

        $this->assertSame('IN-000001', $at('2026-05-01'));
        $this->assertSame('IN-000002', $at('2029-05-01'));
    }

    public function test_numbers_already_on_file_are_skipped(): void
    {
        $year = now()->format('Y');
        $this->makePap("PAP-{$year}-001", 'Imported one', $this->ids['rod']);
        $this->makePap("PAP-{$year}-002", 'Imported two', $this->ids['rod']);

        $this->assertSame("PAP-{$year}-003", IdGenerator::peek(IdGenerator::PAP));
        $this->assertSame("PAP-{$year}-003", IdGenerator::next(IdGenerator::PAP));
        $this->assertSame("PAP-{$year}-004", IdGenerator::next(IdGenerator::PAP));

        // A division code in the format: the number is still unique across divisions.
        $this->saveFormat('pap', ['prefix' => 'PAP', 'template' => '{PREFIX}-{DIV}-{YYYY}-{SEQ:3}', 'reset' => 'yearly'])
            ->assertSessionHasNoErrors();
        // LD already holds 005 and the counter says 4: ROD's next number must skip to 006.
        $this->makePap("PAP-LD-{$year}-005", 'Legal one', $this->ids['ld']);
        DB::table('id_sequences')->where('entity', 'pap')->update(['last_number' => 4]);

        $this->assertSame("PAP-ROD-{$year}-006", IdGenerator::next(IdGenerator::PAP, ['division' => $this->ids['rod']]));
    }

    public function test_parse_reads_back_any_configured_format(): void
    {
        // Loose input (lower case, no zero padding) is normalised to the full code; impossible dates do not parse.
        $parsed = IdGenerator::parse('tsk-2026-12');
        $this->assertSame('task', $parsed['entity']);
        $this->assertSame(12, $parsed['seq']);
        $this->assertSame('TSK-2026-0012', $parsed['code']);

        $this->assertSame('incoming', IdGenerator::parse('I-2026-11-0003')['entity']);
        $this->assertNull(IdGenerator::parse('I-2026-13-0003'));
        $this->assertNull(IdGenerator::parse('Business tax'));

        $this->saveFormat('pap', ['prefix' => 'PAP', 'template' => '{PREFIX}-{DIV}-{FY}-{SEQ:3}', 'reset' => 'yearly'])
            ->assertSessionHasNoErrors();

        $parsed = IdGenerator::parse('pap-rod-2026-7');
        $this->assertSame('pap', $parsed['entity']);
        $this->assertSame('PAP-ROD-2026-007', $parsed['code']);
        $this->assertSame(['PAP-ROD-2026-7', 'PAP-ROD-2026-007'], IdGenerator::codesFor('pap-rod-2026-7', [IdGenerator::PAP]));
    }

    /* ------------------------------------------------------------------
     | Validation and access
     * ------------------------------------------------------------------ */

    public function test_invalid_formats_are_rejected_in_plain_language(): void
    {
        $cases = [
            [['prefix' => 'TSK', 'template' => '{PREFIX}-{YYYY}', 'reset' => 'yearly'], 'template', 'Add the running number'],
            [['prefix' => 'TSK', 'template' => '{PREFIX} {YYYY}-{SEQ:4}', 'reset' => 'yearly'], 'template', 'no spaces'],
            [['prefix' => 'TSK', 'template' => '{PREFIX}-{WEEK}-{SEQ:4}', 'reset' => 'yearly'], 'template', 'does not know'],
            [['prefix' => 'TSK', 'template' => '{PREFIX}-{SEQ:4}', 'reset' => 'yearly'], 'template', 'needs the year'],
            [['prefix' => 'TSK', 'template' => '{PREFIX}-{YYYY}-{SEQ:4}', 'reset' => 'monthly'], 'template', 'the month'],
            [['prefix' => 'TSK', 'template' => '{PREFIX}-{YYYY}-{SEQ:9}', 'reset' => 'yearly'], 'template', '3 to 6 digits'],
            [['prefix' => 'TSK', 'template' => '{SEQ:4}-{YYYY}-{SEQ:4}', 'reset' => 'yearly'], 'template', 'only once'],
            [['prefix' => '', 'template' => '{PREFIX}-{YYYY}-{SEQ:4}', 'reset' => 'yearly'], 'prefix', 'Enter a prefix'],
            [['prefix' => 'T SK', 'template' => '{PREFIX}-{YYYY}-{SEQ:4}', 'reset' => 'yearly'], 'prefix', 'no spaces'],
            [['prefix' => 'TSK', 'template' => '{PREFIX}-{YYYY}-{SEQ:4}', 'reset' => 'weekly'], 'reset', 'starts again at 1'],
        ];

        foreach ($cases as [$input, $field, $text]) {
            $this->saveFormat('task', $input)
                ->assertRedirect(route('system.index', ['tab' => 'numbering']).'#numbering-task')
                ->assertSessionHasErrorsIn('numbering_task', [$field]);

            $this->assertStringContainsString($text, session('errors')->getBag('numbering_task')->first($field), json_encode($input));
        }

        // Too long for the documents column (20 characters).
        $this->saveFormat('incoming', ['prefix' => 'INCOMING', 'template' => '{PREFIX}-{DIV}-{YYYY}-{MM}-{SEQ:6}', 'reset' => 'yearly'])
            ->assertSessionHasErrorsIn('numbering_incoming', ['template']);

        // Exactly 20 at the set width is still refused: number 10000 needs a fifth digit.
        $this->saveFormat('incoming', ['prefix' => 'INCOMIN', 'template' => '{PREFIX}-{YYYY}-{MM}-{SEQ:4}', 'reset' => 'yearly'])
            ->assertSessionHasErrorsIn('numbering_incoming', ['template']);
        $this->assertStringContainsString('grow by one digit', session('errors')->getBag('numbering_incoming')->first('template'));
        $this->saveFormat('incoming', ['prefix' => 'INCOMI', 'template' => '{PREFIX}-{YYYY}-{MM}-{SEQ:4}', 'reset' => 'yearly'])
            ->assertSessionHasNoErrors();
        // Remove the valid incoming format just saved, so only defaults remain.
        SystemSetting::query()->where('key', 'like', 'numbering.incoming.%')->delete();
        SystemSetting::flush();

        $this->assertNull(SystemSetting::get('numbering.task.template'));
        $this->assertNull(SystemSetting::get('numbering.incoming.template'));
        $this->assertTrue(IdGenerator::isDefault('task'));

        // The page shows the error next to the field, and keeps what was typed in that form only.
        $this->saveFormat('task', ['prefix' => 'TSK', 'template' => '{PREFIX}-{YYYY}', 'reset' => 'yearly']);
        $html = $this->actingAs($this->admin)->get(route('system.index', ['tab' => 'numbering']))->assertOk()->getContent();
        $this->assertStringContainsString('id="numbering-task-template-error"', $html);
        $this->assertStringNotContainsString('id="numbering-pap-template-error"', $html);
        $this->assertStringContainsString('value="{PREFIX}-{YYYY}"', $html);
        $this->assertStringContainsString('value="{PREFIX}-{YYYY}-{SEQ:3}"', $html);
    }

    public function test_a_broken_saved_format_falls_back_to_the_default(): void
    {
        SystemSetting::set('numbering.task.template', '{PREFIX}-{YYYY}');

        $this->assertSame('{PREFIX}-{YYYY}-{SEQ:4}', IdGenerator::settings('task')['template']);
    }

    public function test_only_system_managers_can_change_formats(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('system.index', ['tab' => 'numbering']))
            ->assertForbidden();

        $this->actingAs($this->divisionHead)
            ->post(route('system.numbering.update', 'task'), ['prefix' => 'X', 'template' => '{PREFIX}-{YYYY}-{SEQ:4}', 'reset' => 'yearly'])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->post(route('system.numbering.update', 'activity'), [])
            ->assertNotFound();

        $this->assertTrue(IdGenerator::isDefault('task'));
    }

    /* ------------------------------------------------------------------
     | Production reset and setup wizard
     * ------------------------------------------------------------------ */

    // Switching to production wipes id_sequences (counters) but not system_settings (formats).
    public function test_production_reset_empties_the_counters_but_keeps_the_formats(): void
    {
        $wiped = app(SystemModeService::class)->tablesToWipe();

        $this->assertContains('id_sequences', $wiped);
        $this->assertNotContains('system_settings', $wiped);
    }

    public function test_setup_wizard_shows_the_numbering_step(): void
    {
        // Switch to production mode before opening the setup wizard step.
        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_PRODUCTION);

        $year = now()->format('Y');

        $this->actingAs($this->admin)
            ->get(route('setup.step', 'numbering'))
            ->assertOk()
            ->assertSee('Step 4 of 6')
            ->assertSee('Optional: how control numbers look')
            ->assertSee("PAP-{$year}-001")
            ->assertSee('href="'.route('system.index', ['tab' => 'numbering']).'"', false)
            ->assertSee('Next: Optional extras');
    }

    // Example numbers shown in input placeholders follow the configured task format.
    public function test_placeholders_use_the_configured_format(): void
    {
        $this->saveFormat('task', ['prefix' => 'JOB', 'template' => '{PREFIX}-{YYYY}-{SEQ:4}', 'reset' => 'yearly'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->staff)
            ->get(route('search.index'))
            ->assertOk()
            ->assertSee('JOB-'.now()->format('Y').'-')
            ->assertDontSee('TSK-2026-0012');
    }
}

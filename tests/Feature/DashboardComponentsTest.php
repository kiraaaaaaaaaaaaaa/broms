<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskStatus;
use Tests\TestCase;

/**
 * Shared components: <x-money>, <x-control-no>, <x-page-header>, <x-empty>,
 * <x-record-dialog-script> and <x-dashboard.task-queue>.
 *
 * Components are rendered in isolation with $this->blade(); no database
 * fixtures are used.
 */
class DashboardComponentsTest extends TestCase
{
    public function test_money_formats_pesos_with_two_decimals(): void
    {
        $this->blade('<x-money :amount="$a" />', ['a' => '1250000'])
            ->assertSee('₱1,250,000.00', false)
            ->assertSee('data-amount="1250000.00"', false)
            ->assertDontSee('x-money--negative', false);
    }

    public function test_money_puts_negatives_in_parentheses(): void
    {
        $this->blade('<x-money :amount="-45000.5" />')
            ->assertSee('(</span>₱45,000.50<span aria-hidden="true">)', false)
            ->assertSee('x-money--negative', false)
            ->assertSee('negative', false);
    }

    public function test_money_rounds_tiny_negatives_to_zero_without_parentheses(): void
    {
        $this->blade('<x-money :amount="-0.004" />')
            ->assertSee('₱0.00', false)
            ->assertDontSee('x-money--negative', false);
    }

    // Null or non-numeric amounts render a blank dash; symbol and decimals can be switched off.
    public function test_money_blank_and_symbol_off(): void
    {
        $this->blade('<x-money :amount="null" />')->assertSee('x-money--blank', false)->assertSee('—', false);
        $this->blade('<x-money amount="abc" />')->assertSee('x-money--blank', false);
        $this->blade('<x-money :amount="980" :symbol="false" :decimals="0" />')
            ->assertSee('>980<', false)
            ->assertDontSee('₱', false);
    }

    public function test_control_no_link_and_copy_button(): void
    {
        $view = $this->blade('<x-control-no value="I-2026-11-0003" href="/documents/3" />');

        $view->assertSee('<a href="/documents/3" class="x-control-no__value">I-2026-11-0003</a>', false)
            ->assertSee('data-copy-value="I-2026-11-0003"', false)
            ->assertSee('aria-label="Copy control number I-2026-11-0003"', false)
            ->assertSee('execCommand', false);
    }

    public function test_control_no_without_copy_and_blank(): void
    {
        $this->blade('<x-control-no value="PAP-T-001" :copy="false" label="PAP code" />')
            ->assertSee('<span class="x-control-no__value">PAP-T-001</span>', false)
            ->assertDontSee('x-control-no__copy', false)
            ->assertDontSee('<script', false);

        $this->blade('<x-control-no :value="null" />')
            ->assertSee('x-control-no--blank', false);
    }

    public function test_page_header_breadcrumbs_title_and_actions(): void
    {
        $view = $this->blade(
            '<x-page-header title="I-2026-11-0003" description="Letter on the tax mapping schedule" :breadcrumbs="$crumbs">'
            .'<x-slot:actions><a href="/print">Print routing slip</a></x-slot:actions>'
            .'</x-page-header>',
            ['crumbs' => [
                ['label' => 'Incoming logbook', 'href' => '/documents?classification=Incoming'],
                ['label' => 'I-2026-11-0003', 'href' => '/documents/3'],
            ]]
        );

        $view->assertSee('aria-label="Breadcrumb"', false)
            ->assertSee('<a href="/documents?classification=Incoming">Incoming logbook</a>', false)
            ->assertSee('<span aria-current="page">I-2026-11-0003</span>', false)
            ->assertSee('<h1 class="x-page-header__title">I-2026-11-0003</h1>', false)
            ->assertSee('Letter on the tax mapping schedule')
            ->assertSee('<div class="x-page-header__actions"><a href="/print">Print routing slip</a></div>', false);
    }

    // Breadcrumbs may be given as a label => href map, and :level sets the heading tag.
    public function test_page_header_accepts_label_href_map_and_level(): void
    {
        $this->blade('<x-page-header title="PAP Management" :level="3" :breadcrumbs="[\'Home\' => \'/\', \'PAPs\' => null]" />')
            ->assertSee('<a href="/">Home</a>', false)
            ->assertSee('<h3 class="x-page-header__title">PAP Management</h3>', false)
            ->assertDontSee('x-page-header__actions', false);
    }

    public function test_empty_with_link_action_and_compact(): void
    {
        $this->blade('<x-empty compact title="No budget lines yet" body="Add the allotment by object code." :action="[\'label\' => \'Add budget line\', \'href\' => \'/paps/1\']" />')
            ->assertSee('x-empty--compact', false)
            ->assertSee('<p class="x-empty__title">No budget lines yet</p>', false)
            ->assertSee('Add the allotment by object code.')
            ->assertSee('<a href="/paps/1" class="x-empty__action x-empty__link">Add budget line</a>', false);
    }

    public function test_empty_with_slot_action(): void
    {
        $this->blade('<x-empty title="Nothing overdue"><x-slot:action><button type="button">Refresh</button></x-slot:action></x-empty>')
            ->assertSee('<div class="x-empty__action"><button type="button">Refresh</button></div>', false)
            ->assertDontSee('x-empty__body', false);
    }

    // Rendering the component twice links public/js/record-dialog.js only once, with no inline script.
    public function test_record_dialog_script_loads_the_shared_file_once(): void
    {
        $view = $this->blade('<x-record-dialog-script /><x-record-dialog-script />');

        $this->assertSame(1, substr_count((string) $view, 'js/record-dialog.js?v='));
        $view->assertDontSee('__broRecordDialogBound', false);
        $this->assertFileExists(public_path('js/record-dialog.js'));
        $this->assertStringContainsString('__broRecordDialogBound', file_get_contents(public_path('js/record-dialog.js')));
    }

    public function test_task_queue_empty_state(): void
    {
        $this->blade('<x-dashboard.task-queue :tasks="collect()" empty-title="Nothing overdue" empty="No active task is past its due date." />')
            ->assertSee('<p class="x-empty__title">Nothing overdue</p>', false)
            ->assertSee('No active task is past its due date.')
            ->assertDontSee('dash-queue', false);
    }

    public function test_task_queue_rows_escape_meta_and_respect_linkable(): void
    {
        // An unsaved task with HTML in its title and no PAP or assignee; the meta and side callbacks also return HTML.
        $task = new Task(['title' => 'Draft <b>memo</b>']);
        $task->id = 41;
        $task->setRelation('status', new TaskStatus(['name' => 'For Revision']));
        $task->setRelation('pap', null);
        $task->setRelation('assignee', null);

        $this->blade(
            '<x-dashboard.task-queue :tasks="$tasks" :linkable="false" :show-assignee="true" :meta="fn ($t) => [\'Returned by <i>X</i>\', null]" :side="fn () => [\'Waiting 2 days\']" />',
            ['tasks' => collect([$task])]
        )
            ->assertSee('<div class="dash-queue-item dash-queue-item--static">', false)
            ->assertDontSee('href="'.route('tasks.show', 41).'"', false)
            ->assertSee('Draft &lt;b&gt;memo&lt;/b&gt;', false)
            ->assertSee('<span>Returned by &lt;i&gt;X&lt;/i&gt;</span>', false)
            ->assertSee('<span>Unassigned</span>', false)
            ->assertSee('<span class="dash-queue-age">Waiting 2 days</span>', false)
            ->assertSee('data-status="For Revision"', false);
    }
}

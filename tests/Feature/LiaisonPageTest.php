<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskRouting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Track C2: the liaison (QR) page lists several routing destinations on one
 * page; every element id must be unique so labels, the camera button and
 * the photo preview act on their own card.
 *
 * Fixtures (ReportTestCase): the ROD staff user and PAP-T-001; the ODG
 * office and the Legal Division serve as routing destinations.
 */
class LiaisonPageTest extends ReportTestCase
{
    /**
     * Creates a For Review task under PAP-T-001 with a QR review token and
     * two dispatched routings in the same review order: one to the ODG office
     * (receiver name already filled) and one to the Legal Division.
     *
     * @return array{0: Task, 1: Collection<int, TaskRouting>}
     */
    private function taskWithTwoRoutings(): array
    {
        $task = Task::create([
            'pap_id' => $this->papRod->id,
            'title' => 'Deliver signed MOA on business tax mapping',
            'assigned_to' => $this->staff->id,
            'created_by' => $this->staff->id,
            'status_id' => DB::table('task_statuses')->where('name', 'For Review')->value('id'),
            'priority' => 'Normal',
            'qr_review_token' => bin2hex(random_bytes(16)),
        ]);

        $routings = collect([
            ['office', $this->ids['odg']],
            ['division', $this->ids['ld']],
        ])->map(fn ($destination, $i) => TaskRouting::create([
            'task_id' => $task->id,
            'destination_type' => $destination[0],
            'destination_id' => $destination[1],
            'review_order' => 1,
            'status' => 'Dispatched',
            'dispatched_at' => now(),
            'qr_token' => 'liaison-'.$i.'-'.$task->id,
            'receiving_name' => $i === 0 ? 'Hadji Ali Pendatun' : null,
        ]));

        return [$task, $routings];
    }

    public function test_two_routings_render_with_unique_ids(): void
    {
        [$task, $routings] = $this->taskWithTwoRoutings();

        $html = $this->actingAs($this->staff)
            ->get(route('liaison.task.show', $task->qr_review_token))
            ->assertOk()
            ->assertSee('Office of the Director General')
            ->assertSee('Legal Division')
            ->getContent();

        preg_match_all('/\sid="([^"]+)"/', $html, $matches);
        $ids = $matches[1];

        $this->assertSame(
            [],
            array_values(array_unique(array_diff_assoc($ids, array_unique($ids)))),
            'Duplicate ids on the liaison page.'
        );

        foreach ($routings as $routing) {
            foreach (['receiving_name_', 'photoProof_', 'photoPreview_', 'previewImage_', 'photoName_', 'status_', 'remarks_'] as $prefix) {
                $this->assertContains($prefix.$routing->id, $ids);
            }

            // Each label points at its own card's field.
            $this->assertStringContainsString('for="receiving_name_'.$routing->id.'"', $html);
        }

        // The old page-wide ids are gone.
        foreach (['receiving_name', 'photoProof', 'photoPreview', 'previewImage', 'photoName'] as $oldId) {
            $this->assertNotContains($oldId, $ids);
        }

        // No page-wide getElementById lookups for the photo widgets.
        $this->assertStringNotContainsString("getElementById('photoProof')", $html);

        // The receiver is someone at the destination office, not the liaison:
        // the browser must not autofill the liaison's own saved name.
        $this->assertStringNotContainsString('autocomplete="name"', $html);
    }

    public function test_old_input_is_kept_only_on_the_submitted_card(): void
    {
        [$task, $routings] = $this->taskWithTwoRoutings();
        [$first, $second] = [$routings[0], $routings[1]];

        // Missing receiving name on the second card: validation fails.
        $this->actingAs($this->staff)
            ->from(route('liaison.task.show', $task->qr_review_token))
            ->post(route('liaison.routing.update', [$task->qr_review_token, $second->id]), [
                'routing_id' => $second->id,
                'status' => 'Received',
                'receiving_name' => '',
                'remarks' => 'Left at the LD receiving desk',
            ])
            ->assertSessionHasErrors('receiving_name');

        $html = $this->actingAs($this->staff)
            ->get(route('liaison.task.show', $task->qr_review_token))
            ->getContent();

        // The remark typed on card 2 is not copied into card 1.
        $this->assertSame(1, substr_count($html, 'Left at the LD receiving desk'));
        $this->assertMatchesRegularExpression(
            '/id="remarks_'.$second->id.'"[^>]*>Left at the LD receiving desk</',
            $html
        );
        $this->assertStringContainsString('value="Hadji Ali Pendatun"', $html);
        $this->assertSame('Dispatched', $first->fresh()->status);
    }

    public function test_saving_a_routing_update_asks_first(): void
    {
        [$task, $routings] = $this->taskWithTwoRoutings();

        $html = $this->actingAs($this->staff)
            ->get(route('liaison.task.show', $task->qr_review_token))
            ->assertOk()
            ->getContent();

        // The standalone page loads the confirmation dialog itself.
        $this->assertStringContainsString(asset('js/dialog.js'), $html);
        $this->assertStringContainsString(asset('css/dialog.css'), $html);

        foreach ($routings as $routing) {
            $this->assertMatchesRegularExpression(
                '/<form action="'.preg_quote(route('liaison.routing.update', [$task->qr_review_token, $routing->id]), '/').'"[^>]*data-confirm\s[^>]*data-confirm-button="Save routing update"/s',
                $html
            );
        }
    }

    public function test_page_shows_the_acting_banner_only_while_acting(): void
    {
        [$task] = $this->taskWithTwoRoutings();

        $this->actingAs($this->staff)
            ->get(route('liaison.task.show', $task->qr_review_token))
            ->assertOk()
            ->assertDontSee('You are acting as', false)
            ->assertDontSee('[Acting as]', false)
            ->assertDontSee('name="bro360-acting"', false);

        // The admin starts acting as the staff user.
        $this->actingAs($this->admin)->post(route('impersonate.start'), ['user_id' => $this->staff->id]);

        $this->get(route('liaison.task.show', $task->qr_review_token))
            ->assertOk()
            ->assertSee('<title>[Acting as] External routing | BROMS</title>', false)
            ->assertSee('You are acting as', false)
            ->assertSee('Return to my account')
            ->assertSee('name="bro360-acting"', false)
            ->assertSee('class="standalone-body is-acting"', false);
    }
}

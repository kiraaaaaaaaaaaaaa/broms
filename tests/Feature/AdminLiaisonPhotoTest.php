<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskRouting;
use Illuminate\Support\Facades\DB;

/**
 * Track B5: the liaison page's photo control is reached through its button,
 * not through an invisible file input, and the button carries the label,
 * help and error.
 *
 * Fixtures (ReportTestCase): the ROD staff user and PAP-T-001; the ODG
 * office is used as the routing destination.
 */
class AdminLiaisonPhotoTest extends ReportTestCase
{
    /**
     * Creates a For Review task under PAP-T-001 with a QR review token and
     * one dispatched routing to the ODG office, so the liaison page renders
     * a photo-proof control for that routing.
     *
     * @return array{0: Task, 1: TaskRouting}
     */
    private function routedTask(): array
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

        $routing = TaskRouting::create([
            'task_id' => $task->id,
            'destination_type' => 'office',
            'destination_id' => $this->ids['odg'],
            'review_order' => 1,
            'status' => 'Dispatched',
            'dispatched_at' => now(),
            'qr_token' => 'liaison-photo-' . $task->id,
        ]);

        return [$task, $routing];
    }

    public function test_photo_input_is_out_of_the_tab_order_and_the_button_is_labelled(): void
    {
        [$task, $routing] = $this->routedTask();
        $rid = $routing->id;

        $html = $this->actingAs($this->staff)
            ->get(route('liaison.task.show', $task->qr_review_token))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/id="photoProof_' . $rid . '"[^>]*tabindex="-1"[^>]*aria-hidden="true"/s', $html);
        $this->assertStringContainsString('id="photoProof_' . $rid . '_label">Photo proof</span>', $html);
        $this->assertStringContainsString('aria-labelledby="photoProof_' . $rid . '_label photoTrigger_' . $rid . '"', $html);
        $this->assertStringContainsString('aria-describedby="photoProof_' . $rid . '_help"', $html);
        $this->assertStringContainsString('id="photoProof_' . $rid . '_help"', $html);
        $this->assertStringNotContainsString('for="photoProof_' . $rid . '"', $html);
        $this->assertStringContainsString('Retake photo', $html);
    }
}

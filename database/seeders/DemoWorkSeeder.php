<?php

namespace Database\Seeders;

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sample work data for the demo organization: an active task workflow,
 * task types, PAPs with activities, tasks across every status with
 * reviewer records, and registry documents (no Google Drive files).
 *
 * Requires DemoOrgSeeder, DemoUserSeeder, RoleSeeder, TaskStatusSeeder,
 * PapStatusSeeder and DocumentCategorySeeder. Skips itself when the demo
 * PAPs already exist.
 *
 * Demo data only: runs from SystemModeService::DEMO_SEEDERS ("Load demo
 * data", or `db:seed` when DatabaseSeeder::seedsDemoData() allows it).
 * Rows are written with the query
 * builder, so no model events or notifications fire.
 */
class DemoWorkSeeder extends Seeder
{
    /**
     * Insert the workflow template, task types, PAPs, activities, tasks
     * (with assignments, review rows and activity logs) and registry
     * documents in one transaction. Dates are fixed in 2026, not relative to
     * today.
     */
    public function run(): void
    {
        if (DB::table('paps')->where('pap_code', 'PAP-2026-001')->exists()) {
            $this->command?->info('Demo work data already present; skipping.');

            return;
        }

        $now = now();

        $user = fn (string $email) => DB::table('users')->where('email', $email)->value('id');
        $admin = $user('admin@broms.test');
        $sectorHead = $user('sector.head@broms.test');
        $divisionHead = $user('division.head@broms.test');
        $supervisor = $user('supervisor@broms.test');
        $staff = $user('staff@broms.test');
        $staff2 = $user('staff2@broms.test');
        $reviewer = $user('reviewer@broms.test');

        $roleId = fn (string $name) => DB::table('roles')->where('name', $name)->value('id');
        $divisionId = fn (string $code) => DB::table('divisions')->where('code', $code)->value('id');
        $fundSourceId = fn (string $code) => DB::table('fund_sources')->where('code', $code)->value('id');
        $programId = fn (string $code) => DB::table('programs')->where('code', $code)->value('id');
        $outputId = fn (string $code) => DB::table('output_categories')->where('code', $code)->value('id');
        $papStatusId = fn (string $name) => DB::table('pap_statuses')->where('name', $name)->value('id');
        $taskStatusId = fn (string $name) => DB::table('task_statuses')->where('name', $name)->value('id');
        $fiscalYearId = DB::table('fiscal_years')->where('year', 2026)->value('id');

        DB::transaction(function () use (
            $now, $admin, $sectorHead, $divisionHead, $supervisor, $staff, $staff2, $reviewer,
            $roleId, $divisionId, $fundSourceId, $programId, $outputId, $papStatusId,
            $taskStatusId, $fiscalYearId
        ) {
            /*
             * Workflow template (active, process_type = task)
             * Step 1: Technical Review -> Supervisor role, then Reviewer role
             * Step 2: Division Head Approval -> the division head
             */
            $templateId = DB::table('workflow_templates')->insertGetId([
                'name' => 'Standard Output Review',
                'process_type' => 'task',
                'description' => 'Supervisor and technical review, then division head approval.',
                'version' => 1,
                'is_active' => true,
                'created_by' => $admin,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $reviewStepId = DB::table('workflow_steps')->insertGetId([
                'workflow_template_id' => $templateId,
                'step_order' => 1,
                'step_name' => 'Technical Review',
                'action_type' => 'review',
                'completion_rule' => 'all',
                'due_days' => 3,
                'allow_return' => true,
                'allow_reject' => false,
                'allow_not_applicable' => false,
                'is_required' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $approvalStepId = DB::table('workflow_steps')->insertGetId([
                'workflow_template_id' => $templateId,
                'step_order' => 2,
                'step_name' => 'Division Head Approval',
                'action_type' => 'approval',
                'completion_rule' => 'all',
                'due_days' => 2,
                'allow_return' => true,
                'allow_reject' => true,
                'allow_not_applicable' => false,
                'is_required' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('workflow_template_assignees')->insert([
                [
                    'workflow_template_step_id' => $reviewStepId,
                    'assignment_type' => 'role',
                    'assignment_id' => $roleId('Supervisor'),
                    'review_order' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'workflow_template_step_id' => $reviewStepId,
                    'assignment_type' => 'role',
                    'assignment_id' => $roleId('Reviewer'),
                    'review_order' => 2,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'workflow_template_step_id' => $approvalStepId,
                    'assignment_type' => 'user',
                    'assignment_id' => $divisionHead,
                    'review_order' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);

            // Review groups in global order, as TaskController::store builds them.
            $reviewGroups = [
                1 => [$reviewStepId, $supervisor],
                2 => [$reviewStepId, $reviewer],
                3 => [$approvalStepId, $divisionHead],
            ];

            /*
             * Task types
             */
            $taskTypes = [];
            foreach ([
                'Concept Note' => 'Planning Document',
                'Activity Proposal Form (APF)' => 'Proposal',
                'Memorandum' => 'Correspondence',
                'Post-Activity Report (PAR)' => 'Report',
            ] as $title => $category) {
                $taskTypes[$title] = DB::table('task_types')->insertGetId([
                    'title' => $title,
                    'description' => null,
                    'category' => $category,
                    'workflow_template_id' => $templateId,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            /*
             * PAPs and activities
             */
            $paps = [
                'PAP-2026-001' => [
                    'name' => 'Regional Tax Information and Education Campaign',
                    'description' => 'Information drives on regional taxes for businesses and local government units.',
                    'division' => 'ROD', 'fund' => 'GAAB', 'program' => 'RGP', 'output' => 'RGP-02',
                    'status' => 'Ongoing', 'focal' => $supervisor,
                    'start' => '2026-02-01', 'end' => '2026-12-15',
                    'activities' => [
                        ['Tax Caravan in Cotabato City', 'Cotabato City', '2026-03-10', '2026-03-12', 1, 'Completed'],
                        ['Tax Caravan in Lanao del Sur', 'Marawi City', '2026-11-24', '2026-11-26', 4, 'Planned'],
                    ],
                ],
                'PAP-2026-002' => [
                    'name' => 'Business Tax Mapping and Assessment',
                    'description' => 'Field mapping of business establishments to update the regional taxpayer registry.',
                    'division' => 'ROD', 'fund' => 'GAAB', 'program' => 'RGP', 'output' => 'RGP-01',
                    'status' => 'Ongoing', 'focal' => $supervisor,
                    'start' => '2026-04-01', 'end' => '2026-12-31',
                    'activities' => [
                        ['Business Tax Mapping Pilot - Maguindanao del Norte', 'Datu Odin Sinsuat', '2026-06-15', '2026-07-15', 2, 'Completed'],
                        ['Business Tax Mapping - Basilan', 'Isabela City', '2026-10-05', '2026-12-04', 4, 'Ongoing'],
                    ],
                ],
                'PAP-2026-003' => [
                    'name' => 'Review of the Bangsamoro Revenue Code Implementing Rules',
                    'description' => 'Drafting and consultation on implementing rules and regulations.',
                    'division' => 'LD', 'fund' => 'GAAB', 'program' => 'STO', 'output' => 'STO-02',
                    'status' => 'Approved', 'focal' => $divisionHead,
                    'start' => '2026-05-01', 'end' => '2026-12-31',
                    'activities' => [
                        ['Stakeholder Consultation on Draft IRR', 'Cotabato City', '2026-11-18', '2026-11-19', 4, 'Ongoing'],
                    ],
                ],
                'PAP-2026-004' => [
                    'name' => 'Strategic Planning and Performance Review',
                    'description' => 'Annual planning workshop and mid-year performance review.',
                    'division' => 'PMD', 'fund' => 'BG', 'program' => 'STO', 'output' => 'STO-01',
                    'status' => 'Approved', 'focal' => $reviewer,
                    'start' => '2026-01-15', 'end' => '2026-12-20',
                    'activities' => [
                        ['Mid-Year Performance Review', 'Cotabato City', '2026-07-20', '2026-07-21', 3, 'Completed'],
                        ['2027 Strategic Planning Workshop', 'Davao City', '2026-12-08', '2026-12-11', 4, 'Planned'],
                    ],
                ],
                'PAP-2026-005' => [
                    'name' => 'Human Resource Capability Building',
                    'description' => 'Training on records management, customer service and revenue administration.',
                    'division' => 'AFD', 'fund' => 'SDF', 'program' => 'GAS', 'output' => 'GAS-01',
                    'status' => 'Draft', 'focal' => $sectorHead,
                    'start' => '2026-09-01', 'end' => '2026-12-31',
                    'activities' => [
                        ['Records Management Training', 'Cotabato City', '2026-10-14', '2026-10-16', 4, 'Deferred'],
                    ],
                ],
            ];

            $papIds = [];
            $activityIds = [];

            foreach ($paps as $code => $pap) {
                $papId = DB::table('paps')->insertGetId([
                    'fiscal_year_id' => $fiscalYearId,
                    'division_id' => $divisionId($pap['division']),
                    'fund_source_id' => $fundSourceId($pap['fund']),
                    'program_id' => $programId($pap['program']),
                    'output_category_id' => $outputId($pap['output']),
                    'focal_user_id' => $pap['focal'],
                    'pap_code' => $code,
                    'name' => $pap['name'],
                    'description' => $pap['description'],
                    'status_id' => $papStatusId($pap['status']),
                    'start_date' => $pap['start'],
                    'end_date' => $pap['end'],
                    'created_by' => $admin,
                    'updated_by' => $admin,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $papIds[$code] = $papId;

                foreach ($pap['activities'] as [$title, $location, $start, $end, $quarter, $status]) {
                    $activityIds[$title] = DB::table('pap_activities')->insertGetId([
                        'pap_id' => $papId,
                        'title' => $title,
                        'description' => null,
                        'location' => $location,
                        'start_date' => $start,
                        'end_date' => $end,
                        'quarter' => $quarter,
                        'status' => $status,
                        'focal_user_id' => $pap['focal'],
                        'created_by' => $admin,
                        'updated_by' => $admin,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            /*
             * Tasks. Review state per group: P = Pending, R = Received,
             * C = Completed, X = Returned.
             */
            $tasks = [
                ['Concept Note: Regional Tax Information Campaign 2026', 'PAP-2026-001', 'Tax Caravan in Cotabato City', 'Concept Note',
                    $staff, 'Completed', 'Normal', '2026-02-02', '2026-02-20', ['C', 'C', 'C']],
                ['APF: Tax Caravan in Lanao del Sur', 'PAP-2026-001', 'Tax Caravan in Lanao del Sur', 'Activity Proposal Form (APF)',
                    $staff, 'For Review', 'High', '2026-11-03', '2026-11-14', ['C', 'R', 'P']],
                ['Memo: Call for Business Tax Mapping Enumerators - Basilan', 'PAP-2026-002', 'Business Tax Mapping - Basilan', 'Memorandum',
                    $staff2, 'In Progress', 'Normal', '2026-11-10', '2026-11-28', ['P', 'P', 'P']],
                ['PAR: Business Tax Mapping Pilot - Maguindanao del Norte', 'PAP-2026-002', 'Business Tax Mapping Pilot - Maguindanao del Norte', 'Post-Activity Report (PAR)',
                    $staff2, 'For Revision', 'High', '2026-07-16', '2026-07-31', ['X', 'P', 'P']],
                ['Memo: Draft IRR Circulated for Comment', 'PAP-2026-003', 'Stakeholder Consultation on Draft IRR', 'Memorandum',
                    $staff, 'For Review', 'Urgent', '2026-11-05', '2026-11-12', ['R', 'P', 'P']],
                ['PAR: Mid-Year Performance Review', 'PAP-2026-004', 'Mid-Year Performance Review', 'Post-Activity Report (PAR)',
                    $staff2, 'Completed', 'Normal', '2026-07-22', '2026-08-05', ['C', 'C', 'C']],
                ['Concept Note: 2027 Strategic Planning Workshop', 'PAP-2026-004', '2027 Strategic Planning Workshop', 'Concept Note',
                    $staff, 'Pending', 'Normal', '2026-11-16', '2026-11-27', ['P', 'P', 'P']],
                ['APF: Records Management Training', 'PAP-2026-005', 'Records Management Training', 'Activity Proposal Form (APF)',
                    $staff2, 'On Hold', 'Low', '2026-09-15', '2026-10-01', ['P', 'P', 'P']],
            ];

            foreach ($tasks as [$title, $papCode, $activity, $type, $assignee, $status, $priority, $start, $due, $reviews]) {
                $created = Carbon::parse($start)->setTime(9, 0);
                $isCompleted = $status === 'Completed';
                $submittedAt = $created->copy()->addDays(3);

                $taskId = DB::table('tasks')->insertGetId([
                    'task_type_id' => $taskTypes[$type],
                    'pap_id' => $papIds[$papCode],
                    'pap_activity_id' => $activityIds[$activity],
                    'title' => $title,
                    'description' => null,
                    'assigned_to' => $assignee,
                    'created_by' => $supervisor,
                    'status_id' => $taskStatusId($status),
                    'priority' => $priority,
                    'start_date' => $start,
                    'due_date' => $due,
                    // Same moment as the "Task Completed" log below.
                    'completed_at' => $isCompleted ? $submittedAt->copy()->addDays(3) : null,
                    'qr_review_token' => bin2hex(random_bytes(32)),
                    'workflow_template_id' => $templateId,
                    'created_at' => $created,
                    'updated_at' => $now,
                ]);

                DB::table('task_assignments')->insert([
                    'task_id' => $taskId,
                    'user_id' => $assignee,
                    'assignment_role' => 'Primary',
                    'assigned_by' => $supervisor,
                    'assigned_at' => $created,
                ]);

                foreach ($reviews as $index => $state) {
                    $order = $index + 1;
                    [$stepId, $reviewerId] = $reviewGroups[$order];
                    $actedAt = $submittedAt->copy()->addDays($order);

                    DB::table('task_reviews')->insert([
                        'task_id' => $taskId,
                        'reviewer_id' => $reviewerId,
                        'workflow_step_id' => $stepId,
                        'review_order' => $order,
                        'status' => match ($state) {
                            'C' => 'Completed',
                            'R' => 'Received',
                            'X' => 'Returned',
                            default => 'Pending',
                        },
                        'remarks' => match ($state) {
                            'C' => 'Reviewed and cleared.',
                            'X' => 'Please attach the attendance sheets and update the financial summary.',
                            default => null,
                        },
                        'received_at' => in_array($state, ['C', 'R', 'X'], true) ? $actedAt : null,
                        'reviewed_at' => in_array($state, ['C', 'X'], true) ? $actedAt : null,
                        'returned_at' => $state === 'X' ? $actedAt : null,
                        'created_at' => $created,
                        'updated_at' => $now,
                    ]);
                }

                $logs = [[
                    'user_id' => $supervisor,
                    'action' => 'Created',
                    'details' => [
                        'workflow_template_id' => $templateId,
                        'workflow_name' => 'Standard Output Review',
                        'workflow_groups_created' => 3,
                        'internal_review_groups_created' => 3,
                        'external_routing_groups_created' => 0,
                    ],
                    'created_at' => $created,
                ]];

                if (in_array($status, ['For Review', 'For Revision', 'Completed'], true)) {
                    $logs[] = [
                        'user_id' => $assignee,
                        'action' => 'Submitted for Review',
                        'details' => ['submitted_at' => $submittedAt->toDateTimeString()],
                        'created_at' => $submittedAt,
                    ];
                }

                // A group's reviewers can act only after the assignee forwards
                // it (TaskController::submitForReview writes this log), so
                // every group that has been received, cleared or returned was
                // forwarded: group 1 on submission, group n when n-1 cleared.
                $assigneeName = DB::table('users')->where('id', $assignee)->value('name');

                foreach ($reviews as $index => $state) {
                    if (! in_array($state, ['C', 'R', 'X'], true)) {
                        continue;
                    }

                    $order = $index + 1;
                    $forwardedAt = $submittedAt->copy()->addDays($order - 1);

                    $logs[] = [
                        'user_id' => $assignee,
                        'action' => 'Workflow Group Forwarded',
                        'details' => [
                            'review_order' => $order,
                            'forwarded_by' => $assigneeName,
                            'remarks' => $order === 1 ? 'Submitted for first review.' : 'Forwarded after the previous review cleared.',
                            'internal_reviewers' => [$reviewGroups[$order][1]],
                            'external_routings' => [],
                            'forwarded_at' => $forwardedAt->toDateTimeString(),
                        ],
                        'created_at' => $forwardedAt,
                    ];
                }

                if ($status === 'For Revision') {
                    $logs[] = [
                        'user_id' => $supervisor,
                        'action' => 'Document Returned for Revision',
                        'details' => ['review_order' => 1, 'new_status' => 'Returned'],
                        'created_at' => $submittedAt->copy()->addDay(),
                    ];
                }

                if ($isCompleted) {
                    $logs[] = [
                        'user_id' => $divisionHead,
                        'action' => 'Task Completed',
                        'details' => ['message' => 'All internal reviews and external routings have been completed.'],
                        'created_at' => $submittedAt->copy()->addDays(3),
                    ];
                }

                foreach ($logs as $log) {
                    DB::table('task_activity_logs')->insert([
                        'task_id' => $taskId,
                        'user_id' => $log['user_id'],
                        'action' => $log['action'],
                        'details' => json_encode($log['details']),
                        'created_at' => $log['created_at'],
                    ]);
                }
            }

            /*
             * Registry documents (no Drive files attached).
             */
            $categoryId = fn (string $name) => DB::table('document_categories')->where('name', $name)->value('id');

            $documents = [
                ['Incoming', 'I001', 'MFBM-2026-0412', 'Request for Revenue Collection Report, Third Quarter 2026', 'Letter', '2026-10-06', '2026-10-08', 'System', $staff],
                ['Incoming', 'I002', 'LGU-COT-2026-118', 'Invitation to the Cotabato City Business Permit Coordination Meeting', 'Letter', '2026-11-02', '2026-11-04', 'Office', $staff2],
                ['Outgoing', 'O001', 'BRO-MEMO-2026-077', 'Schedule of the Tax Caravan in Lanao del Sur', 'Memorandum', '2026-11-05', null, 'System', $supervisor],
                ['Outgoing', 'O002', 'BRO-OO-2026-031', 'Designation of Business Tax Mapping Team Leaders', 'Office Order', '2026-09-28', null, 'Division', $divisionHead],
                ['Digital', 'D001', 'BRO-PAR-2026-014', 'Post-Activity Report: Mid-Year Performance Review', 'Post-Activity Report', '2026-08-05', null, 'System', $reviewer],
            ];

            foreach ($documents as [$classification, $code, $number, $subject, $category, $date, $received, $visibility, $uploader]) {
                $loggedAt = Carbon::parse($received ?? $date)->setTime(10, 0);

                // Owner / holder = the uploader's unit, so the scoped logbook shows these
                // to the uploader's section, division and sector (not only to admins).
                $ownership = Schema::hasColumn('documents', 'owner_office_id') && ($uploaderUser = User::find($uploader))
                    ? Document::ownershipFor($uploaderUser) + ['tracking_status' => Document::STATUS_RECEIVED, 'status_changed_at' => $loggedAt]
                    : [];

                DB::table('documents')->insert($ownership + [
                    'category_id' => $categoryId($category),
                    'classification' => $classification,
                    'document_code' => $code,
                    'document_number' => $number,
                    'subject' => $subject,
                    'title' => $subject,
                    'description' => 'Demo record; no scanned copy attached.',
                    'original_name' => null,
                    'file_path' => null,
                    'mime_type' => null,
                    'file_size' => null,
                    'uploaded_by' => $uploader,
                    'visibility' => $visibility,
                    'document_date' => $date,
                    'date_received' => $received,
                    'created_at' => $loggedAt,
                    'updated_at' => $now,
                ]);
            }
        });
    }
}

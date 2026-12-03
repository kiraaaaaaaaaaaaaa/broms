<?php

namespace App\Services;

use App\Models\Division;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\Pap;
use App\Models\Task;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who may see which PAPs and tasks, for PAP Management and Reports.
 *
 * Levels (a user with several roles gets the broadest):
 *   all       Super / System Administrator: everything.
 *   sector    Sector Head: PAPs whose division belongs to the user's office (sector).
 *   division  Division Head: PAPs of the user's division.
 *   section   Supervisor with a section: PAPs where a member of the section is
 *             the focal person or holds a task (primary or co-assignee).
 *             Tasks: primary or co-assignee is a section member.
 *             Same rule as WorkflowProgressService::sectionScope.
 *             A Supervisor without a section falls back to "division".
 *   own       Everyone else: PAPs and tasks they created, are focal person
 *             of, are assigned to, or review.
 *
 * General tasks (tasks.kind = general, no PAP) belong to no PAP, so the
 * sector and section levels never include them; the division level
 * includes them for a Division Head when the task's creator is in that
 * division. Everyone keeps the "own" rule through the task lists
 * (WorkflowProgressService::openableTasks).
 *
 * A level with no anchor (e.g. a Sector Head with no office) sees nothing,
 * never everything.
 *
 * Used by PapController, TaskController, ActivityController,
 * DocumentController, CalendarController, SearchController,
 * LookupController, ReportController / ReportService, DashboardMetrics,
 * WorkflowProgressService, PapActivityPolicy and PapActivity. It only
 * narrows rows; permissions (paps.view, paps.update, ...) are checked by the
 * callers. Levels and section members are cached on the instance (it is not
 * bound as a singleton, so each resolved instance starts fresh).
 */
class PapScope
{
    public const ADMIN_ROLES = Roles::ADMIN;

    /** @var array<int, string> */
    private array $levels = [];

    /** @var array<int, array<int>> */
    private array $sectionMembers = [];

    /**
     * The user's scope level: all, sector, division, section or own. Match
     * order picks the broadest level when the user has several roles.
     */
    public function level(User $user): string
    {
        return $this->levels[$user->id] ??= match (true) {
            $user->hasAnyRoleName(self::ADMIN_ROLES) => 'all',
            $user->hasAnyRoleName(['Sector Head']) => 'sector',
            $user->hasAnyRoleName(['Division Head']) => 'division',
            $user->hasAnyRoleName(['Supervisor']) => $user->organizational_unit_id ? 'section' : 'division',
            default => 'own',
        };
    }

    /** True when the user sees everything (Super / System Administrator). */
    public function isAdmin(User $user): bool
    {
        return $this->level($user) === 'all';
    }

    /** Plain description of the user's scope, for report headers. */
    public function describe(User $user): string
    {
        $user->loadMissing(['office', 'division', 'organizationalUnit']);

        return match ($this->level($user)) {
            'all' => 'All sectors and divisions',
            'sector' => ($user->office?->name ?? 'No sector assigned').' (sector)',
            'division' => ($user->division?->name ?? 'No division assigned').' (division)',
            'section' => ($user->organizationalUnit?->name ?? 'Section').' (section)',
            default => 'Own PAPs and tasks',
        };
    }

    /* ------------------------------------------------------------------
     | PAPs
     * ------------------------------------------------------------------ */

    /** A new PAP query limited to what the user may see. */
    public function paps(User $user): Builder
    {
        return $this->applyToPaps(Pap::query(), $user);
    }

    /**
     * Limit a PAP query (Pap model; columns qualified with the query's own
     * table) to the user's level, as described on the class.
     */
    public function applyToPaps(Builder $query, User $user): Builder
    {
        $table = $query->getModel()->getTable();

        switch ($this->level($user)) {
            case 'all':
                return $query;

            case 'sector':
                if (! $user->office_id) {
                    return $query->whereRaw('1 = 0');
                }

                return $query->whereHas('division', fn (Builder $q) => $q->where('office_id', $user->office_id));

            case 'division':
                if (! $user->division_id) {
                    return $query->whereRaw('1 = 0');
                }

                return $query->where($table.'.division_id', $user->division_id);

            case 'section':
                return $this->papsForMembers($query, $this->sectionMemberIds((int) $user->organizational_unit_id));

            default:
                $userId = (int) $user->id;

                return $query->where(function (Builder $q) use ($userId, $table) {
                    $q->where($table.'.focal_user_id', $userId)
                        ->orWhere($table.'.created_by', $userId)
                        ->orWhereHas('tasks', function (Builder $task) use ($userId) {
                            $task->where('assigned_to', $userId)
                                ->orWhere('created_by', $userId)
                                ->orWhereHas('assignments', fn (Builder $a) => $a->where('user_id', $userId))
                                ->orWhereHas('reviews', fn (Builder $r) => $r->where('reviewer_id', $userId));
                        });
                });
        }
    }

    /** PAPs where one of the users is focal person or holds a task. */
    public function papsForMembers(Builder $query, array $memberIds): Builder
    {
        // An empty section must match nothing; [0] keeps whereIn() valid.
        $memberIds = $memberIds ?: [0];
        $table = $query->getModel()->getTable();

        return $query->where(function (Builder $q) use ($memberIds, $table) {
            $q->whereIn($table.'.focal_user_id', $memberIds)
                ->orWhereHas('tasks', function (Builder $task) use ($memberIds) {
                    $task->whereIn('assigned_to', $memberIds)
                        ->orWhereHas('assignments', fn (Builder $a) => $a->whereIn('user_id', $memberIds));
                });
        });
    }

    /** Whether the PAP falls inside the user's scope (one exists() query). */
    public function canView(User $user, Pap $pap): bool
    {
        return $this->paps($user)->whereKey($pap->getKey())->exists();
    }

    /**
     * Whether the user may edit or delete the PAP, budget lines included.
     * The paps.update / paps.delete permission is checked separately; this
     * is the organisational half: admins anywhere, Sector Heads in their
     * sector, everyone else only in their own division.
     */
    public function canManage(User $user, Pap $pap): bool
    {
        return match ($this->level($user)) {
            'all' => true,
            'sector' => $user->office_id
                && (int) Division::whereKey($pap->division_id)->value('office_id') === (int) $user->office_id,
            default => $user->division_id && (int) $pap->division_id === (int) $user->division_id,
        };
    }

    /* ------------------------------------------------------------------
     | Tasks
     * ------------------------------------------------------------------ */

    /**
     * Limit a Task query to the user's level. Columns are qualified with
     * "tasks.", so the query must be on the tasks table.
     */
    public function applyToTasks(Builder $query, User $user): Builder
    {
        switch ($this->level($user)) {
            case 'all':
                return $query;

            case 'sector':
                if (! $user->office_id) {
                    return $query->whereRaw('1 = 0');
                }

                return $query->whereHas('pap.division', fn (Builder $q) => $q->where('office_id', $user->office_id));

            case 'division':
                if (! $user->division_id) {
                    return $query->whereRaw('1 = 0');
                }

                // General tasks (no PAP) count for the Division Head of the
                // creator's division (WorkflowProgressService::canOpenTask).
                $divisionHead = $user->hasAnyRoleName([Roles::DIVISION_HEAD]);

                return $query->where(function (Builder $q) use ($user, $divisionHead) {
                    $q->whereHas('pap', fn (Builder $p) => $p->where('division_id', $user->division_id));

                    if ($divisionHead) {
                        $q->orWhere(fn (Builder $general) => $general
                            ->whereNull('tasks.pap_id')
                            ->whereHas('creator', fn (Builder $c) => $c->where('division_id', $user->division_id)));
                    }
                });

            case 'section':
                // General tasks are not section work: only the people on
                // them see them (the "own" rule, added by callers).
                return $this->tasksForMembers($query->whereNotNull('tasks.pap_id'), $this->sectionMemberIds((int) $user->organizational_unit_id));

            default:
                $userId = (int) $user->id;

                return $query->where(function (Builder $q) use ($userId) {
                    $q->where('tasks.assigned_to', $userId)
                        ->orWhere('tasks.created_by', $userId)
                        ->orWhereHas('assignments', fn (Builder $a) => $a->where('user_id', $userId))
                        ->orWhereHas('reviews', fn (Builder $r) => $r->where('reviewer_id', $userId));
                });
        }
    }

    /** Tasks whose primary or co-assignee is one of the users. */
    public function tasksForMembers(Builder $query, array $memberIds): Builder
    {
        // An empty section must match nothing; [0] keeps whereIn() valid.
        $memberIds = $memberIds ?: [0];

        return $query->where(function (Builder $q) use ($memberIds) {
            $q->whereIn('tasks.assigned_to', $memberIds)
                ->orWhereHas('assignments', fn (Builder $a) => $a->whereIn('user_id', $memberIds));
        });
    }

    /**
     * Ids of the users in a section (organizational unit), cached per unit.
     *
     * @return array<int>
     */
    public function sectionMemberIds(int $unitId): array
    {
        return $this->sectionMembers[$unitId] ??= User::where('organizational_unit_id', $unitId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /* ------------------------------------------------------------------
     | Filter options limited to the user's scope
     * ------------------------------------------------------------------ */

    /**
     * Sectors (offices) for filter dropdowns: all for admins, the user's own
     * office for a Sector Head, otherwise the office of the user's division
     * (or the user's own office when the division has none).
     *
     * @return Collection<int, Office>
     */
    public function offices(User $user): Collection
    {
        $query = Office::query()->orderBy('name');

        return match ($this->level($user)) {
            'all' => $query->get(),
            'sector' => $query->whereKey($user->office_id ?: 0)->get(),
            default => $query->whereKey(
                Division::whereKey($user->division_id ?: 0)->value('office_id') ?: ($user->office_id ?: 0)
            )->get(),
        };
    }

    /**
     * Divisions for filter dropdowns: all for admins, the divisions of the
     * user's office for a Sector Head, otherwise only the user's division.
     *
     * @return Collection<int, Division>
     */
    public function divisions(User $user): Collection
    {
        $query = Division::query()->orderBy('name');

        return match ($this->level($user)) {
            'all' => $query->get(),
            'sector' => $query->where('office_id', $user->office_id ?: 0)->get(),
            default => $query->whereKey($user->division_id ?: 0)->get(),
        };
    }

    /**
     * Sections for filter dropdowns: the user's own section at section level,
     * none at own level, otherwise every section in divisions().
     *
     * @return Collection<int, OrganizationalUnit>
     */
    public function sections(User $user): Collection
    {
        if ($this->level($user) === 'section') {
            return OrganizationalUnit::whereKey($user->organizational_unit_id)->get();
        }

        if ($this->level($user) === 'own') {
            return collect();
        }

        return OrganizationalUnit::query()
            ->whereIn('division_id', $this->divisions($user)->pluck('id')->all() ?: [0])
            ->orderBy('name')
            ->get();
    }
}

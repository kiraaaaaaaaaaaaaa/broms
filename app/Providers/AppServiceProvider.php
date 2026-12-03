<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Impersonation;
use App\Support\Roles;
use App\View\Composers\ShellComposer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * Application-wide bootstrapping for BROMS: authorization gates, the
 * shared view composers, the pagination view and date display macros.
 *
 * Authorization rules set here:
 *   - Gate::before lets Super / System Administrators (Roles::ADMIN) pass
 *     every ability, policies included, except the "Act as" abilities.
 *   - Every name in PERMISSION_GATES becomes a gate that checks the
 *     permission of the same name (used by `can:` route middleware and
 *
 *     @can in views).
 *   - google-drive.manage and the impersonation gates are defined
 *     separately.
 *
 * Model policies (App\Policies) are discovered by Laravel's naming
 * convention; PersonalTodoPolicy is called directly by MyWorkController so
 * the admin bypass does not apply to private to-dos.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Roles that bypass every gate check.
     */
    public const ADMIN_ROLES = Roles::ADMIN;

    /**
     * Permission-backed abilities. Each one resolves to
     * $user->hasPermissionTo($ability). Names must match the
     * permissions seeded in database/seeders.
     */
    protected const PERMISSION_GATES = [
        'user-management.view',
        'user-management.create',
        'user-management.update',
        'user-management.status',

        'role-management.view',
        'role-management.create',
        'role-management.update',
        'role-management.delete',

        'organization-management.view',
        'organization-management.create',
        'organization-management.update',

        // Settings > Task types (docs/PERMISSIONS.md).
        'task-types.view',
        'task-types.create',
        'task-types.update',

        'fiscal-year-management.view',
        'fiscal-year-management.create',
        'fiscal-year-management.update',

        'workflow-templates.view',
        'workflow-templates.create',
        'workflow-templates.update',
        'workflow-templates.delete',
        'workflow-templates.activate',

        'fund-sources.view',
        'fund-sources.create',
        'fund-sources.update',

        'programs.view',
        'programs.create',
        'programs.update',

        'outputs.view',
        'outputs.create',
        'outputs.update',

        'paps.view', 'paps.create', 'paps.update', 'paps.delete',
        'activities.view', 'activities.create', 'activities.update', 'activities.delete',
        'tasks.view', 'tasks.create', 'tasks.update', 'tasks.delete', 'tasks.review',
        'documents.view', 'documents.create', 'documents.update', 'documents.delete',
        'reports.view',
        'audit.view',

        // Settings > System mode and the setup wizard.
        'system.manage',

        // Office calendar entries (Calendar page, Settings > Setup).
        'calendar.manage',
    ];

    /**
     * Register any application services. Nothing is bound here; services
     * are resolved through auto-wiring.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services: date macros, the shared pager
     * view, view composers for the app shell and theme, the admin bypass,
     * the permission gates and the "Act as" gates.
     */
    public function boot(): void
    {
        $this->registerDateDisplayMacros();

        // One pager for every list: {{ $items->links() }} renders it.
        Paginator::defaultView('pagination.pager');

        // App shell data (topbar, user menu, sidebar navigation, My Work tabs).
        View::composer(['layouts.app', 'components.sidebar', 'my-work.partials.tabs'], ShellComposer::class);
        // Light / dark theme on the stand-alone pages (sign-in, errors, setup
        // wizard, liaison page): <html data-theme> + partials/theme-head.
        View::composer(ShellComposer::THEME_ONLY_VIEWS, ShellComposer::class);

        Gate::before(function (User $user, string $ability) {
            // "Act as" has its own rules, administrators included (nobody
            // acts as an administrator); see registerImpersonationGates().
            if (in_array($ability, self::IMPERSONATION_GATES, true)) {
                return null;
            }

            if ($user->hasAnyRoleName(self::ADMIN_ROLES)) {
                return true;
            }

            // null = no opinion: the gate or policy decides as usual.
            return null;
        });

        foreach (self::PERMISSION_GATES as $permission) {
            Gate::define(
                $permission,
                fn (User $user) => $user->hasPermissionTo($permission)
            );
        }

        // Google Drive connection / folder management.
        // Only administrators (handled by Gate::before) or users holding
        // an explicit "google-drive.manage" permission may manage it.
        Gate::define(
            'google-drive.manage',
            fn (User $user) => $user->hasPermissionTo('google-drive.manage')
        );

        $this->registerImpersonationGates();
    }

    /** Abilities Gate::before leaves to their own rules. */
    protected const IMPERSONATION_GATES = ['impersonate', Impersonation::PERMISSION];

    /**
     * "Act as" another user (App\Services\Impersonation):
     *   users.impersonate             may start acting / open Act-as history
     *   impersonate(User $target)     may act as this person
     */
    protected function registerImpersonationGates(): void
    {
        Gate::define(Impersonation::PERMISSION, fn (User $user): bool => Impersonation::canImpersonate($user));

        Gate::define('impersonate', fn (User $user, User $target): bool => Impersonation::canTarget($user, $target));
    }

    /**
     * One display format for dates across the UI (docs/DESIGN-SYSTEM.md):
     *   $date->display()      "3 Nov 2026"
     *   $date->displayTime()  "3 Nov 2026, 2:05 PM"
     * Null-safe in views: {{ $task->due_date?->display() ?? '—' }}
     */
    protected function registerDateDisplayMacros(): void
    {
        foreach ([Carbon::class, \Carbon\Carbon::class, CarbonImmutable::class] as $class) {
            $class::macro('display', function (): string {
                /** @var CarbonInterface $this */
                return $this->format('j M Y');
            });

            $class::macro('displayTime', function (): string {
                /** @var CarbonInterface $this */
                return $this->format('j M Y, g:i A');
            });
        }
    }
}

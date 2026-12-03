<?php

namespace App\Support;

/**
 * The one place role names and their order are written down.
 *
 * Role names are stored in the roles table, so these strings must match
 * the seeded names exactly (database/seeders).
 */
final class Roles
{
    public const SUPER_ADMIN = 'Super Administrator';

    public const SYSTEM_ADMIN = 'System Administrator';

    public const SECTOR_HEAD = 'Sector Head';

    public const DIVISION_HEAD = 'Division Head';

    public const SUPERVISOR = 'Supervisor';

    public const STAFF = 'Staff';

    public const REVIEWER = 'Reviewer';

    /** Roles that pass every gate (AppServiceProvider Gate::before). */
    public const ADMIN = [self::SUPER_ADMIN, self::SYSTEM_ADMIN];

    /** Roles above a section; left out of section and division workload tables. */
    public const HEADS = [self::SUPER_ADMIN, self::SYSTEM_ADMIN, self::SECTOR_HEAD, self::DIVISION_HEAD];

    /** Most senior first. A user's primary role is the first one they hold. */
    public const RANK = [
        self::SUPER_ADMIN,
        self::SYSTEM_ADMIN,
        self::SECTOR_HEAD,
        self::DIVISION_HEAD,
        self::SUPERVISOR,
        self::STAFF,
        self::REVIEWER,
    ];

    /**
     * Dashboard variants returned by User::dashboardVariant(), in the order
     * DashboardController::index picks them.
     */
    public const DASHBOARD_OFFICE = 'office';

    public const DASHBOARD_SECTOR = 'sector';

    public const DASHBOARD_DIVISION = 'division';

    public const DASHBOARD_SUPERVISOR = 'supervisor';

    public const DASHBOARD_REVIEWER = 'reviewer';

    public const DASHBOARD_STAFF = 'staff';

    /** Constants only; never instantiated. */
    private function __construct() {}
}

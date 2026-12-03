<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * One demo account per role. The password comes from DEMO_USER_PASSWORD
 * in .env (config bro360.demo_password). If it is missing, new accounts get
 * a random password that is never shown (they cannot be signed into until a
 * password is reset) and existing accounts keep the password they have, so
 * re-seeding never locks anyone out.
 *
 * Demo data only: runs from SystemModeService::DEMO_SEEDERS after
 * DemoOrgSeeder (needs its offices, divisions, sections and positions).
 */
class DemoUserSeeder extends Seeder
{
    /**
     * The demo accounts, one per role (also listed on the sign-in page in
     * Demo mode, and used by SystemModeService to tell demo records from
     * real ones).
     */
    public const USERS = [
        [
            'email' => 'admin@broms.test',
            'name' => 'BROMS Administrator',
            'employee_no' => 'BRO-DEMO-0001',
            'office' => 'ODG', 'division' => 'PMD',
            'section' => 'Monitoring and Evaluation Section',
            'position' => 'Administrative Officer IV',
            'roles' => ['Super Administrator', 'System Administrator'],
        ],
        [
            'email' => 'sector.head@broms.test',
            'name' => 'Amina Salik',
            'employee_no' => 'BRO-DEMO-0002',
            'office' => 'ROS', 'division' => 'ROD',
            'section' => 'Assessment Section',
            'position' => 'Assistant Director General',
            'roles' => ['Sector Head'],
        ],
        [
            'email' => 'division.head@broms.test',
            'name' => 'Faisal Abas',
            'employee_no' => 'BRO-DEMO-0003',
            'office' => 'ROS', 'division' => 'ROD',
            'section' => 'Assessment Section',
            'position' => 'Chief Administrative Officer',
            'roles' => ['Division Head'],
        ],
        [
            'email' => 'supervisor@broms.test',
            'name' => 'Norhaya Ibrahim',
            'employee_no' => 'BRO-DEMO-0004',
            'office' => 'ROS', 'division' => 'ROD',
            'section' => 'Assessment Section',
            'position' => 'Supervising Revenue Officer',
            'roles' => ['Supervisor'],
        ],
        [
            'email' => 'staff@broms.test',
            'name' => 'Jamal Usman',
            'employee_no' => 'BRO-DEMO-0005',
            'office' => 'ROS', 'division' => 'ROD',
            'section' => 'Assessment Section',
            'position' => 'Revenue Officer II',
            'roles' => ['Staff'],
        ],
        [
            'email' => 'staff2@broms.test',
            'name' => 'Sittie Ali',
            'employee_no' => 'BRO-DEMO-0006',
            'office' => 'ROS', 'division' => 'ROD',
            'section' => 'Collection and Taxpayer Assistance Section',
            'position' => 'Revenue Officer I',
            'roles' => ['Staff'],
        ],
        [
            'email' => 'reviewer@broms.test',
            'name' => 'Omar Hassan',
            'employee_no' => 'BRO-DEMO-0007',
            'office' => 'ODG', 'division' => 'PMD',
            'section' => 'Planning and Programming Section',
            'position' => 'Planning Officer III',
            'roles' => ['Reviewer'],
        ],
    ];

    /**
     * Emails of the demo accounts (sign-in page list in Demo mode, and the
     * demo-record checks in SystemModeService).
     *
     * @return list<string>
     */
    public static function emails(): array
    {
        return array_column(self::USERS, 'email');
    }

    /**
     * Create or update each demo account (linked to its office, division,
     * section and position by code or name) and add its roles. All accounts
     * share one password hash; without a configured password, existing
     * accounts keep theirs.
     */
    public function run(): void
    {
        $configured = config('bro360.demo_password');
        $configured = is_string($configured) && $configured !== '' ? $configured : null;
        $password = Hash::make($configured ?? Str::random(32));

        $office = fn (string $code) => DB::table('offices')->where('code', $code)->value('id');
        $division = fn (string $code) => DB::table('divisions')->where('code', $code)->value('id');
        $section = fn (string $name) => DB::table('organizational_units')->where('name', $name)->value('id');
        $position = fn (string $title) => DB::table('positions')->where('title', $title)->value('id');

        foreach (self::USERS as $user) {
            $values = [
                'name' => $user['name'],
                'employee_no' => $user['employee_no'],
                'password' => $password,
                'email_verified_at' => now(),
                'office_id' => $office($user['office']),
                'division_id' => $division($user['division']),
                'organizational_unit_id' => $section($user['section']),
                'position_id' => $position($user['position']),
                'is_active' => true,
                'updated_at' => now(),
            ];

            $existingId = DB::table('users')->where('email', $user['email'])->value('id');

            if ($existingId) {
                DB::table('users')->where('id', $existingId)->update(
                    $configured === null ? array_diff_key($values, ['password' => true]) : $values
                );
                $userId = $existingId;
            } else {
                $userId = DB::table('users')->insertGetId(
                    ['email' => $user['email'], 'created_at' => now()] + $values
                );
            }

            $roleIds = DB::table('roles')->whereIn('name', $user['roles'])->pluck('id');

            foreach ($roleIds as $roleId) {
                DB::table('role_user')->insertOrIgnore([
                    'role_id' => $roleId,
                    'user_id' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}

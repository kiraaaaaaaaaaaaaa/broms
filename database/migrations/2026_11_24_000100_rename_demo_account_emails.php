<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Data only: the system was renamed from BRO360 to BROMS (BRO Monitoring
 * System), so the seven demo accounts move from "...@bro360.test" to
 * "...@broms.test" (the emails DemoUserSeeder::USERS now uses). Existing
 * demo databases keep the same accounts, passwords, roles and work, and a
 * later "Load demo data" updates them instead of adding a second set. The
 * demo administrator's default name "BRO360 Administrator" becomes "BROMS
 * Administrator" as well, unless someone changed it.
 *
 * Each account is renamed only when the old email exists and the new one is
 * not taken yet; otherwise it is left alone. Real accounts are never touched.
 *
 * Production: an office that kept a demo account when it switched to
 * Production (e.g. admin@bro360.test as its administrator) is renamed too,
 * with the same password; a notice is written to the log for each one.
 *
 * A skipped account (both "<x>@bro360.test" and "<x>@broms.test" exist)
 * needs clean-up by hand: the old row keeps the demo employee number
 * (BRO-DEMO-000N, unique), so "Load demo data" fails until that row is
 * removed or its employee number is cleared.
 */
return new class extends Migration
{
    /** Local part of each demo account's email (before the @). */
    private const ACCOUNTS = [
        'admin',
        'sector.head',
        'division.head',
        'supervisor',
        'staff',
        'staff2',
        'reviewer',
    ];

    private const OLD_DOMAIN = '@bro360.test';

    private const NEW_DOMAIN = '@broms.test';

    private const OLD_ADMIN_NAME = 'BRO360 Administrator';

    private const NEW_ADMIN_NAME = 'BROMS Administrator';

    /**
     * Rename "...@bro360.test" demo accounts to "...@broms.test".
     */
    public function up(): void
    {
        $this->rename(self::OLD_DOMAIN, self::NEW_DOMAIN, self::OLD_ADMIN_NAME, self::NEW_ADMIN_NAME);
    }

    /**
     * Put the "...@bro360.test" emails (and the old administrator name)
     * back, with the same guards.
     */
    public function down(): void
    {
        $this->rename(self::NEW_DOMAIN, self::OLD_DOMAIN, self::NEW_ADMIN_NAME, self::OLD_ADMIN_NAME);
    }

    /**
     * Move each demo account from one email domain to the other when the
     * target email is free, and swap the administrator's default name.
     */
    private function rename(string $from, string $to, string $fromAdminName, string $toAdminName): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $production = Schema::hasTable('system_settings')
            && DB::table('system_settings')->where('key', 'app_mode')->value('value') === 'production';

        foreach (self::ACCOUNTS as $account) {
            $oldEmail = $account.$from;
            $newEmail = $account.$to;

            if (DB::table('users')->where('email', $newEmail)->exists()) {
                continue;
            }

            $values = ['email' => $newEmail];

            if ($account === 'admin') {
                $name = DB::table('users')->where('email', $oldEmail)->value('name');

                if ($name === $fromAdminName) {
                    $values['name'] = $toAdminName;
                }
            }

            $renamed = DB::table('users')->where('email', $oldEmail)->update($values);

            if ($renamed && $production) {
                Log::notice("Demo account {$oldEmail} kept in Production now signs in as {$newEmail} (same password).");
            }
        }
    }
};

<?php

/*
 * BROMS (BRO Monitoring System) settings, mostly read from .env. Read
 * through config() (not env()) so they still work after
 * `php artisan config:cache`. The file keeps its old name (config key
 * "bro360") so existing settings and scripts keep working.
 */
return [

    /*
     * The system's name, in one place. name: the full name, shown where the
     * system is introduced (sign-in page, sidebar, setup wizard, User's
     * Guide, email footer). short: the short form used in page titles and
     * sentences ("Welcome to BROMS"). office: the office that runs it.
     * Read by ShellComposer, the layouts, the sidebar, the sign-in and setup
     * pages, the User's Guide, TourSteps and TaskAssigned. The installable
     * app's name lives in public/manifest.webmanifest (a static file).
     */
    'brand' => [
        'name' => 'BRO Monitoring System',
        'short' => 'BROMS',
        'office' => 'Bangsamoro Revenue Office',
    ],

    /*
     * System version and the unit that builds and maintains BROMS, shown on
     * the sign-in page and in the sidebar footer. Bump BROMS_VERSION in .env
     * on each release.
     */
    'version' => env('BROMS_VERSION', '1.0.0'),
    'developer' => 'BRO-ICD',

    /*
     * Seed the demo organization, accounts and sample work when running
     * `php artisan db:seed`. null (not set) = follow the System mode
     * (Settings > System mode) or, with no mode chosen yet, APP_ENV
     * (local/development/testing seed demo data). Production never seeds
     * demo data, even when this is true. See DatabaseSeeder.
     */
    'seed_demo_data' => env('SEED_DEMO_DATA'),

    /*
     * Password for every demo account (DemoUserSeeder). Without it new
     * demo accounts get a random password nobody knows (existing ones keep
     * theirs) and "Load demo data" is refused. Also read by
     * SystemSettingsController, SystemModeService and SystemModeCommand.
     */
    'demo_password' => env('DEMO_USER_PASSWORD'),

];

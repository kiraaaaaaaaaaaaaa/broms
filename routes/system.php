<?php

use App\Http\Controllers\SetupWizardController;
use App\Http\Controllers\SystemSettingsController;
use App\Services\IdGenerator;
use Illuminate\Support\Facades\Route;

/*
 * Settings > System mode and the first-time setup wizard (permission
 * system.manage). Required from routes/web.php inside the auth group.
 * EnsureSystemReady keeps these open while the setup is unfinished.
 */
// Never while acting as another user (App\Services\Impersonation).
Route::middleware(['can:system.manage', 'not-impersonating'])->group(function () {
    // System settings page (Mode and Numbering tabs).
    Route::get('/system', [SystemSettingsController::class, 'index'])
        ->name('system.index');

    // Load the demo data and switch to Demo mode.
    Route::post('/system/demo', [SystemSettingsController::class, 'demo'])
        ->middleware('throttle:6,1')
        ->name('system.demo');

    // Switch to Production: empties every table except access control,
    // status lists, Drive and system settings (SystemModeService::KEEP_TABLES),
    // so all work data, the org structure, reference data, every other user
    // account and uploaded files are removed; then opens the setup wizard.
    // Needs RESET plus the current password (and a confirmed backup on a
    // non-SQLite database), so it is throttled like profile.password.
    Route::post('/system/production', [SystemSettingsController::class, 'production'])
        ->middleware('throttle:6,1')
        ->name('system.production');

    // Settings > System settings > Numbering (IdGenerator formats).
    Route::post('/system/numbering/{entity}', [SystemSettingsController::class, 'updateNumbering'])
        ->whereIn('entity', array_keys(IdGenerator::ENTITIES))
        ->middleware('throttle:30,1')
        ->name('system.numbering.update');

    // FIRST-TIME SETUP WIZARD: save sectors, divisions, sections, the fiscal
    // year and optional extras (positions, fund sources, programs), then
    // finish. GET /setup/{step} shows one step of SetupWizardController::STEPS.
    Route::prefix('setup')->name('setup.')->group(function () {
        Route::get('/', [SetupWizardController::class, 'index'])->name('index');
        Route::post('/sectors', [SetupWizardController::class, 'storeSector'])->name('sectors.store');
        Route::post('/divisions', [SetupWizardController::class, 'storeDivision'])->name('divisions.store');
        Route::post('/sections', [SetupWizardController::class, 'storeSection'])->name('sections.store');
        Route::post('/fiscal-year', [SetupWizardController::class, 'storeFiscalYear'])->name('fiscal-year.store');
        Route::patch('/fiscal-year/{fiscalYear}/activate', [SetupWizardController::class, 'activateFiscalYear'])
            ->whereNumber('fiscalYear')
            ->name('fiscal-year.activate');
        Route::post('/extras/{type}', [SetupWizardController::class, 'storeExtra'])
            ->whereIn('type', ['positions', 'fund-sources', 'programs'])
            ->name('extras.store');
        Route::post('/finish', [SetupWizardController::class, 'finish'])->name('finish');

        Route::get('/{step}', [SetupWizardController::class, 'show'])
            ->whereIn('step', array_keys(SetupWizardController::STEPS))
            ->name('step');
    });
});

<?php

// Loaded from routes/web.php inside the auth middleware group.
// Track D: PAP management, budget entries and reports.
// Route-level `can:` checks the permission; PapController also checks the
// organisational scope (PapScope) for the specific PAP.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PapController;
use App\Http\Controllers\ReportController;

// PAP list and create.
Route::get('/pap-management', [PapController::class, 'index'])
    ->middleware('can:paps.view')
    ->name('paps.index');

Route::post('/pap-management', [PapController::class, 'store'])
    ->middleware('can:paps.create')
    ->name('paps.store');

// PAP page, edit form, update and delete (one paps.* permission each).
Route::get('/paps/{pap}', [PapController::class, 'show'])
    ->middleware('can:paps.view')
    ->name('paps.show');

Route::get('/paps/{pap}/edit', [PapController::class, 'edit'])
    ->middleware('can:paps.update')
    ->name('paps.edit');

Route::put('/paps/{pap}', [PapController::class, 'update'])
    ->middleware('can:paps.update')
    ->name('paps.update');

Route::delete('/paps/{pap}', [PapController::class, 'destroy'])
    ->middleware('can:paps.delete')
    ->name('paps.destroy');

// PAP page, Linked documents tab: link / unlink a logbook document.
// paps.view + PapScope + DocumentPolicy::link (checked in PapController).
Route::post('/paps/{pap}/documents', [PapController::class, 'linkDocument'])
    ->middleware(['can:paps.view', 'can:documents.view'])
    ->name('paps.documents.link');

Route::delete('/paps/{pap}/documents/{document}', [PapController::class, 'unlinkDocument'])
    ->middleware(['can:paps.view', 'can:documents.view'])
    ->whereNumber('document')
    ->name('paps.documents.unlink');

// Add a budget line (allotment) or a ledger entry (obligation or
// disbursement against a line) to the PAP (paps.update + PapScope).
Route::post('/paps/{pap}/budget-allocations', [PapController::class, 'storeAllocation'])
    ->middleware('can:paps.update')
    ->name('paps.budget-allocations.store');

Route::post('/paps/{pap}/budget-transactions', [PapController::class, 'storeTransaction'])
    ->middleware('can:paps.update')
    ->name('paps.budget-transactions.store');

// Edit / delete budget lines and ledger entries (paps.update + PapScope).
// PapController checks the line/entry belongs to {pap} and writes
// budget_audit_logs for every change.
Route::put('/paps/{pap}/budget-allocations/{allocation}', [PapController::class, 'updateAllocation'])
    ->middleware('can:paps.update')
    ->whereNumber('allocation')
    ->name('paps.budget-allocations.update');

Route::delete('/paps/{pap}/budget-allocations/{allocation}', [PapController::class, 'destroyAllocation'])
    ->middleware('can:paps.update')
    ->whereNumber('allocation')
    ->name('paps.budget-allocations.destroy');

Route::put('/paps/{pap}/budget-transactions/{transaction}', [PapController::class, 'updateTransaction'])
    ->middleware('can:paps.update')
    ->whereNumber('transaction')
    ->name('paps.budget-transactions.update');

Route::delete('/paps/{pap}/budget-transactions/{transaction}', [PapController::class, 'destroyTransaction'])
    ->middleware('can:paps.update')
    ->whereNumber('transaction')
    ->name('paps.budget-transactions.destroy');

// REPORTS (reports.view): the reports hub and one report by type.
// ?export=csv downloads the report, ?print=1 shows the print version.
Route::get('/reports', [ReportController::class, 'index'])
    ->middleware('can:reports.view')
    ->name('reports.index');

Route::get('/reports/{type}', [ReportController::class, 'generate'])
    ->middleware('can:reports.view')
    ->where('type', 'pap-accomplishment|activity-monitoring|task-completion|overdue-tasks|budget-utilization')
    ->name('reports.generate');

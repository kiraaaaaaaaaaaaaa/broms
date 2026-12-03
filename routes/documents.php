<?php

// Document tracking (logbook) routes: list, register, details, edit,
// routing slip, file versions, linked records and routing actions.
// Loaded from routes/web.php inside the auth middleware group.

use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentRoutingController;
use Illuminate\Support\Facades\Route;

// Document tracking. Every route needs documents.view; per-document access
// (hierarchy visibility, current holder) is checked by DocumentPolicy.
Route::middleware('can:documents.view')->group(function () {

    // Logbook list.
    Route::get('/documents', [DocumentController::class, 'index'])
        ->name('documents.index');

    // Must stay before any /documents/{document} route.
    Route::get('/documents/create', [DocumentController::class, 'create'])
        ->name('documents.create');

    // Register a document (also needs documents.create).
    Route::post('/documents', [DocumentController::class, 'store'])
        ->middleware('can:documents.create')
        ->name('documents.store');

    // Document details page.
    Route::get('/documents/{document}', [DocumentController::class, 'show'])
        ->whereNumber('document')
        ->name('documents.show');

    // Edit details / soft delete. Who: DocumentPolicy::update / ::delete
    // (owning unit). When: Document::editBlocker() / ::deleteBlocker().
    Route::put('/documents/{document}', [DocumentController::class, 'update'])
        ->whereNumber('document')
        ->name('documents.update');

    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])
        ->whereNumber('document')
        ->name('documents.destroy');

    // Printable routing slip, inline file preview and download of one version.
    Route::get('/documents/{document}/slip',[DocumentController::class, 'slip'])
        ->whereNumber('document')
        ->name('documents.slip');

    Route::get('/documents/{document}/preview', [DocumentController::class, 'preview'])
        ->whereNumber('document')
        ->name('documents.preview');

    Route::get('/documents/{document}/versions/{version}/download', [DocumentController::class, 'download'])
        ->whereNumber(['document', 'version'])
        ->name('documents.versions.download');

    // Upload a new file version.
    Route::post('/documents/{document}/versions', [DocumentController::class, 'storeVersion'])
        ->whereNumber('document')
        ->name('documents.versions.store');

    // Link / unlink a related record (task or PAP).
    Route::post('/documents/{document}/links', [DocumentController::class, 'storeLink'])
        ->whereNumber('document')
        ->name('documents.links.store');

    Route::delete('/documents/{document}/links/{link}', [DocumentController::class, 'destroyLink'])
        ->whereNumber(['document', 'link'])
        ->name('documents.links.destroy');

    // Routing actions (DocumentPolicy::act + Document::TRANSITIONS).
    Route::controller(DocumentRoutingController::class)
        ->prefix('/documents/{document}/routing')
        ->whereNumber('document')
        ->name('documents.routing.')
        ->group(function () {
            Route::post('/route', 'route')->name('route');
            Route::post('/receive', 'receive')->name('receive');
            Route::post('/act', 'act')->name('act');
            Route::post('/release', 'release')->name('release');
            Route::post('/file', 'file')->name('file');
            Route::post('/return', 'return')->name('return');
        });
});

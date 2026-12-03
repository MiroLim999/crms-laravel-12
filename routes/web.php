<?php

use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordChangeController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Auth\TwoFactorSetupController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentPageController;
use App\Http\Controllers\DocumentScanController;
use App\Http\Controllers\DocumentTemplateController;
use App\Http\Controllers\DocumentTypeDefinitionController;
use App\Http\Controllers\OcrEngineController;
use App\Http\Controllers\OcrModelController;
use App\Http\Controllers\OcrUploadController;
use App\Http\Controllers\RecordController;
use App\Http\Controllers\RecordReviewController;
use App\Http\Controllers\ScanBatchController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
|
| Sign-in only. CRMS has one account, the Super Admin, made once on the Set up
| CRMS page (open only while no account exists). There is deliberately no
| registration route. A forgotten password is reset with one of the account's
| one-time recovery codes (made in Account Settings), or with
| `php artisan crms:reset-password`.
|
*/

Route::get('setup', [SetupController::class, 'create'])->name('setup');
Route::post('setup', [SetupController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('setup.store');

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');
    Route::get('forgot-password', [PasswordRecoveryController::class, 'create'])->name('password.recover');
    Route::post('forgot-password', [PasswordRecoveryController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('password.recover.store');
    Route::post('forgot-password/new-password', [PasswordRecoveryController::class, 'reset'])
        ->middleware('throttle:20,1')
        ->name('password.recover.reset');

    // Step 2 of signing in: the code from the authenticator app (or a recovery code).
    Route::get('two-factor', [TwoFactorChallengeController::class, 'create'])->name('two-factor.challenge');
    Route::post('two-factor', [TwoFactorChallengeController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('two-factor.challenge.store');
});

Route::post('logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

/*
|--------------------------------------------------------------------------
| Forced password change
|--------------------------------------------------------------------------
|
| Reachable while EnsurePasswordIsChanged blocks everything else.
|
*/

Route::middleware('auth')->group(function () {
    Route::get('password/change', [PasswordChangeController::class, 'edit'])->name('password.change');
    Route::post('password/change', [PasswordChangeController::class, 'update'])->name('password.change.store');

    // Setting up the authenticator app: required, and reachable while
    // EnsureTwoFactorIsEnabled blocks everything else.
    Route::get('two-factor/setup', [TwoFactorSetupController::class, 'create'])->name('two-factor.setup');
    Route::post('two-factor/setup', [TwoFactorSetupController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('two-factor.setup.store');
});

/*
|--------------------------------------------------------------------------
| Application
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    Route::redirect('/', '/dashboard');

    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Your own name, username and password.
    Route::get('settings', [AccountSettingsController::class, 'edit'])->name('settings.edit');
    Route::put('settings/profile', [AccountSettingsController::class, 'updateProfile'])
        ->name('settings.profile.update');
    Route::put('settings/password', [AccountSettingsController::class, 'updatePassword'])
        ->name('settings.password.update');
    // A new set of one-time recovery codes for "Forgot password?".
    Route::post('settings/recovery-codes', [AccountSettingsController::class, 'generateRecoveryCodes'])
        ->name('settings.recovery-codes.generate');
    // A new phone, or a lost one: forget the authenticator and set it up again.
    Route::post('settings/two-factor/reset', [AccountSettingsController::class, 'resetTwoFactor'])
        ->name('settings.two-factor.reset');

    // Digitisation: scanning, Align and Verify.
    Route::group([], function () {
        Route::get('documents/new', [DocumentScanController::class, 'create'])->name('documents.create');
        Route::get('documents/workspace', [DocumentScanController::class, 'workspace'])
            ->name('documents.workspace');
        Route::post('documents', [DocumentScanController::class, 'store'])->name('documents.store');
        // Step 4's Columns → fields choices, kept on the layout as soon as they are made.
        Route::put('documents/field-maps', [DocumentScanController::class, 'saveFieldMaps'])->name('documents.field-maps');
        // Batch File Upload, kept on the server while it is worked on, so it can be
        // resumed after a reload or a crash. Each change carries the batch's
        // version: one from an older copy (another tab) is refused with 409.
        Route::post('documents/batches', [ScanBatchController::class, 'store'])->name('documents.batches.store');
        Route::get('documents/batches/{batch}', [ScanBatchController::class, 'show'])->name('documents.batches.show');
        Route::post('documents/batches/{batch}/claim', [ScanBatchController::class, 'claim'])->name('documents.batches.claim');
        Route::post('documents/batches/{batch}/ping', [ScanBatchController::class, 'ping'])->name('documents.batches.ping');
        Route::post('documents/batches/{batch}/release', [ScanBatchController::class, 'release'])->name('documents.batches.release');
        Route::put('documents/batches/{batch}/pages', [ScanBatchController::class, 'updatePages'])->name('documents.batches.pages');
        Route::put('documents/batches/{batch}/draft', [ScanBatchController::class, 'saveDraft'])->name('documents.batches.draft');
        Route::post('documents/batches/{batch}/done', [ScanBatchController::class, 'done'])->name('documents.batches.done');
        Route::post('documents/batches/{batch}/abandon', [ScanBatchController::class, 'abandon'])->name('documents.batches.abandon');
        Route::get('documents/identify-reference', [DocumentScanController::class, 'identifyReference'])
            ->name('documents.identify-reference');

        // Finishing Align uploads the page and starts line detection in the
        // background; Verify polls for the outlines and readings, shows the crop
        // TrOCR read, and re-reads a line after its outline is redrawn.
        Route::post('documents/pages', [DocumentPageController::class, 'store'])
            ->name('documents.pages.store');
        // Snap to table in Align: fit the markers to the printed table, fast.
        Route::post('documents/pages/snap', [DocumentPageController::class, 'snap'])
            ->name('documents.pages.snap');
        Route::get('documents/pages/{page}', [DocumentPageController::class, 'show'])
            ->name('documents.pages.show');
        Route::get('documents/pages/{page}/image', [DocumentPageController::class, 'image'])
            ->name('documents.pages.image');
        Route::post('documents/pages/{page}/read', [DocumentPageController::class, 'read'])
            ->name('documents.pages.read');
        // Markers moved after Detect: outline this page again from them and read
        // it, reusing the lines Detect already found instead of detecting again.
        Route::put('documents/pages/{page}/geometry', [DocumentPageController::class, 'reoutline'])
            ->name('documents.pages.reoutline');
        // Scan all checks the OCR service is up before sending a batch.
        Route::get('documents/ocr-status', [DocumentPageController::class, 'ocrStatus'])
            ->name('documents.ocr-status');
        Route::post('documents/pages/{page}/cancel', [DocumentPageController::class, 'cancel'])
            ->name('documents.pages.cancel');
        // Batch: a page Smoke test went over joins the queue as it is, with its file.
        Route::post('documents/pages/{page}/queue', [DocumentPageController::class, 'queue'])
            ->name('documents.pages.queue');
        Route::get('documents/pages/{page}/lines/{line}/crop', [DocumentPageController::class, 'crop'])
            ->scopeBindings()
            ->name('documents.pages.lines.crop');
        Route::put('documents/pages/{page}/lines/{line}', [DocumentPageController::class, 'updateLine'])
            ->scopeBindings()
            ->name('documents.pages.lines.update');
        // Draw a line by hand where the detector found none (Align after
        // Detect, or Verify's "Add missed field", which reads it at once).
        Route::post('documents/pages/{page}/lines', [DocumentPageController::class, 'storeLine'])
            ->name('documents.pages.lines.store');
        // Move a ledger line to another person's row or another column.
        Route::patch('documents/pages/{page}/lines/{line}/place', [DocumentPageController::class, 'placeLine'])
            ->scopeBindings()
            ->name('documents.pages.lines.place');
        // Move whole rows of the page to other people at once (Verify: a row of
        // a register's second page that landed on the wrong person).
        Route::patch('documents/pages/{page}/rows', [DocumentPageController::class, 'moveRows'])
            ->name('documents.pages.rows');
        // Remove one line before it is read: a stray mark, a wrongly split
        // word, or one that does not belong. Only while Detect's result stands.
        // It is kept, with its crop, until the page is outlined again, so
        // restore puts it back (Ctrl+Z in the Align step).
        Route::delete('documents/pages/{page}/lines/{line}', [DocumentPageController::class, 'destroyLine'])
            ->scopeBindings()
            ->name('documents.pages.lines.destroy');
        // Verify: delete a field's wrong crop (it must be drawn again), or take that back.
        Route::post('documents/pages/{page}/lines/{line}/redraw', [DocumentPageController::class, 'markRedraw'])
            ->scopeBindings()
            ->name('documents.pages.lines.redraw');
        Route::post('documents/pages/{page}/lines/{line}/restore', [DocumentPageController::class, 'restoreLine'])
            ->scopeBindings()
            ->withTrashed()
            ->name('documents.pages.lines.restore');
    });

    /*
     * Archive. There is no destroy route, and a saved record's values change
     * only in Review & Export below, which logs each old and new value.
     */
    Route::group([], function () {
        Route::get('records', [RecordController::class, 'index'])->name('records.index');
        // The search words are POSTed, then kept in the address only as a sealed code.
        Route::post('records/search', [RecordController::class, 'search'])->name('records.search');
        // One register book as one UTF-8 CSV: the Type and Book filters pick it.
        Route::get('records/books/download', [RecordController::class, 'downloadBook'])
            ->name('records.books.download');
        // Several records' typed tables at once (Download ticked / Download all on Saved Records).
        Route::get('records/export', [RecordController::class, 'export'])->name('records.export');
        Route::get('records/{record}', [RecordController::class, 'show'])->name('records.show');
        Route::get('records/{record}/scan', [RecordController::class, 'scan'])->name('records.scan');
        Route::get('records/{record}/page', [RecordController::class, 'pageImage'])->name('records.page-image');
        Route::get('records/{record}/pages/{pageNo}/page', [RecordController::class, 'extraPageImage'])
            ->whereNumber('pageNo')->name('records.extra-page-image');
        Route::get('records/{record}/pages/{pageNo}/scan', [RecordController::class, 'extraPageScan'])
            ->whereNumber('pageNo')->name('records.extra-page-scan');
    });

    /*
     * Review & Export for a saved record: its people as a table, edited and
     * downloaded as CSV or Excel. Saving writes every old and new value to the
     * audit log (record.edited).
     */
    Route::group([], function () {
        Route::get('records/{record}/review', [RecordReviewController::class, 'edit'])
            ->name('records.review');
        Route::patch('records/{record}/review', [RecordReviewController::class, 'update'])
            ->name('records.review.update');
    });

    /*
     * Audit log - view only. The trail is append-only, so there is no route here
     * that could edit or remove an entry, and none may be added.
     */
    Route::get('audit', [AuditLogController::class, 'index'])
        ->name('audit.index');
    // The one POST under audit: it changes nothing, it only seals the search words.
    Route::post('audit/search', [AuditLogController::class, 'search'])
        ->name('audit.search');

    /*
     * Document template builder. Templates decide which fields a scan captures,
     * so changing one changes what the registry records.
     */
    Route::group([], function () {
        Route::post('templates/document-types', [DocumentTypeDefinitionController::class, 'store'])
            ->name('templates.document-types.store');
        Route::put('templates/document-types/{documentType}', [DocumentTypeDefinitionController::class, 'update'])
            ->name('templates.document-types.update');
        Route::post('templates/document-types/{documentType}/archive', [DocumentTypeDefinitionController::class, 'archive'])
            ->name('templates.document-types.archive');
        Route::post('templates/document-types/{documentType}/restore', [DocumentTypeDefinitionController::class, 'restore'])
            ->name('templates.document-types.restore');
        Route::delete('templates/document-types/{documentType}', [DocumentTypeDefinitionController::class, 'destroy'])
            ->name('templates.document-types.destroy');
        Route::get('templates', [DocumentTemplateController::class, 'index'])->name('templates.index');
        Route::get('templates/create', [DocumentTemplateController::class, 'create'])->name('templates.create');
        // Suggests a ledger grid from the printed rules on a sample page.
        Route::post('templates/detect-grid', [DocumentTemplateController::class, 'detectGrid'])
            ->name('templates.detect-grid');
        // A grid of so many rows and columns inside the table's four clicked corners, bent onto the sample.
        Route::post('templates/grid-from-corners', [DocumentTemplateController::class, 'gridFromCorners'])
            ->name('templates.grid-from-corners');
        Route::post('templates', [DocumentTemplateController::class, 'store'])->name('templates.store');
        Route::get('templates/{template}/edit', [DocumentTemplateController::class, 'edit'])
            ->name('templates.edit');
        Route::get('templates/{template}/sample', [DocumentTemplateController::class, 'sample'])
            ->name('templates.sample');
        Route::delete('templates/{template}/sample', [DocumentTemplateController::class, 'destroySample'])
            ->name('templates.sample.destroy');
        Route::put('templates/{template}', [DocumentTemplateController::class, 'update'])
            ->name('templates.update');
        Route::post('templates/{template}/activate', [DocumentTemplateController::class, 'activate'])
            ->name('templates.activate');
        Route::post('templates/{template}/duplicate', [DocumentTemplateController::class, 'duplicate'])
            ->name('templates.duplicate');
        Route::post('templates/{template}/restore', [DocumentTemplateController::class, 'restore'])
            ->name('templates.restore');
        Route::delete('templates/{template}', [DocumentTemplateController::class, 'destroy'])
            ->name('templates.destroy')
            // A second click, or an old tab, after the layout was erased.
            ->missing(fn () => redirect()->route('templates.index')->with('info', 'That layout was already deleted.'));
    });

    /*
     * OCR workspace, one page.
     *
     * It decides which TrOCR model scans use, manages the models installed
     * on disk, and presents read-only performance evidence. Fine-tuning, evaluation,
     * dataset preparation, and batch prediction are command-line work under ml/ -
     * deliberately not driven from here, and CRMS does not start or stop the service
     * process either.
     *
     * These routes still reach through to a service that can delete ~1.3 GB of
     * weights. The service takes such calls only with the key it shares with
     * CRMS and knows nothing of who is signed in, so that is decided here:
     * these routes stay behind sign-in.
     */
    Route::prefix('ocr')->name('ocr.')->group(function () {
        Route::get('/', [OcrModelController::class, 'index'])->name('index');
        Route::post('rescan', [OcrModelController::class, 'rescan'])->name('rescan');

        // Read-only. The workspace polls it so the page notices the service coming
        // up or going away without a manual refresh.
        Route::get('engine/status', [OcrEngineController::class, 'status'])->name('engine.status');

        // Direct upload control plane. Laravel authorizes and records the action;
        // the multi-gigabyte body travels from the browser straight to FastAPI.
        Route::post('uploads/authorize', [OcrUploadController::class, 'authorizeUpload'])
            ->name('uploads.authorize');
        Route::post('models/register', [OcrUploadController::class, 'register'])
            ->name('register');

        // Models on disk. Not named `ocr.activate`: the tests keep that name on the
        // list of routes that were removed.
        Route::post('models/{key}/activate', [OcrModelController::class, 'activate'])->name('models.activate');
        Route::post('models/{key}/rename', [OcrModelController::class, 'rename'])->name('rename');
        Route::post('models/{key}/color', [OcrModelController::class, 'color'])->name('models.color');
        Route::delete('models/{key}', [OcrModelController::class, 'destroy'])->name('destroy');
    });
});

<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessDocumentPage;
use App\Models\CivilRecord;
use App\Models\DocumentPage;
use App\Models\DocumentTemplate;
use App\Models\OcrSetting;
use App\Models\PageLine;
use App\Services\Lines\GeometryInput;
use App\Services\Lines\LineMarkers;
use App\Services\Lines\LineMarkersException;
use App\Services\Lines\PageLineReader;
use App\Services\Ocr\OcrClient;
use App\Services\Ocr\OcrServiceException;
use App\Services\Ocr\ScanModelChoice;
use App\Support\Limits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pages between the Align step and submission.
 *
 * Finishing Align uploads the aligned page and dispatches ProcessDocumentPage,
 * which outlines every handwritten line and reads each outline with TrOCR. The
 * Verify step polls for the stored result, shows each crop TrOCR read, and lets
 * a reviewer redraw an outline, which re-crops and re-reads that line alone.
 *
 * Every page is visible to its uploader alone: these are unsubmitted civil
 * registry scans.
 */
class DocumentPageController extends Controller
{
    /** The heading of a field added by hand that sits under no column. */
    private const DRAWN_LINE = 'Drawn line';

    public function __construct(
        private readonly LineMarkers $markers,
        private readonly PageLineReader $reader,
        private readonly ScanModelChoice $modelChoice,
    ) {}

    /**
     * Align is finished: store the page and start line detection.
     */
    public function store(Request $request): JsonResponse
    {
        GeometryInput::hydrate($request);

        $validated = $request->validate([
            'document_template_id' => ['required', 'integer', 'exists:document_templates,id'],
            // The rendered page exactly as it was aligned, so outlines and markers
            // share one pixel grid.
            'page' => ['required', 'file', 'mimes:png', 'max:'.\App\Support\Limits::MAX_PAGE_IMAGE_KB],
            'scan' => ['sometimes', 'file', 'mimes:pdf,png,jpg,jpeg,webp,bmp', 'max:'.\App\Support\Limits::MAX_SCAN_KB],
            // Re-align without the file at hand: the original kept for the page this one replaces.
            'scan_from_page' => ['sometimes', 'integer'],
            'batch_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            // Detect: straighten the page and fit the template to it, outline
            // every line, and stop before reading so the user can check first.
            'detect' => ['sometimes', 'boolean'],
            'defer_scan' => ['sometimes', 'boolean'],
            ...GeometryInput::rules(),
        ], [
            'scan.mimes' => 'The scan must be a PDF, PNG, JPG, WEBP or BMP file.',
        ]);

        $geometry = GeometryInput::checked($validated['geometry']);

        $image = $request->file('page');
        if (! $image instanceof UploadedFile || ($size = @getimagesize($image->getRealPath())) === false) {
            throw ValidationException::withMessages(['page' => 'The aligned page could not be read as an image.']);
        }

        // Checked before anything is stored: a page whose original is gone is refused.
        $scanFrom = $request->hasFile('scan') ? null : $this->workspaceScanOf($request, $validated['scan_from_page'] ?? null);

        $template = DocumentTemplate::findOrFail((int) $validated['document_template_id']);
        // A deleted layout is kept only for its records: no new page is read with it.
        if ($template->isArchived()) {
            throw ValidationException::withMessages([
                'document_template_id' => 'That layout was deleted. Choose a published layout and align the page again.',
            ]);
        }

        $page = DocumentPage::create([
            'document_template_id' => $template->getKey(),
            'created_by' => $request->user()->getKey(),
            'status' => DocumentPage::STATUS_QUEUED,
            'image_path' => '',
            'width' => $size[0],
            'height' => $size[1],
            'geometry' => $geometry,
            'ocr_model_key' => $this->modelChoice->resolve(),
        ]);

        $disk = Storage::disk('local');
        $path = $disk->putFileAs($page->directory(), $image, 'page.png');
        $page->forceFill(['image_path' => $path])->save();

        $scan = $request->file('scan');
        $workspaceScanPath = $scan instanceof UploadedFile
            ? $this->storeWorkspaceScan($page, $scan, $validated['batch_key'] ?? null)
            : ($scanFrom !== null ? $this->copyWorkspaceScan($scanFrom, $page, $validated['batch_key'] ?? null) : null);

        if (! $request->boolean('defer_scan')) {
            ProcessDocumentPage::dispatch(
                $page->getKey(),
                $request->boolean('detect') ? ProcessDocumentPage::MODE_DETECT : ProcessDocumentPage::MODE_FULL,
            );
        }

        $payload = $this->payload($page->fresh());
        if ($workspaceScanPath !== null) {
            $payload['workspaceScanPath'] = $workspaceScanPath;
        }

        return response()->json($payload, 202);
    }

    /**
     * Batch: a page Smoke test went over is queued as it is. Its file is kept
     * in the batch's workspace folder (as Save to queue keeps a new page's),
     * so Scan all reads the lines Detect found, with any outline fixed by
     * hand, instead of a fresh copy of the page that is outlined again.
     *
     * With `read`, it is read at once (the batch is scanned while the user
     * aligns), as Scan with OCR reads a page after Detect.
     */
    public function queue(Request $request, DocumentPage $page): JsonResponse
    {
        $this->authorizePage($request, $page);

        $validated = $request->validate([
            'scan' => ['required_without:scan_from_page', 'file', 'mimes:pdf,png,jpg,jpeg,webp,bmp', 'max:'.\App\Support\Limits::MAX_SCAN_KB],
            'scan_from_page' => ['sometimes', 'integer'],
            'batch_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'read' => ['sometimes', 'boolean'],
        ], [
            'scan.mimes' => 'The scan must be a PDF, PNG, JPG, WEBP or BMP file.',
        ]);

        if ($page->status !== DocumentPage::STATUS_DETECTED) {
            return response()->json(['message' => 'Run Smoke test scan on this page again before queuing it.'], 409);
        }

        $workspaceScanPath = $request->hasFile('scan')
            ? $this->storeWorkspaceScan($page, $request->file('scan'), $validated['batch_key'] ?? null)
            : $this->copyWorkspaceScan(
                $this->workspaceScanOf($request, $validated['scan_from_page'] ?? null),
                $page,
                $validated['batch_key'] ?? null,
            );

        if ($request->boolean('read')) {
            $page->forceFill([
                'status' => DocumentPage::STATUS_READING,
                'ocr_model_key' => $this->modelChoice->resolve(),
            ])->save();

            ProcessDocumentPage::dispatch($page->getKey(), ProcessDocumentPage::MODE_READ);
        }

        $payload = $this->payload($page->fresh());
        $payload['workspaceScanPath'] = $workspaceScanPath;

        return response()->json($payload, $request->boolean('read') ? 202 : 200);
    }

    /**
     * Keep a queued page's original file in its batch's workspace folder, where
     * the record takes it from when it is saved.
     */
    /**
     * The original scan kept for an earlier page of the user's own (a page sent back
     * by Re-align, queued again without its file at hand): what workspace_scan.json
     * says of it, with its path. Refused when that original is gone.
     *
     * @return array<string, mixed>|null
     */
    private function workspaceScanOf(Request $request, mixed $pageId): ?array
    {
        if ($pageId === null) {
            return null;
        }
        $from = DocumentPage::query()
            ->whereKey((int) $pageId)
            ->where('created_by', $request->user()->getKey())
            ->first();
        $disk = Storage::disk('local');
        $note = $from ? $from->directory() . '/workspace_scan.json' : null;
        $info = $note && $disk->exists($note) ? (json_decode((string) $disk->get($note), true) ?: []) : [];
        $path = (string) ($info['path'] ?? '');
        if (! str_starts_with($path, 'documents/workspace/') || str_contains($path, '..') || ! $disk->exists($path)) {
            throw ValidationException::withMessages([
                'scan_from_page' => 'The original of this page is no longer on the server. Pick its file again to re-align it.',
            ]);
        }

        return $info;
    }

    /**
     * A copy of an earlier page's original, kept for this page (named by this page, so
     * it lives as long as this page does, whatever happens to the earlier one).
     *
     * @param  array<string, mixed>  $info
     */
    private function copyWorkspaceScan(array $info, DocumentPage $page, ?string $batchKey): string
    {
        $disk = Storage::disk('local');
        $source = (string) $info['path'];
        $batchKey ??= (string) ($info['batch_key'] ?? ('batch-' . $page->getKey()));
        $target = 'documents/workspace/' . $batchKey . '/' . $page->getKey() . '-' . preg_replace('/^\d+-/', '', basename($source));
        $disk->copy($source, $target);
        $disk->put($page->directory() . '/workspace_scan.json', json_encode([
            ...$info,
            'path' => $target,
            'batch_key' => $batchKey,
        ], JSON_UNESCAPED_SLASHES));

        return $target;
    }

    private function storeWorkspaceScan(DocumentPage $page, UploadedFile $scan, ?string $batchKey): string
    {
        $disk = Storage::disk('local');
        $batchKey ??= 'batch-' . $page->getKey();
        $ext = strtolower($scan->getClientOriginalExtension() ?: ($scan->extension() ?: 'bin'));
        $safeName = sprintf('%d-%s.%s', $page->getKey(), preg_replace('/[^A-Za-z0-9_-]/', '_', pathinfo($scan->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'scan', $ext);
        $workspaceScanPath = $disk->putFileAs('documents/workspace/' . $batchKey, $scan, $safeName);
        $disk->put($page->directory() . '/workspace_scan.json', json_encode([
            'path' => $workspaceScanPath,
            'name' => $scan->getClientOriginalName(),
            'mime' => $scan->getMimeType(),
            'batch_key' => $batchKey,
        ], JSON_UNESCAPED_SLASHES));

        return $workspaceScanPath;
    }

    /**
     * Snap to table: fit the markers being aligned onto this page's
     * printed table, and return the printed rules for magnetic edges.
     *
     * Nothing is stored: the page image is read from the upload itself and
     * the result goes straight back to the Align step. About two seconds,
     * because no handwriting is detected.
     */
    public function snap(Request $request): JsonResponse
    {
        GeometryInput::hydrate($request);

        $validated = $request->validate([
            'page' => ['required', 'file', 'mimes:png', 'max:'.\App\Support\Limits::MAX_PAGE_IMAGE_KB],
            // Only the printed lines, for magnetic edges as the page opens: nothing is fitted.
            'lines_only' => ['sometimes', 'boolean'],
            // "4 corners": the table's corners clicked on the page (page fractions), for a
            // page Snap cannot find the table on; and how many rows it has.
            'corners' => ['sometimes', 'array', 'size:4'],
            'corners.*' => ['required', 'array', 'size:2'],
            'corners.*.*' => ['required', 'numeric', 'min:0', 'max:1'],
            'rows' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
            // ... and, for a page with no columns left, how many columns its new grid has.
            'columns' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:60'],
            // ... and extra dots double-clicked onto the outline where the page curls.
            'edge_points' => ['sometimes', 'array', 'max:40'],
            'edge_points.*' => ['required', 'array', 'size:2'],
            'edge_points.*.*' => ['required', 'numeric', 'min:0', 'max:1'],
            ...GeometryInput::rules(),
        ]);

        // Every field deleted: Snap finds the page's table from scratch.
        $geometry = GeometryInput::checked($validated['geometry'], allowEmpty: true);
        $image = $request->file('page');
        if (! $image instanceof UploadedFile || @getimagesize($image->getRealPath()) === false) {
            throw ValidationException::withMessages(['page' => 'The page could not be read as an image.']);
        }

        try {
            $linesOnly = (bool) ($validated['lines_only'] ?? false);
            $corners = isset($validated['corners'])
                ? array_map(fn (array $point) => [(float) $point[0], (float) $point[1]], array_values($validated['corners']))
                : null;
            $result = match (true) {
                $linesOnly => $this->printedLines($image, $geometry),
                $corners !== null => $this->markers->snapFromCorners($image->getRealPath(), $geometry, $corners,
                    isset($validated['rows']) ? (int) $validated['rows'] : null,
                    isset($validated['columns']) ? (int) $validated['columns'] : null,
                    array_map(fn (array $point) => [(float) $point[0], (float) $point[1]],
                        array_values($validated['edge_points'] ?? []))),
                default => $this->markers->snap($image->getRealPath(), $geometry),
            };
        } catch (LineMarkersException $e) {
            // A reason meant for people ("The four corners are too close together ..."), without the script's prefix.
            $message = $corners !== null && preg_match('/ValueError: (.+)$/s', $e->getMessage(), $match)
                ? $match[1]
                : $e->getMessage();

            return response()->json(['message' => $message], 422);
        }

        return response()->json([
            'fitted' => (bool) ($result['fit']['fitted'] ?? false),
            'reason' => $result['fit']['reason'] ?? null,
            'geometry' => $result['geometry'] ?? $geometry,
            // Where the row lines came from: the page's printed rows, or
            // (with a reason) the template's; and which have no printed line.
            'rows' => $result['fit']['rows'] ?? null,
            // The grid bent onto a curled or faded page: each row line's own turn
            // (degrees beyond the table's) and its bends at the column edges.
            'flexible' => (bool) ($result['fit']['flexible'] ?? false),
            'tilts' => $result['fit']['ruled_tilts'] ?? null,
            'bends' => $result['fit']['ruled_bends'] ?? null,
            'lines' => $result['lines'] ?? ['vertical' => [], 'horizontal' => []],
        ]);
    }

    /**
     * The printed lines of a page, as it opens (nothing is fitted).
     *
     * They depend on the page alone, and every page switch, spread and "new
     * page" asks for them again, each time starting Python afresh (about a
     * second). The website answers one request at a time on Windows, so a Snap
     * clicked meanwhile would wait. They are kept for a while under a
     * fingerprint of the image (and of the script, so a changed detector is not
     * answered from the old lines).
     *
     * @param  array<string, mixed>  $geometry
     * @return array<string, mixed>
     */
    private function printedLines(UploadedFile $image, array $geometry): array
    {
        $script = (string) config('services.line_markers.script');
        $key = 'snap-lines:'.sha1_file($image->getRealPath()).':'.(is_file($script) ? filemtime($script) : 0);

        $lines = Cache::get($key);
        if (! is_array($lines)) {
            $lines = $this->markers->snap($image->getRealPath(), $geometry, true)['lines'] ?? null;
            // Only an answer is remembered, never a missing one.
            if (is_array($lines)) {
                Cache::put($key, $lines, now()->addMinutes(30));
            }
        }

        return [
            'fit' => ['fitted' => false, 'reason' => 'Only the printed lines were asked for.'],
            'geometry' => $geometry,
            'lines' => $lines ?? ['vertical' => [], 'horizontal' => []],
        ];
    }

    /**
     * Markers moved after Detect: outline this page again from where the
     * markers are now, then read it.
     *
     * The page itself is unchanged - already uploaded, and already
     * straightened by Detect - so nothing is sent but the markers, and the
     * lines Detect found are reused instead of detecting the page a second
     * time (see LineMarkers::cachePath). That is the slow part of a scan: a
     * register page takes about 25 seconds to detect and under five to
     * outline again.
     *
     * Every line is worked out afresh from the new markers, so outlines a
     * reviewer adjusted do not survive; the Align step warns before this.
     */
    public function reoutline(Request $request, DocumentPage $page): JsonResponse
    {
        $this->authorizePage($request, $page);
        GeometryInput::hydrate($request);

        if (! in_array($page->status, [
            DocumentPage::STATUS_QUEUED,
            DocumentPage::STATUS_DETECTED,
            DocumentPage::STATUS_READY,
            DocumentPage::STATUS_CANCELLED,
            DocumentPage::STATUS_FAILED,
        ], true)) {
            return response()->json(['message' => 'This page is still being processed.'], 409);
        }

        $validated = $request->validate([
            ...GeometryInput::rules(),
            // Re-align: fields cut out the same as before keep their reading; only the rest is read.
            'keep_readings' => ['sometimes', 'boolean'],
        ]);
        $geometry = GeometryInput::checked($validated['geometry']);

        if (! Storage::disk('local')->exists($page->image_path)) {
            return response()->json(['message' => 'This page is no longer on the server. Scan it again.'], 409);
        }

        $page->forceFill([
            'status' => DocumentPage::STATUS_QUEUED,
            'error' => null,
            'geometry' => $geometry,
            // Detect's notes describe the grid it fitted, which is gone now.
            'notes' => [],
            'ocr_model_key' => $this->modelChoice->resolve(),
        ])->save();

        ProcessDocumentPage::dispatch($page->getKey(), ProcessDocumentPage::MODE_FULL, $request->boolean('keep_readings'));

        return response()->json($this->payload($page->fresh()), 202);
    }

    /**
     * Scan with OCR after Detect: read the crops Detect made, as they are.
     */
    public function read(Request $request, DocumentPage $page): JsonResponse
    {
        $this->authorizePage($request, $page);

        if ($page->status !== DocumentPage::STATUS_DETECTED) {
            return response()->json(['message' => 'Detect this page again before reading it.'], 409);
        }

        $page->forceFill([
            'status' => DocumentPage::STATUS_READING,
            'ocr_model_key' => $this->modelChoice->resolve(),
        ])->save();

        ProcessDocumentPage::dispatch($page->getKey(), ProcessDocumentPage::MODE_READ);

        return response()->json($this->payload($page->fresh()), 202);
    }

    /**
     * Cancel Detect or Scan with OCR for this page (the × on the progress window).
     *
     * A page waiting for the worker, or being outlined, is marked cancelled
     * and the worker discards it at its next step (it cannot stop Kraken in
     * the middle of a page). Cancelling the read of a Detect result keeps that
     * result: the page goes back to "detected", ready to be read again.
     */
    /**
     * Can the OCR service be reached right now? Scan all asks before sending a
     * batch, so it can say the service is down instead of every page failing.
     */
    public function ocrStatus(OcrClient $ocr): JsonResponse
    {
        $health = $ocr->health(fresh: true);
        if ($health['reachable']) {
            $ocr->clearDown();
        }

        return response()->json(['reachable' => $health['reachable'], 'error' => $health['error']]);
    }

    public function cancel(Request $request, DocumentPage $page): JsonResponse
    {
        $this->authorizePage($request, $page);

        $validated = $request->validate(['keep_detection' => ['sometimes', 'boolean']]);

        if (! $page->isFinished() && $page->status !== DocumentPage::STATUS_CANCELLED) {
            $backToDetected = ($validated['keep_detection'] ?? false) && $page->status === DocumentPage::STATUS_READING;
            $page->forceFill([
                'status' => $backToDetected ? DocumentPage::STATUS_DETECTED : DocumentPage::STATUS_CANCELLED,
            ])->save();
        }

        return response()->json(['id' => $page->getKey(), 'status' => $page->status]);
    }

    /**
     * The page as it is being processed - straightened, after Detect.
     */
    public function image(Request $request, DocumentPage $page): StreamedResponse
    {
        $this->authorizePage($request, $page);
        abort_unless(Storage::disk('local')->exists($page->image_path), 404);

        return Storage::disk('local')->response($page->image_path, null, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The page's status, and its lines once they are ready.
     */
    public function show(Request $request, DocumentPage $page): JsonResponse
    {
        $this->authorizePage($request, $page);

        return response()->json($this->payload($page));
    }

    /**
     * The exact masked crop TrOCR read for one line.
     */
    public function crop(Request $request, DocumentPage $page, PageLine $line): StreamedResponse
    {
        $this->authorizePage($request, $page);
        // The route's scopeBindings() already ensures this; checked again on purpose.
        abort_unless((int) $line->document_page_id === (int) $page->getKey(), 404);
        abort_unless(Storage::disk('local')->exists($line->crop_path), 404);

        return Storage::disk('local')->response($line->crop_path, null, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * A reviewer redrew one outline: re-crop it and read that line again.
     */
    public function updateLine(Request $request, DocumentPage $page, PageLine $line): JsonResponse
    {
        $this->authorizePage($request, $page);
        // The route's scopeBindings() already ensures this; checked again on purpose.
        abort_unless((int) $line->document_page_id === (int) $page->getKey(), 404);

        // A read page (Verify) or a detected one (the Align step, after Detect
        // and before anything is read). A detected line is only re-cropped:
        // Scan with OCR reads it with all the others.
        $detected = $page->status === DocumentPage::STATUS_DETECTED;
        if (! $detected && $page->status !== DocumentPage::STATUS_READY) {
            return response()->json(['message' => 'This page is still being processed.'], 409);
        }

        $validated = $request->validate([
            'polygon' => ['required', 'array', 'min:3', 'max:2000'],
            'polygon.*' => ['required', 'array', 'size:2'],
            'polygon.*.*' => ['required', 'numeric'],
            // Back to the outline the detector drew: no longer counts as adjusted.
            'reset' => ['sometimes', 'boolean'],
            // The reviewer confirmed that this line belongs in another cell.
            'allow_move' => ['sometimes', 'boolean'],
            // A crop deleted in Verify and drawn again: the field stays in its
            // own person and column wherever the new outline sits.
            'keep_place' => ['sometimes', 'boolean'],
        ]);
        $keepPlace = $request->boolean('keep_place');

        $polygon = $this->clampPolygon($validated['polygon'], $page);

        $disk = Storage::disk('local');
        $version = $line->crop_version + 1;
        $cropPath = sprintf('%s/crops/%03d-edit%d.png', $page->directory(), $line->position + 1, $version);

        try {
            $placed = $this->markers->crop(
                $disk->path($page->image_path),
                $polygon,
                $disk->path($cropPath),
                $disk->path($page->directory().'/lines.json'),
            );
        } catch (LineMarkersException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Adjusting an outline is meant to fix that field's crop. An outline
        // drawn over another cell would quietly give this field to another
        // person (and leave its own cell empty), so a line already placed in a
        // row moves only when the reviewer confirms it. A line with no row is
        // placed from its outline as before: that is how it gets a row.
        $move = $this->cellChange($page, $line, $placed);
        if ($move !== null && ! $keepPlace && ! $request->boolean('allow_move') && ! $request->boolean('reset')) {
            $disk->delete($cropPath);

            return response()->json([
                'message' => "This outline sits in {$move['to']['column']}, row {$move['to']['row']}, "
                    ."not in {$move['from']['column']}, row {$move['from']['row']}. Nothing was saved.",
                'move' => $move,
            ], 409);
        }

        $previousCrop = $line->crop_path;
        $line->fill([
            'polygon' => $polygon,
            'bbox' => $placed['bbox'],
            'crop_path' => $cropPath,
            'crop_version' => $version,
            'adjusted_at' => $request->boolean('reset') ? null : now(),
        ]);

        // A field line keeps its field identity. A ledger line is placed
        // again from where the reviewer put it.
        if (! $line->belongsToField() && ! $keepPlace) {
            $columns = $page->geometry['columns'] ?? [];
            $columnIndex = $placed['column_index'];
            if ($columnIndex !== null && isset($columns[$columnIndex])) {
                $line->column_index = $columnIndex;
                $line->column_name = (string) $columns[$columnIndex]['name'];
            }
            $line->row = $placed['row'];
            $line->flags = in_array(PageLine::FLAG_NO_ROW, $placed['flags'], true) ? [PageLine::FLAG_NO_ROW] : [];
        }
        // A new outline is the redraw a deleted crop was waiting for.
        $line->flags = array_values(array_diff($line->flags ?? [], [PageLine::FLAG_REDRAW]));
        $line->save();
        $this->refreshSharedCells($page);

        if ($previousCrop !== $cropPath) {
            $disk->delete($previousCrop);
        }

        $status = 200;
        $message = null;
        try {
            if (! $detected) {
                $this->reader->read($page, collect([$line]));
            }
        } catch (OcrServiceException $e) {
            // The new outline and crop are kept; only the reading is missing.
            $line->forceFill(['ocr_text' => '', 'ocr_confidence' => 0, 'ocr_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            $status = 503;
            $message = $e->getMessage();
        }

        return response()->json([
            'message' => $message,
            'line' => $line->fresh()->toClient(),
            // Moving one line can create or resolve a shared cell elsewhere.
            'flags' => $this->lineFlags($page),
        ], $status);
    }

    /**
     * Draw one line by hand, where the detector found none: writing it missed,
     * or a line removed and wanted back in another shape. The outline is
     * cropped and placed in the page's grid exactly as a redrawn one is.
     *
     * After Detect (the Align step) it is read later with all the others. On a
     * read page (Verify, "Add missed field") TrOCR reads it at once, so the
     * reviewer keeps everything already typed and ticked.
     */
    public function storeLine(Request $request, DocumentPage $page): JsonResponse
    {
        $this->authorizePage($request, $page);

        $detected = $page->status === DocumentPage::STATUS_DETECTED;
        if (! $detected && $page->status !== DocumentPage::STATUS_READY) {
            return response()->json(['message' => 'This page is still being processed.'], 409);
        }

        $validated = $request->validate([
            'polygon' => ['required', 'array', 'min:3', 'max:2000'],
            'polygon.*' => ['required', 'array', 'size:2'],
            'polygon.*.*' => ['required', 'numeric'],
        ]);

        $polygon = $this->clampPolygon($validated['polygon'], $page);

        $disk = Storage::disk('local');
        // Past every position ever used on this page, removed lines included,
        // so a crop can never land on another line's file.
        $position = (int) $page->lines()->withTrashed()->max('position') + 1;
        $cropPath = sprintf('%s/crops/%03d-drawn.png', $page->directory(), $position + 1);

        try {
            $placed = $this->markers->crop(
                $disk->path($page->image_path),
                $polygon,
                $disk->path($cropPath),
                $disk->path($page->directory().'/lines.json'),
            );
        } catch (LineMarkersException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $placement = $this->drawnLinePlacement($page, $placed, $polygon);
        $suggestion = null;
        if (! $detected && $placement['source'] === PageLine::SOURCE_MANUAL) {
            // Verify's Add missed field: the reviewer chooses its person and
            // column, since the row or column it was missed in may be off the
            // grid. Where it seems to sit is only suggested.
            $suggestion = [
                'row' => $placed['row'],
                'column_index' => $placement['column_index'] ?? null,
            ];
            $placement = [
                'source' => PageLine::SOURCE_MANUAL,
                'column_name' => self::DRAWN_LINE,
                'flags' => [PageLine::FLAG_NO_ROW],
            ];
        }

        $line = $page->lines()->create([
            'position' => $position,
            'polygon' => $polygon,
            'bbox' => $placed['bbox'],
            'crop_path' => $cropPath,
            'adjusted_at' => now(),
            ...$placement,
        ]);
        $this->refreshSharedCells($page);

        $status = 201;
        $message = null;
        if (! $detected) {
            try {
                $this->reader->read($page, collect([$line]));
            } catch (OcrServiceException $e) {
                // The line and its crop are kept; only the reading is missing.
                $line->forceFill(['ocr_text' => '', 'ocr_confidence' => 0, 'ocr_error' => mb_substr($e->getMessage(), 0, 500)])->save();
                $status = 503;
                $message = $e->getMessage();
            }
        }

        return response()->json([
            'message' => $message,
            'line' => $line->fresh()->toClient(),
            'suggestion' => $suggestion,
            'flags' => $this->lineFlags($page),
        ], $status);
    }

    /**
     * Put a ledger line in another person's row or another column (Verify):
     * a field the reviewer added, or one that fell between two rows. Nothing
     * is cropped or read again; only where it belongs changes.
     *
     * A field of a layout box (Province, Year…) can join a person too, or go
     * back to the page's details: see placeFieldInPerson().
     */
    public function placeLine(Request $request, DocumentPage $page, PageLine $line): JsonResponse
    {
        $this->authorizePage($request, $page);
        // The route's scopeBindings() already ensures this; checked again on purpose.
        abort_unless((int) $line->document_page_id === (int) $page->getKey(), 404);

        if (! $page->hasLines()) {
            return response()->json(['message' => 'This page is still being processed.'], 409);
        }
        if ($line->belongsToField()) {
            return $this->placeFieldInPerson($request, $page, $line);
        }

        $columns = $page->geometry['columns'] ?? [];
        $rows = max(0, count($page->geometry['ruled_ys'] ?? []) - 1);
        // A column removed in Align is not on the page's grid, but its name
        // can still head a field added by hand.
        $removedColumns = $this->columnsRemovedInAlign($page);
        // A person started by hand sits past the table's last row. Those rows
        // stay choosable for the lines already in them.
        $lastRow = $this->lastPerson($page, $rows);
        $validated = $request->validate([
            'row' => ['required_without:new_person', 'nullable', 'integer', 'min:1', 'max:'.max(1, $lastRow)],
            'new_person' => ['nullable', 'boolean', 'prohibits:row'],
            'column_index' => ['nullable', 'integer', 'min:0', 'max:'.max(0, count($columns) - 1)],
            'column_name' => ['nullable', 'string', Rule::in($removedColumns), 'prohibits:column_index'],
        ]);
        if ($columns === [] || $rows === 0) {
            return response()->json(['message' => 'This page has no table to place the field in.'], 422);
        }
        if ($request->boolean('new_person')) {
            if ($lastRow >= Limits::MAX_FIELDS) {
                return response()->json(['message' => 'This page already has the most people it can hold.'], 422);
            }
            $validated['row'] = $lastRow + 1;
        }

        // A person alone is enough: the column can be chosen later, or never.
        if (isset($validated['column_index'])) {
            $column = (int) $validated['column_index'];
            $placement = ['column_index' => $column, 'column_name' => (string) $columns[$column]['name']];
        } else {
            $placement = ['column_index' => null, 'column_name' => $validated['column_name'] ?? self::DRAWN_LINE];
        }

        $line->forceFill([
            'column_index' => $placement['column_index'],
            'column_name' => mb_substr($placement['column_name'], 0, 500),
            'row' => (int) $validated['row'],
            'flags' => array_values(array_diff($line->flags ?? [], [PageLine::FLAG_NO_ROW])),
        ])->save();
        $this->refreshSharedCells($page);

        return response()->json([
            'line' => $line->fresh()->toClient(),
            'flags' => $this->lineFlags($page),
        ]);
    }

    /**
     * Move whole rows of the table to other people, all at once: every line of
     * row `from` goes to row `to`, keeping its column. A two-page register
     * joins its pages by row, so a row of page 2 that landed on the wrong
     * person is put right by moving it, or by swapping two rows (5 -> 6 and
     * 6 -> 5 in one request). The moves happen together, so a swap never
     * mixes the two rows. A field of a layout box, and a line between two
     * rows, stay where they are.
     */
    public function moveRows(Request $request, DocumentPage $page): JsonResponse
    {
        $this->authorizePage($request, $page);

        if (! $page->hasLines()) {
            return response()->json(['message' => 'This page is still being processed.'], 409);
        }
        $rows = max(0, count($page->geometry['ruled_ys'] ?? []) - 1);
        if ($rows === 0) {
            return response()->json(['message' => 'This page has no table to move rows in.'], 422);
        }
        $lastRow = $this->lastPerson($page, $rows);
        $validated = $request->validate([
            'moves' => ['required', 'array', 'min:1', 'max:'.Limits::MAX_FIELDS],
            'moves.*.from' => ['required', 'integer', 'min:1', 'max:'.$lastRow, 'distinct'],
            'moves.*.to' => ['required', 'integer', 'min:1', 'max:'.min(Limits::MAX_FIELDS, $lastRow + 1), 'distinct'],
        ]);
        $to = collect($validated['moves'])->mapWithKeys(fn (array $move) => [(int) $move['from'] => (int) $move['to']]);

        // Read first, then write: each line goes by the row it had before any move.
        $moving = $page->lines()->get()
            ->reject(fn (PageLine $line) => $line->belongsToField()
                || in_array(PageLine::FLAG_NO_ROW, $line->flags ?? [], true)
                || ! $to->has((int) $line->row));
        DB::transaction(function () use ($moving, $to, $page): void {
            foreach ($moving as $line) {
                $line->forceFill(['row' => $to[(int) $line->row]])->save();
            }
            $this->refreshSharedCells($page);
        });

        return response()->json([
            'moved' => $moving->count(),
            'lines' => $page->lines()->get()->map->toClient()->values(),
            'flags' => $this->lineFlags($page),
        ]);
    }

    /**
     * Remove one outlined line before it is read: a stray mark the detector
     * took for writing, a word wrongly split in two, or a line that simply
     * does not belong. The line and its crop are kept until the page is
     * outlined again, so it can be put back (Ctrl+Z); nothing reads or
     * submits it meanwhile.
     *
     * Any line while the page still holds Detect's result. Once a page is
     * read, Verify and submission work from its lines, so only a field the
     * reviewer added by hand, or one that fell between two rows, can go.
     */
    public function destroyLine(Request $request, DocumentPage $page, PageLine $line): JsonResponse
    {
        $this->authorizePage($request, $page);
        // The route's scopeBindings() already ensures this; checked again on purpose.
        abort_unless((int) $line->document_page_id === (int) $page->getKey(), 404);

        $removableAfterReading = $page->status === DocumentPage::STATUS_READY
            && ($line->source === PageLine::SOURCE_MANUAL || in_array(PageLine::FLAG_NO_ROW, $line->flags ?? [], true));
        if ($page->status !== DocumentPage::STATUS_DETECTED && ! $removableAfterReading) {
            return response()->json([
                'message' => $page->status === DocumentPage::STATUS_READY
                    ? 'Only a field you added, or one that needs review, can be removed. Leave this one unticked to skip it.'
                    : 'This page is still being processed.',
            ], 409);
        }

        $keptCell = ! $line->belongsToField();
        $line->delete();

        // Removing a line can resolve a shared cell elsewhere (the two lines
        // that shared it are now one).
        if ($keptCell) {
            $this->refreshSharedCells($page);
        }

        return response()->json([
            'flags' => $this->lineFlags($page),
        ]);
    }

    /**
     * Verify: delete a field's crop that took in the wrong writing (two
     * lines overlapping, a cut-off word), so the field must be drawn again
     * and read before the record is submitted. `needed: false` takes it back
     * (Ctrl+Z). The old outline, crop and reading stay until the field is
     * drawn again, so nothing is lost by the undo.
     */
    public function markRedraw(Request $request, DocumentPage $page, PageLine $line): JsonResponse
    {
        $this->authorizePage($request, $page);
        // The route's scopeBindings() already ensures this; checked again on purpose.
        abort_unless((int) $line->document_page_id === (int) $page->getKey(), 404);

        if ($page->status !== DocumentPage::STATUS_READY) {
            return response()->json(['message' => 'This page is still being processed.'], 409);
        }

        $validated = $request->validate(['needed' => ['required', 'boolean']]);

        $flags = array_values(array_diff($line->flags ?? [], [PageLine::FLAG_REDRAW]));
        if ($validated['needed']) {
            $flags[] = PageLine::FLAG_REDRAW;
        }
        $line->forceFill(['flags' => $flags])->save();

        return response()->json([
            'line' => $line->fresh()->toClient(),
            'flags' => $this->lineFlags($page),
        ]);
    }

    /** Put back a line removed a moment ago (Ctrl+Z). */
    public function restoreLine(Request $request, DocumentPage $page, PageLine $line): JsonResponse
    {
        $this->authorizePage($request, $page);
        // The route's scopeBindings() already ensures this; checked again on purpose.
        abort_unless((int) $line->document_page_id === (int) $page->getKey(), 404);

        // Once the page is read (Verify), only a field that could be removed
        // there can come back: one added by hand, or one between two rows.
        $restorableAfterReading = $page->status === DocumentPage::STATUS_READY
            && ($line->source === PageLine::SOURCE_MANUAL || in_array(PageLine::FLAG_NO_ROW, $line->flags ?? [], true));
        if ($page->status !== DocumentPage::STATUS_DETECTED && ! $restorableAfterReading) {
            return response()->json(['message' => 'This page is still being processed.'], 409);
        }

        $line->restore();
        if (! $line->belongsToField()) {
            $this->refreshSharedCells($page);
        }

        return response()->json([
            'line' => $line->fresh()->toClient(),
            'flags' => $this->lineFlags($page),
        ]);
    }

    // ------------------------------------------------------------------ internals

    /**
     * An outline drawn or redrawn by hand, kept on the page and rounded to a
     * tenth of a pixel.
     *
     * @param  array<int, array<int, mixed>>  $points
     * @return array<int, array{0: float, 1: float}>
     */
    private function clampPolygon(array $points, DocumentPage $page): array
    {
        return array_map(fn (array $point) => [
            round(min(max((float) $point[0], 0), $page->width), 1),
            round(min(max((float) $point[1], 0), $page->height), 1),
        ], $points);
    }

    /**
     * Every line's flags, by line id. A line that is moved, drawn, removed or
     * restored can create or resolve a shared cell elsewhere, so the Align step
     * takes them all again.
     *
     * @return Collection<int, list<string>>
     */
    private function lineFlags(DocumentPage $page): Collection
    {
        return $page->lines()->get()->mapWithKeys(fn (PageLine $l) => [$l->getKey() => $l->flags ?? []]);
    }

    /**
     * A field of a layout box (Province, Year, Volume No.…) joins a person in
     * Verify (Group fields), or goes back to the page's details (Ctrl+Z).
     *
     * Only its person changes. Its name, its line number within the box, its
     * crop and its reading stay, so the record keeps it under its own name; it
     * never becomes a cell of the table. It sits after the person's columns.
     */
    private function placeFieldInPerson(Request $request, DocumentPage $page, PageLine $line): JsonResponse
    {
        $columns = $page->geometry['columns'] ?? [];
        $rows = max(0, count($page->geometry['ruled_ys'] ?? []) - 1);
        if ($columns === [] || $rows === 0) {
            return response()->json(['message' => 'This page has no table, so there is no person for the field to join.'], 422);
        }

        $lastPerson = $this->lastPerson($page, $rows);
        $validated = $request->validate([
            'row' => ['required_without_all:new_person,page_details', 'nullable', 'integer', 'min:1', 'max:'.max(1, $lastPerson)],
            'new_person' => ['nullable', 'boolean', 'prohibits:row'],
            'page_details' => ['nullable', 'boolean', 'prohibits:row,new_person'],
            'field_order' => ['nullable', 'integer', 'min:0', 'max:'.Limits::MAX_FIELDS],
        ]);

        if ($request->boolean('page_details')) {
            $person = null;
        } elseif ($request->boolean('new_person')) {
            if ($lastPerson >= Limits::MAX_FIELDS) {
                return response()->json(['message' => 'This page already has the most people it can hold.'], 422);
            }
            $person = $lastPerson + 1;
        } else {
            $person = (int) $validated['row'];
        }

        $line->forceFill([
            'person_group' => $person,
            'person_field_order' => $person === null ? null : (int) ($validated['field_order'] ?? count($columns)),
        ])->save();

        return response()->json([
            'line' => $line->fresh()->toClient(),
            'flags' => $this->lineFlags($page),
        ]);
    }

    /**
     * The page's last person: the table's last row, or a person started by
     * hand past it, whether a table line or a layout box's field started them.
     */
    private function lastPerson(DocumentPage $page, int $rows): int
    {
        $tableLines = (int) $page->lines()->max('row');
        $fields = (int) $page->lines()
            ->whereIn('source', [PageLine::SOURCE_TEMPLATE, PageLine::SOURCE_FIELD])
            ->max('person_group');

        return max($rows, $tableLines, $fields);
    }

    /**
     * Which cell or field a hand-drawn outline belongs to.
     *
     * A ledger page places it by its grid, as a redrawn outline is placed. On
     * a page of drawn boxes there is no grid, so it belongs to the field it
     * was drawn inside, as the last of that field's lines.
     *
     * @param  array{column_index: int|null, row: int|null, flags: list<string>}  $placed
     * @param  list<list<float>>  $polygon
     * @return array<string, mixed>
     */
    private function drawnLinePlacement(DocumentPage $page, array $placed, array $polygon): array
    {
        $columns = $page->geometry['columns'] ?? [];
        $column = $placed['column_index'];

        if ($column !== null && isset($columns[$column])) {
            return [
                'source' => PageLine::SOURCE_MANUAL,
                'column_index' => $column,
                'column_name' => mb_substr((string) $columns[$column]['name'], 0, 500),
                'row' => $placed['row'],
                'flags' => in_array(PageLine::FLAG_NO_ROW, $placed['flags'], true) ? [PageLine::FLAG_NO_ROW] : [],
            ];
        }

        $field = $this->fieldAround($page, $polygon);
        if ($field === null) {
            return [
                'source' => PageLine::SOURCE_MANUAL,
                'column_name' => self::DRAWN_LINE,
                'flags' => [PageLine::FLAG_NO_ROW],
            ];
        }

        // Its line number within the field: after the lines already there, so
        // no existing line is renumbered under the reviewer.
        $name = mb_substr((string) $field['name'], 0, 500);
        $last = (int) $page->lines()
            ->where('source', PageLine::SOURCE_FIELD)
            ->where('column_name', $name)
            ->max('row');

        return [
            'source' => PageLine::SOURCE_FIELD,
            'column_name' => $name,
            'row' => $last + 1,
            'person_group' => $field['person_group'] ?? null,
            'person_field_order' => $field['person_field_order'] ?? null,
            'flags' => [],
        ];
    }

    /**
     * The template's ledger columns that are not on this page's grid: the ones
     * removed in Align.
     *
     * @return list<string>
     */
    private function columnsRemovedInAlign(DocumentPage $page): array
    {
        $onPage = collect($page->geometry['columns'] ?? [])
            ->map(fn ($column) => mb_strtolower(trim((string) ($column['name'] ?? ''))))
            ->flip();

        return collect($page->template?->columns ?? [])
            ->map(fn ($column) => trim((string) ($column['name'] ?? '')))
            ->filter(fn (string $name) => $name !== '' && ! $onPage->has(mb_strtolower($name)))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The template field a drawn outline sits in, by its centre.
     *
     * @param  list<list<float>>  $polygon
     * @return array<string, mixed>|null
     */
    private function fieldAround(DocumentPage $page, array $polygon): ?array
    {
        $xs = array_column($polygon, 0);
        $ys = array_column($polygon, 1);
        $cx = (min($xs) + max($xs)) / 2 / max(1, $page->width);
        $cy = (min($ys) + max($ys)) / 2 / max(1, $page->height);

        foreach ($page->geometry['fields'] ?? [] as $field) {
            [$x, $y, $w, $h] = array_map('floatval', $field['box']);
            if ($cx >= $x && $cx <= $x + $w && $cy >= $y && $cy <= $y + $h) {
                return $field;
            }
        }

        return null;
    }


    private function authorizePage(Request $request, DocumentPage $page): void
    {
        // 404, not 403: another user's unsubmitted scan does not exist for you.
        abort_unless((int) $page->created_by === (int) $request->user()->getKey(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(DocumentPage $page): array
    {
        $lines = $page->hasLines() ? $page->lines()->get() : collect();

        return [
            'id' => $page->getKey(),
            'status' => $page->status,
            'error' => $page->status === DocumentPage::STATUS_FAILED ? $page->error : null,
            // Failed only because the OCR service was down: not the page's fault, so
            // Scan all leaves it waiting and stops instead of failing every page.
            'ocrUnreachable' => $page->status === DocumentPage::STATUS_FAILED
                && str_starts_with((string) $page->error, OcrServiceException::UNREACHABLE),
            'width' => $page->width,
            'height' => $page->height,
            'deskew' => $page->deskew_degrees ?? 0.0,
            // The markers as the page was outlined with them (fitted by Detect).
            'geometry' => $page->geometry,
            // What to check about the grid as a whole.
            'notes' => $page->notes ?? [],
            'statusUrl' => route('documents.pages.show', $page),
            'readUrl' => route('documents.pages.read', $page),
            'cancelUrl' => route('documents.pages.cancel', $page),
            'imageUrl' => route('documents.pages.image', ['page' => $page, 'v' => $page->updated_at?->timestamp]),
            'model' => $page->ocr_model_label,
            'modelKey' => $page->ocr_model_key,
            'threshold' => OcrSetting::threshold(),
            'lines' => $lines->map->toClient()->values(),
            'existingRecord' => $page->status === DocumentPage::STATUS_READY
                ? $this->findExistingRecordForPage($page, $lines)
                : null,
            // Re-align kept these lines' readings: old line id => new line id (what was typed follows).
            'keptLines' => $this->keptLines($page),
        ];
    }

    /** @return array<string, int> */
    private function keptLines(DocumentPage $page): array
    {
        $disk = Storage::disk('local');
        $path = $page->directory().'/'.ProcessDocumentPage::LINE_MAP;
        if (! $disk->exists($path)) {
            return [];
        }

        return array_map('intval', (array) json_decode((string) $disk->get($path), true));
    }

    /**
     * Check whether the OCR-extracted text on this page matches an existing
     * CivilRecord for the same template ("Is it existing? -> Data Extracted Rejected").
     *
     * @param  Collection<int, PageLine>  $lines
     * @return array{id: int, title: string, url: string, submittedAt: string|null}|null
     */
    private function findExistingRecordForPage(DocumentPage $page, Collection $lines): ?array
    {
        $extracted = $lines
            ->map(fn (PageLine $l) => mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $l->ocr_text))))
            ->filter(fn (string $text) => $text !== '' && mb_strlen($text) >= 2)
            ->values();

        if ($extracted->isEmpty()) {
            return null;
        }

        $candidates = CivilRecord::with('fields')
            ->where('document_template_id', $page->document_template_id)
            ->latest('id')
            ->limit(150)
            ->get();

        foreach ($candidates as $record) {
            $recordValues = $record->fields
                ->flatMap(fn ($f) => [
                    mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $f->ocr_text))),
                    mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $f->verified_value))),
                ])
                ->filter(fn (string $v) => $v !== '')
                ->unique();

            if ($recordValues->isEmpty()) {
                continue;
            }

            $matchedCount = $extracted->filter(fn (string $val) => $recordValues->contains($val))->count();
            $totalExtracted = $extracted->count();
            $ratio = $totalExtracted > 0 ? ($matchedCount / $totalExtracted) : 0.0;

            if (($totalExtracted >= 2 && $matchedCount >= 2 && $ratio >= 0.8)
                || ($totalExtracted === 1 && $matchedCount === 1)) {
                return [
                    'id' => (int) $record->getKey(),
                    'title' => $record->title(),
                    'url' => route('records.show', $record),
                    'submittedAt' => $record->submitted_at?->toIso8601String(),
                ];
            }
        }

        return null;
    }

    /**
     * The cell a redrawn ledger line would move to, when it is not its own.
     *
     * @param  array{column_index: int|null, row: int|null}  $placed
     * @return array{from: array{column: string, row: int}, to: array{column: string, row: int|string}}|null
     */
    private function cellChange(DocumentPage $page, PageLine $line, array $placed): ?array
    {
        if ($line->belongsToField() || $line->row === null) {
            return null;
        }

        $column = $placed['column_index'] ?? $line->column_index;
        if ((int) $column === (int) $line->column_index && $placed['row'] === $line->row) {
            return null;
        }

        $columns = $page->geometry['columns'] ?? [];

        return [
            'from' => ['column' => (string) $line->column_name, 'row' => (int) $line->row],
            'to' => [
                'column' => (string) ($columns[$column]['name'] ?? $line->column_name),
                'row' => $placed['row'] ?? 'none (between rows)',
            ],
        ];
    }

    /**
     * Recompute shared_cell after a line moved.
     */
    private function refreshSharedCells(DocumentPage $page): void
    {
        $lines = $page->lines()->get()->reject->belongsToField();
        // A deleted crop is left out of the record, so the field added in its
        // place does not share the cell with it.
        $counts = $lines
            ->filter(fn (PageLine $l) => $l->row !== null && $l->column_index !== null
                && ! in_array(PageLine::FLAG_REDRAW, $l->flags ?? [], true))
            ->countBy(fn (PageLine $l) => $l->column_index.':'.$l->row);

        foreach ($lines as $line) {
            $flags = array_values(array_diff($line->flags ?? [], [PageLine::FLAG_SHARED_CELL]));
            if ($line->row !== null && $line->column_index !== null
                && ! in_array(PageLine::FLAG_REDRAW, $line->flags ?? [], true)
                && ($counts[$line->column_index.':'.$line->row] ?? 0) > 1) {
                $flags[] = PageLine::FLAG_SHARED_CELL;
            }
            if ($flags !== ($line->flags ?? [])) {
                $line->forceFill(['flags' => $flags])->save();
            }
        }
    }
}

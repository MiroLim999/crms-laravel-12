# CRMS Developer Guide

The detailed reference for developers and maintainers. For the overview, see the [README](../README.md). To set CRMS up with Docker, see [DOCKER-SETUP.md](DOCKER-SETUP.md).

## Contents

- [System Architecture](#system-architecture)
- [Features in Detail](#features-in-detail)
- [One Account (Super Admin)](#one-account-super-admin)
- [Project Directory Structure](#project-directory-structure)
- [Prerequisites & Requirements](#prerequisites--requirements)
- [Installation & Setup](#installation--setup)
- [Running the Application](#running-the-application)
- [Command Reference](#command-reference)
- [The TrOCR Machine Learning Pipeline](#the-trocr-machine-learning-pipeline)
- [OCR Microservice API Reference](#ocr-microservice-api-reference)
- [Production Deployment](#production-deployment)
- [Testing & Quality Assurance](#testing--quality-assurance)
- [Environment Configuration Reference](#environment-configuration-reference)
- [Known Limitations & Planned Work](#known-limitations--planned-work)

---

## System Architecture

CRMS runs as **four local processes** from a single repository: the Laravel web app, a Laravel **queue worker** that detects and outlines handwritten lines in the background, the Laravel **scheduler** that deletes unsubmitted pages every hour, and the FastAPI OCR service. An optional fifth, the **line finder service**, keeps Kraken loaded between pages (see [Running the Application](#running-the-application)). The diagram shows the web app and the OCR service; the queue worker and scheduler are described below it.

```
                      +-------------------------------------------------------------+
                      |                        Web Browser                          |
                      +-------------------------------------------------------------+
                        /                       |                                 ^
                       / (1) Web Pages          | (3) Direct Upload               |
                      /      & AJAX Forms       |     (Signed Ticket)             |
                     v                          v                                 |
+-----------------------------------+    +----------------------------------+     |
|         Laravel 12 Web App        |    |       FastAPI OCR Service        |     |
|      (PHP 8.2+ / Port 8000)       |    |     (Python 3.10+ / Port 8001)   |     |
+-----------------------------------+    +----------------------------------+     |
| - Authentication & RBAC           |    | - PyTorch / Hugging Face TrOCR   |     |
| - Document & Template Management  |    | - Handwriting Recognition (/ocr) |     |
| - Bounding-Box Marker Control     |    | - Direct Model Storage & Unpack  |-----+
| - Audit Logging & Review/Export   |    | - Evaluation Report Verification | (Model Registration)
| - Analytics & CSV Exports         |    +----------------------------------+
+-----------------------------------+                     ^
       |                    |                             |
       |                    +--- (2) Server-to-Server ----+
       v                             HTTP Requests
+---------------+          (Loopback only, X-CRMS-Service-Key)
| MySQL 8.0+ DB |
+---------------+
```

| Component | Stack | Primary Responsibilities |
| :--- | :--- | :--- |
| **Web Application** | Laravel 12, Blade, Bootstrap 5 (SNEAT), Vite, MySQL | User interfaces, authentication, template builder, verification workspace, Review & Export (records table, CSV and Excel), register tables (birth, death, marriage) and book downloads, record archival, audit logging. |
| **Queue Worker** | `php artisan queue:listen` on a development PC (serve.ps1), `php artisan queue:work` in Docker (database queue), `ml/line_markers.py`, Kraken in `ml/.venv-kraken` | Runs the page job queued by **Detect** and **Scan with OCR**: straightens the page, fits the template to it, outlines every handwritten line, crops along the outlines and sends the crops to the OCR service. Without a running worker, pages wait at "Waiting for the line detector". |
| **Scheduler** | `php artisan schedule:work` | Runs `documents:prune-pages` every hour, which deletes aligned pages nobody submitted once they are older than `LINE_MARKERS_KEEP_HOURS` (default 24). |
| **OCR Microservice** | FastAPI, PyTorch, Hugging Face `transformers`, Pillow | TrOCR handwriting inference in batches of 16 crops, model inventory discovery, signed direct-upload ingestion, model lifecycle management. |

### Architectural Highlights

1. **Zero-PHP Large Model Uploads**: Uploading gigabyte-scale model checkpoints (`safetensors`/`bin` archives) never passes through PHP or consumes web worker memory. Laravel generates a short-lived, HMAC-SHA256 signed ticket (`OCR_UPLOAD_SECRET`); the browser uploads directly to FastAPI's `/add_model` endpoint. Once written to disk, the client posts the model key to Laravel, which verifies the inventory and registers the model in a database transaction.
2. **Server-Side AI Proxying**: Operational document recognition is called server-to-server: the queue worker sends each page's line crops from Laravel to FastAPI, and the browser never calls the OCR service. The FastAPI instance remains bound to loopback (`127.0.0.1`) without direct public access.
3. **Shared Service Key**: Binding to loopback keeps other machines out, but not other programs on the same computer (for example another site on XAMPP's `localhost`). So every call from Laravel carries the header `X-CRMS-Service-Key`, a secret both sides read from `.env` (`OCR_UPLOAD_SECRET`, or `APP_KEY` when that is empty). FastAPI compares it in constant time and answers **401** without it. Only `/health` stays open, and `/add_model` keeps its own signed ticket.
4. **Batched Reading**: The OCR service reads a page's crops 16 at a time in one GPU pass instead of one by one: 40 crops took **6.14 s → 2.99 s** on an RTX 4050 laptop, with identical text and confidence. A crop that cannot be decoded becomes an error row on its own, and if a whole batch fails (for example out of GPU memory) that batch is read again one crop at a time.
5. **Decoupled Process Lifecycles**: Laravel never spawns, restarts, or terminates the Python OCR daemon. The OCR workspace actively monitors reachability via asynchronous health polling.
6. **Slow Work Never Blocks the Website**: On Windows, `php artisan serve` handles one request at a time. Everything slow (Detect and Scan with OCR, 15–60 s each) therefore runs on the queue worker while the browser polls for the result, so other pages keep loading.
7. **Separate Python Environment for Line Detection**: Kraken needs a newer PyTorch than the TrOCR service, so `ml/line_markers.py` runs in its own environment (`ml/.venv-kraken`, CPU). The queue worker calls it as a local subprocess; Kraken's model ships inside its package, so nothing is downloaded at run time.
8. **GPU When It Works, CPU When It Does Not**: The OCR service reads on an NVIDIA card when there is one (`OCR_DEVICE=auto`). It runs one small calculation on the card when it loads a model, and if that fails (a driver too old, a card the CUDA build does not support, out of memory), or the card fails in the middle of a request, it switches to the CPU, logs why, and reads the remaining crops there, so no line is lost.

---

## Features in Detail

### 1. Document Digitisation & Verification Workspace
- **Visual Bounding-Box Markup**: Interactive drag-and-drop marker tool with canvas zoom, pan, and marquee selection for setting field coordinates.
- **Tiltable Markers**: In both the Staff workspace and the Template Builder, every marker, including each ledger column and any newly added field, can be tilted on its own: drag the rotate knob below it (<kbd>Shift</kbd> snaps to 5°), or use <kbd>[</kbd> / <kbd>]</kbd> in 0.5° steps (<kbd>Shift</kbd>: 5°); double-click the knob to straighten. A marker turns about its own centre, and a tilted field is cropped level for TrOCR. For a ledger, the columns' typical tilt is taken as the page's: the page is straightened by it before line detection, as Detect does, and each column is placed where its centre lands. The Align step's row lines turn with that tilt: each is held as its height across the middle of the page (where Snap measures the printed rules) and drawn through that point, and straightening carries that point onto the level page. The **Tilt** control under Rows (↺ / ↻, 0.1° a click, <kbd>Shift</kbd>: 1°, or type the angle) turns the whole table, columns and row lines together, about the middle of the page; <kbd>Ctrl</kbd>+<kbd>Z</kbd> undoes it. **With a row line selected** (click its grip: it turns blue), Tilt turns that line alone, and the other lines stay as they are: the label reads **Line N** and the control is outlined in the line's blue, and the line stays selected while it turns. Paper is curved, so no two printed rules run quite alike; this lets Staff lay each line on its own rule. A line keeps its extra turn (`rowTilts`, degrees beyond the table's) through undo, adding and removing lines and changing the table's tilt, and stops before it would touch a neighbouring line or leave the page (`clampRowAngle`). Snap to table, Detect and Reset start every line at the table's own angle. A line turned on its own, or bent at the column edges (by hand or by Snap to table), is sent to the server as the points it is drawn through (`ruled_paths`, built by `rowLinePaths` in `ledger-grid.js`), and Scan reads and crops each row along that line (`PathRule` in `line_markers.py`); a grid whose lines are all straight at the table's tilt is sent as heights only, as before. The line finder service (port 8002) runs the code it started with: restart it (the "CRMS: line finder" task) after updating, or Scan keeps reading straight lines.
- **Resize from Any Side**: Every marker has handles on all four corners and all four sides, so one side can be fixed without moving the others. They appear, with the rotate knob, only on the marker you click (never on hover), so neighbouring columns do not pile handles on each other. The selected marker sits above the Align step's row lines, so the first and last columns' edge handles are not under a row line's grip. The dragged side snaps to the nearest printed line (hold <kbd>Alt</kbd> to place it freely), and a tilted marker resizes along its own sides. A resize stops at 24 screen pixels, so a marker always has room to be grabbed. A narrow or short marker hides the side handles that would sit on its corner ones, and one smaller than that (shrunk at a higher zoom) shows only one corner handle, just outside it.
- **Snap to Table (bent grid, since 2026-11-30)**: **Snap to table** first bends the whole grid onto the page (`ml/flex_grid.py`, `flex_snap` in `line_markers.py`), in about 2 s on a 2800 × 1700 page (i3-12100F; about 1.2 s of work, the rest starting Python), without outlining any handwriting. **It must not load torch**: Snap runs as a script of its own, and loading torch took longer than all its work (5.8 s then). The bending (`_bend`) is NumPy: the displacement field is linear in its control points, so moving the grid's points is two small matrix products (`_cubic_weights`, the same cubic torch's `grid_sample` uses), with the slopes and Adam written out, all candidates at once. Blurred evidence maps (`blurred`) and the column search (`_column_search`) are kept for the length of a snap, as several steps ask for the same ones. It does not look for printed rules one by one: it measures, for every pixel, how much it looks like part of a thin line (handwriting masked out, scaled by the local contrast, so a faded corner counts as much as a crisp one), lays the grid over the page (turned, stretched and moved; a placement more than a quarter row from where the markers were costs a little, so a grid is not slid onto the next row), then bends it with a smooth displacement field until its row lines and column edges lie on as much line evidence as possible, then slides each line on its own onto the evidence near it, and lastly lets each row line move a little at each column edge onto the rule there (`refine_rows`; an edge with no rule within reach, where it is worn away, stays put). The answer comes back in the Align step's own terms: columns (each turned as its edges lean), row lines, each line's own tilt (`tilts`) and its bends at the column edges (`bends`), so the row lines follow a page that curls near the spine. **It counts the rows itself** (`page_rows` in `flex_grid.py`, about half a second): the layout only says where its columns lie and about where its rows begin. The columns are placed first; the table's width is cut into strips, the height at which their rules repeat is the row height (a curled page's strips may lie at any height), the strips are lined up one after the next, and the row lines are the best run of evenly spaced rules in all of them together, so a header band or the paper below ends the run. The grid is then bent from there, carried on below one row at a time while a printed line and the column rules go on, and a rule that is missing is placed evenly between its neighbours and drawn amber. So a page ruled for 20 rows read with a layout of 12 (or the other way round) gets its own rows; Align says how many were found when the template has another number. Unless that fit is sure of itself (`FLEX_SURE_SCORE`), the grid is also bent with the layout's own rows (some added or taken off at the bottom), and the one meeting more of the page's lines is kept; a layout whose rows differ in height keeps them unless the page prints more. Measured on generated pages with a 12-row layout (5 to 30 rows, flat to badly curled, clean to heavily worn): 74 of 74 counted right, with 100% of the crossings on their rules on clean to medium-worn pages and 96% on heavily worn ones (the worst page: 63%); on the four sample pages of layouts 4 to 7, 20 of 20 rows from a 12-row or 30-row layout. Two limits: a header exactly one row tall is told from a row only by where the layout's rows begin, and a layout with other columns that happen to lie on the page's is not refused for its rows any more (`FLEX_OTHER_ROWS_SCORE` asks more of such a fit). It refuses a fit (and falls back to the older fit below) when the grid meets too little evidence, when more than 20% of its row lines or column edges meet almost none (a page of another kind, or the wrong layout), or when its first row line (the header's rule) meets none. Measured on copies of the synthetic birth register made old (fade, curl, tilt, stains, bleed-through, blur; 12 copies per level), the share of cells in the right row and column: clean 97% → 100%, mild 76% → 99.8%, medium 40% → 96%, severe 21% → 76%; every one of 14 wrong pages was refused. Tuned on synthetic pages only. Opening a page asks only for the printed lines (`lines_only`), for magnetic edges, so nothing is fitted until Snap is pressed; it takes 1 to 2 s (3.5 s until 2026-11-30: `_sliding` does the rule test's windows on 8-bit numbers, and the straight and the bending look share their fragments, `_merged_fragments`; `tests/Python/test_flex_grid.py` holds both to scipy's answers, bit for bit). **The older fit** (still used when the bent grid is refused): it fits position and scale, then pulls each column edge onto its nearest printed rule. **The row lines come from the page**, the way the Template Builder's **Detect from sample** finds them: from the grid's first line, one row per printed row down to the end of the table. A page with more rows than the template has every row read, and one with fewer does not carry empty rows past its table. Where the page has no printed line (a faded rule, unruled rows inside the table's column lines) the template's line stays, drawn amber. **Worn or creased pages**: up to three row rules in a row that came out too faint to find are put back, evenly spaced between the rules around them and drawn amber, so the table is not taken to start (or end) at the gap (`_bridge_missing_rules`). Where the grid starts is decided by walking down its rows from each candidate first line and counting the printed rules met, each row laid from the last rule met; the markers win a tie only when their first line already sits on a printed rule, so a template drawn on another page does not hold the grid where its lines touch a few rules by chance. Past the template's row count, a guessed line, the table's outer border or the paper's edge does not add a row. The template's rows are kept, and the Rows and Columns card says why, when its rows differ in height or no evenly ruled rows are found. On a page scanned a little turned (0.1° or more), it measures the printed row rules' slope (length-weighted median) and turns the grid with the page: each column is turned and placed on the turned table, and the row lines follow, so they lie on the printed rules from end to end. **Tilt** shows the angle. It does not straighten the page itself: Scan with OCR straightens it by the table's tilt before reading, and Detect by its own measure. A page whose paper is curved still leaves a pixel or two at the table's ends, because every row line shares one tilt. While it works, light sweeps over the grid's own lines like a loading skeleton (`snap-wave.js`, `SnapWave`; a steady tint with reduced motion; drawn only while it works, animated by two transforms off the main thread) and the button reads **Snapping…**; once snapped, the new lines light up once and fade. <kbd>Ctrl</kbd>+<kbd>Z</kbd> undoes a snap.
- **Rows and Columns for One Page**: For a ledger, the Align step draws the row lines over the page from the start, and the **Rows and Columns** card (closed at first; its title slides it open) shows the row count between its **−** and **+** buttons, a **Column** name box with **Add**, and a **?** icon beside the title that shows the tips on hover or focus. Drag a row line by the grip at either end of the table (it moves freely and stays where you let go; <kbd>Alt</kbd> snaps it to a printed line; <kbd>Shift</kbd> moves every line); <kbd>Ctrl</kbd>+<kbd>A</kbd> on a selected line selects every row line, so dragging any grip or the arrow keys move them all together (<kbd>Esc</kbd> or a click on the page lets go); a selected line moves with the arrow keys (<kbd>Shift</kbd>: 10 px), and <kbd>Delete</kbd> or a double-click on its grip removes it. **+** puts a line under the selected one, or a row at the bottom; **−** takes the selected line, or the last row. Columns on the first or last line follow it. **Add** (with the column's name) splits the selected column, or adds one at the right of the table; a column is removed by selecting it and pressing <kbd>Delete</kbd>. A field Staff add or paste and stretch down two or more rows of the table, between its columns, becomes a column (one undo step): it spans the table's rows and is read row by row, one cell per person, instead of as lines of free text, which ran neighbouring rows' short values together. The template's own fields, and a box over existing columns (more than a quarter of its width), stay fields, so no cell is read twice. Moving or stretching the whole table carries its rows along. Undo, Reset and "moved after Detect" all include the row lines. None of this changes the template. Rows set by hand are kept by Detect (`keep_rows`); otherwise Detect takes the page's rows too, and keeps template rows below the printed table that hold writing. A removed required column is not asked for in every row at submit; the `record.submitted` audit entry lists the page's `grid_changes` (rows against the template, columns added or removed).
- **Magnetic Edges**: While you drag or resize a marker, an edge that comes within 8 screen pixels of a printed line snaps onto it, and a red guide shows the line it caught. Hold <kbd>Alt</kbd> while dragging to place the marker freely.
- **Split-Screen Verification Viewer**: Dual-pane workspace with configurable horizontal/vertical split views, smooth keyboard-accelerated split-bar adjustments, and Ctrl-wheel zoom.
- **Person Grouping**: Supports complex registry layouts grouping fields by role (e.g., Child, Mother, Father, Groom, Bride, Deceased, Informant) alongside general document details.
- **Confidence Scoring & Review Warnings**: Computes token-level geometric mean confidence scores (0–100%). Fields falling below the configured threshold are visually flagged for manual operator review.
- **Checked Values**: Verify uses each template field's settings (see the Template Builder). A person is titled by the field that holds their name. Under a value it shows the template's hint, and it points out a value that does not fit its field ("This does not look like a date", "Expected one of: M, F"). A person whose required columns had nothing read is marked "N missing", with the columns named. None of these hints blocks a submission: registers hold odd values.
- **Missing Required Fields Ask First**: Submitting with a required field, or a required register column, left unticked opens a confirmation that lists what will be left out ("Person 01: Column 2"), with **Go back** and **Submit anyway**. Register rows with nothing ticked are named in one line, because they are not saved and the page is removed after submitting. It asks rather than blocks, because some real certificates do leave a field blank. The server checks the same thing, so an edited form cannot skip the question, and an accepted omission is listed in the `record.submitted` audit entry (`missing_required_fields`).
- **Leaving a Single Scan (Keep for later)**: Leaving an open single scan (Cancel, a link, Back) asks as a batch does: **Keep for later**, **Stay** or **Discard scan** (asked twice). Keep for later turns the file into a batch kept on the server (`keepSingleScanForLater`): each page not saved yet, with the markers placed on it, and a page already read in Verify kept as read with what was typed and ticked. The file stays in this browser, so it waits under Unfinished batches and **Resume** carries on in Batch mode. If the server cannot keep it, the scan stays open. Closing the tab still gets only the browser's own warning.
- **Resume Opens Where It Was Left**: The page open when a batch (or a kept single scan) was left is kept with it (the `lastOpen` page flag, sent as the open page changes). Resume opens that page again at its step: Align, Verify, or Review & Export (the record's draft `step`). The banner and the Unfinished batches list say so ("left on Review & Export", `leftOn` in `openBatchesFor`).
- **One Unfinished Batch at a Time**: While an unfinished batch (or a kept single scan) of the open document type waits, the drop area is locked (`setUploadLock`): choosing, dropping or picking a folder explains that it must be resumed or discarded first, and the Unfinished batch banner pulses. Batches of other document types do not lock it.
- **Accepted Scan Formats**: PDF up to 200 MB (only the page being read is ever sent), or PNG, JPG, WEBP or BMP up to 20 MB. TIFF is refused with a clear message, because Chrome and Edge cannot display it; scan to PDF or PNG instead.
- **PDFs of Many Pages**: A register book scanned as one PDF is read one page at a time, each page saved as its own record. The Align toolbar shows a page bar (‹ Page 3 of 12 ›); each page keeps its own markers, row lines, tilt and <kbd>Ctrl</kbd>+<kbd>Z</kbd> history (`pageLayouts`): going back to a page finds it as it was left, a page opened for the first time starts as a copy of the page just left (not linked: changing one never moves another), **Reset** resets the page shown only, and turning a page lets go of Detect's result. After Submit a window offers the next page not saved yet, starting Align from a copy of the page just saved, without uploading the file again. The record keeps only its own page, cut out in the browser by pdf-lib with the original scan quality (`resources/js/scan-source.js`, `pdfPageFile`), and `records.source_name`, `source_page`, `source_page_count` and `source_hash` (the file's SHA-256, worked out by `fileFingerprint`, with a built-in SHA-256 for pages opened over plain http). The fingerprint is kept with the record (and lets a batch be resumed), but files and pages are not checked for copies: the saved-page ✓, **Save again** and `GET documents/sources/{hash}/pages` were removed on 2026-11-27. A register page is protected by its Book No. and Page No. instead (below). A PDF record whose page Detect kept is shown as a picture with its field boxes.
- **Batch Mode**: Several files (or every page of a multi-page PDF) are queued and saved one record at a time, exactly as single mode saves them: a page is its own record, or a pair (pages 1–2, 3–4) when the layout has a page 2 (`recordLeadPage` in `scan-source.js`), and a pair is verified side by side as one document. Each file is fingerprinted (so a resumed batch finds its files again); copies and pages saved before are queued like any other; **Add files** (or a folder) adds more while aligning, after the queue. There is no phase for the whole batch: each page's own status decides what can be done with it (`pageCanAlign`, `recordState`, `batchSummaryPhase` in `scan-source.js`). A page never opened starts on the grid of the nearest page before it with the same layout (page 1s with page 1s, page 2s with page 2s; `previousBatchGrid`), as a book's pages are photographed alike; the first such page starts on the template. **Snap to table** is pressed by hand on each page (nothing is snapped in the background). Pages are queued as they are aligned (on a two-page layout, **Save Both Pages & Next** queues the open page and the one drawn beside it with one click, uploaded at the same time: `batchPairToQueue` and `sendBatchPageToQueue` in `workspace.blade.php`; if the other page cannot be sent, this one is saved and the other waits with a message) and read **all at the end** with **Scan all** (there is no overall time limit on it). Scan all first asks `documents.ocr-status` and sends nothing when the OCR service is down; while it runs it asks only about the page being worked on and the next one (every waiting page once every 10 s, `BATCH_STATUS_SWEEP_MS`), asks again after a failed check ("Reconnecting to the server") and gives up only after 15 s without an answer, shows the "no background worker" hint once a page has waited 20 s with nothing moving, and stops after a second page fails because the OCR service went down (`ocrUnreachable` in the page payload; those pages wait to be scanned again, not failed). Each run keeps the image it started from (`page.input.png`, `ProcessDocumentPage::startFromTheImageTheMarkersWerePlacedOn`): the same markers sent again start from it, so a tilted page scanned again is not straightened twice. The job itself, once a read found the OCR service down (`OcrClient::markDown`), checks it before finding a page's lines (`stillDown`), so the next pages fail in seconds instead of after their lines are found; a page sent back by Re-align is read the same way once it is queued again. A page that fails to read does not stop the batch, and a page that cannot be uploaded stays as it was (never marked failed) with a message: it can be re-aligned or removed, and any page or file not saved yet can be removed. The queue bar's panel lists every file and the pages of the one expanded (a page names its state only when it differs from its file's, and the expanded file does not repeat its page count), with filters (All, Needs attention, Pending, Saved): only those with pages in them show, and with none but All the row is left out. **Re-align** (in Check & Save) sends the whole document (every page of the record, both pages of a pair) back to Align after a confirmation in the app's own window that names the file and pages (Align's bar names it too); **Cancel re-align** there brings the old reading back (it stays on the server until the new one is queued). Re-align always works on the same page on the server: Align draws it as the server has it (with the markers it was read with), and queuing it sends the new markers to `documents.pages.reoutline` with `keep_readings`, so what the detector found is reused (a few seconds, not a fresh page) and only lines whose crop changed are read: a line cut out exactly as before keeps its reading (`ProcessDocumentPage` matches crops by content), and `keptLines` (old line id => new line id) carries what was typed on it, also for a line with the same outline in the same cell that was read again (a tilted page's first re-read cuts a few pixels differently, because the first read cut with the straightened markers and saved the snapped ones). On a development PC the worker runs `queue:listen`, so a change to the job is picked up by the next page; a `queue:work` worker (Docker, production) needs `php artisan queue:restart` (or the container restarted). When markers moved, queuing asks first in a window listing the fields that will be scanned again, page by page (`confirmRealignChanges`; **Keep aligning** goes back); nothing moved, it goes straight back. Review & Export cells typed for the record are cleared only when its row lines moved (the window says so). Once queued, only that record's pages are read, and the record opens again. After a resume (no file in the browser) Re-align needs no file: Align draws each page from the server's copy (`documents.pages.image`) with the markers it was read with (`item.serverCopy`), and queuing it sends `scan_from_page` so the server copies the original it kept to the new page (`DocumentPageController::workspaceScanOf` / `copyWorkspaceScan`; 422 if that original is gone, then the file is asked for and Re-align goes on once it is picked). The resume offer counts pages waiting to be re-aligned (`realigning` in `ScanBatchController::openBatchesFor`). Every record goes to Check & Save → **Save & next**, which does not save it yet: after the same checks Save does, the record is **Done** (`approveBatchRecord`; `item.approved` keeps the answers to Continue anyway / Save again, kept on the server in the page's flags, its values in the batch draft), stays open to change from the queue list, and the next record to check opens. Nothing reaches the Saved Records until **Save & finish batch** (the last record's button), which saves every Done record one after another through the usual `submitRecord` (`finishBatchSave`, `finalBatchSave`); a record that cannot be saved stops it there with its message and stays Done. The bar's progress line (`batchQueueProgress*`) fills as records become Done; while Save & finish batch saves them, a green line fills over it (`savedPct` in `renderBatchQueueBanner`) and the bar says "Saving record 2 of 4 · 1 saved"; it fills to the end ("All 4 records saved") before the summary card shows. Save & next turns its button into a loading circle while the record's draft is kept on the server, then the bar moves, then the next record opens (the circle stays until it has). **Check & Save** (since 2026-11-28) is Verify and Review & Export made one step: Verify's field list is still built (`renderVerifyRows`, hidden) and is the table's source, but after reading (`openBatchVerifyItem`, the single-scan read) `openReview({ switching: true })` opens the table at once. Every person is in the table; a value whose field is not ticked shows greyed (`isUnverified`), and a row with nothing ticked or typed is left out of what is saved and downloaded (`isRowLeftOut` → `reviewRowKept`; `fieldRows`, `exportTable`, `firstFieldIssue` skip it). **Space** on picked cells ticks their fields (`onToggle` → `checkReviewCells` → `verifyFields`) and moves down; editing ticks as before; **Check all** is `setAllVerified`. A value read below the confidence threshold and not ticked is filled light orange (`is-low`; the panel's border turns orange too). The picked cell's name, reading, confidence and Checked pill show above the table (`renderReviewInspector`, `onActive`); the crop, Adjust outline and Delete crop are not offered there, only Verify's **Draw again** (clicked through) for a crop deleted earlier. Add missed field, Delete crop, Adjust outline and Group fields all end in `rebuildVerifyLines`, which redraws the table (`rebuildReviewTable`). Save warns once about values still unchecked (`uncheckedReviewValues`, `reviewSaveUnchecked`). **Back to Align** replaces Back to verify (batch: **Re-align**, `setUpRealign('review')`); the resume offer says "left on Check & Save" (`ScanBatchController::leftOn`). A record that should not be saved (a blank page, a cover) is taken out of the batch with its × in the queue list, and the batch goes on. A page of the open record in the queue list slides the view to that page. The batch ends on a summary card in step 4's place (`showBatchSummary`: the scan, the table, the queue bar and Cancel are put away, and every step shows its tick) listing each record (file, pages, rows, Saved/Rejected/Skipped, **View**). Its **Download all** was taken out on 2026-11-27: saved records are downloaded from Saved Records (ticked, all matching, or a book; section 4). The batch is kept on the server as it is worked on (`scan_batches`, `scan_batch_pages`, `scan_batch_drafts`; routes `documents.batches.*`, each change carrying the batch's version, so another tab's older copy gets 409): opening the workspace again offers to **Resume** it, and the files of pages not queued yet are picked again and matched by fingerprint. Older unfinished batches of the same type are offered under it, each with its own **Resume it**. Leaving (Keep for later, or closing the tab) lets the batch go (`documents.batches.release`, sent with `sendBeacon` on `pagehide`), so resuming it soon in another tab does not warn about the old one. Once every page is queued, a queued page moved in Align shows **Update Queued Document** again (`item.queuedGrid`), so the change is not lost to Scan all. The batch's questions use the app's own window (`askInApp` / `tellInApp`), not the browser's boxes. Cancel asks **Keep for later** or **Discard batch**. Queued originals wait in `storage/app/private/documents/workspace/<batch>/` until their record is saved; `documents:prune-pages` keeps an open batch's pages for `CRMS_SCAN_BATCH_KEEP_DAYS` (default 7) and removes discarded and expired batches with their pages and files. See `docs/MULTI-PAGE-PDF-BATCH-NOTE.md` and `docs/BATCH-IMPROVEMENT-PLAN.md`.
- **Already Saved?**: When a page is read, Verify checks whether its values match a record already in the archive and, if so, asks (**Already saved?**, with a link to that record) instead of refusing it. **Continue anyway** verifies and saves it as usual. A register page whose Book No. and Page No. are already saved is refused when it is saved (below).
- **Review & Export (step 4)**: After Verify, the scan screen's fourth step shows the document as a **records table**: one row per person, one column per field (page 1 then page 2), with the scan beside it, half and half (drag the bar between them; double-click for 50/50). Click or type in a cell to edit it, and the scan glides in to 700% on the cell's writing (or keeps a closer zoom set by hand; the view goes to 1000%, and each zoom step grows with the zoom), level with its row (`REVIEW_CELL_ZOOM`). Drag down a column to pick several cells and type one value into them all, paste a list or an Excel block to fill down, and <kbd>Ctrl</kbd>+<kbd>Z</kbd> / <kbd>Ctrl</kbd>+<kbd>Y</kbd> to undo and redo. Columns resize by dragging their header edge (double-click auto-fits). Double-click a header or row number to rename it in the download. Empty cells are yellow and invalid ones red. **Download** gives the table as CSV or Excel (`.xlsx`, written in the browser by `write-excel-file`, loaded only when asked for). A cell typed where nothing was read is saved as a new field named `Column · row N`. **Save record** submits the record with the table's values. The **Shortcuts** menu lists every key, Windows and Mac (`resources/js/review-table.js`, `records/partials/review-shortcuts.blade.php`).
- **Book No. and Page No. (Document Reference)**: The Align step's side panel asks for both, required, digits only (`book_no`, `page_no` on `documents.store`; the book box offers the books already saved). Once both are typed, `documents.identify-reference` says whether that page of that book already has rows in the type's register table ("Already saved", with the record), and in a batch the workspace refuses a book and page that another record of the batch uses. Both pages of a spread share one page number. Saving refuses a book and page that is saved (`DocumentScanController::refuseSavedPages`), and asks again inside the save's transaction with the document type's row locked (`lockForUpdate`), so two tabs saving the same page at the same moment cannot both pass; an edit of a saved record does the same (`RecordReviewController::refuseOtherRecordsPages`). A register number may repeat on a page: the books have repeats (`2026_11_27_000300_allow_repeated_register_numbers` dropped the unique key).
- **Register Tables (Birth, Death, Marriage)**: For the three built-in types, step 4's columns are the register table's own fields in a fixed order (`App\Support\RegistryFields::for`), and saving writes each row into `birth_records`, `death_records` or `marriage_records`, linked to the record by `civil_record_id`. Every row is checked on the server (`RegistryFields::checkedRows`, "Row 06: …" messages): `name` (marriage: `husband_name` and `wife_name`), `book_no`, `page_no` and `reg_no` are required; book, page and ages are digits; dates are saved as YYYY-MM-DD (`RegistryFields::isoDate`, the same rules as `toIsoDate` in `resources/js/value-types.js`: a two-digit year is read against the entry's registration year, and a one-digit misread is repaired from the page's usual month and shown red); `attendant`, `corpse_disposal` and `ceremony_type` take a fixed list, and `late_registration` is true or false. Those four are always typed by hand. **Columns → fields** says which scanned column fills each field (a column named like a field fills it by itself) and is kept on the layout at once (`PUT documents/field-maps`, `document_templates.field_map`, audit `template.field_map_changed`). In the marriage book the wife's fields come from the second line of the husband's column (`RegistryFields::pairs`). The book download uses these rows. `php artisan crms:normalize-dates` (with `--dry-run` first) rewrites dates saved before 2026-11-25. Custom types have no register table: their step 4 is the layout's fields.
- **Human-in-the-Loop Enforcement**: Only explicitly verified fields are committed to the permanent record upon submission.

### 2. Handwritten Line Detection (Detect)
- **Hidden since 2026-11-25**: the Align step's **Smoke test scan** button (formerly **Detect fields and ink**) is hidden (`hidden` on `#detectBtn`, commit `dd3a44b`), so the Detect-only tools in this section (adjusting line crops before reading, Delete line, Add line) are not reachable; the code still works if the button is shown again. Outlines are fixed in Verify instead (Adjust outline, Delete crop and Draw again, Add missed field). The parts about how lines are found apply to every Scan with OCR.
- **Per-Document Detect**: In the Align step, **Detect fields and ink** straightens a tilted page, fits the template's ledger columns to where this page actually printed them, takes the row lines from the page (as Snap to table does, unless Staff set the rows by hand), and outlines every handwritten line before anything is read. Every document can sit at a different position, scale and tilt, and have its own number of rows.
- **Detect Keeps a Placed Grid (since 2026-12-01)**: A grid placed on the page by **Snap to table** or **Manual outline** (adjusted by hand since or not) is sent with `keep_grid`, and Detect then reads it exactly as Scan does (`_detect_kept_grid` → `outline_page`: a tilted grid has its page straightened by the grid's own tilt, the bent lines carried along) instead of fitting it again, which drew straight lines over a curled page (40 px of curl: 66 of 84 test words in the wrong row before, none after). The Align step keeps its grid on screen, bends and all, moved onto the straightened page (`straightenedGrid` in `ledger-grid.js`); Scan's own straightened page does the same. Whether a grid was placed (`gridPlaced`) goes with undo, each page of a file, batch pages and the pair's other page; a grid set afresh (template, another page's, Reset) is fitted as before. The Smoke test scan button is still hidden (above): this matters when it is shown again.
- **Outlines, Not Rectangles**: Each line gets a polygon traced around its own strokes, so capitals and tails that cross a printed rule stay with their line and a neighbour's ink stays out. TrOCR reads a masked crop along that outline.
- **Drawn Boxes Split into Lines**: A rectangle field drawn over a handwritten list is split into one outlined field per written line ("Diseases · line 1", "· line 2", ...), and Verify heads each one with its number. **Both buttons cut a page the same way**: Scan with OCR does this whether or not Detect ran first, because TrOCR reads one line at a time and a whole box of eight diseases came back empty. A box the detector finds no writing in stays one crop of the box, as it always was. A layout of plain boxes therefore now runs line detection on its first scan (about 15 s on a small crop, 25 s on a register page); scanning the same page again reuses that work.
- **Adjust Line Crops Before Reading**: After Detect, every outline shows on the page, and the **Adjust line crops** switch makes them clickable (the field markers lock meanwhile). Clicking a line brings its card into view in the side panel, showing a live preview of the crop TrOCR will read. Three ways to change it: **Stretch** by its eight handles (and grow or shrink with <kbd>+</kbd>/<kbd>−</kbd>), **Points** to drag the outline's own corners (drag the dot between two corners to add one, <kbd>Delete</kbd> or double-click to remove one), or **Draw** a new outline with as many clicked points as needed, or by tracing round the writing (close on the first point, by double-clicking, with <kbd>Enter</kbd>, or by tracing back to the start; <kbd>Esc</kbd> cancels). <kbd>Ctrl</kbd>+<kbd>Z</kbd> / <kbd>Ctrl</kbd>+<kbd>Y</kbd> undo and redo every outline change (while drawing, <kbd>Ctrl</kbd>+<kbd>Z</kbd> takes back the last point). Step through lines with <kbd>Tab</kbd>, and **Reset line** goes back to Kraken's outline. Changes stay in the browser until **Save crop** (<kbd>Ctrl</kbd>+<kbd>S</kbd>) re-crops that line on the server (not read); **Discard** goes back to the last saved outline. Unsaved lines are outlined in orange dashes, saved adjustments are marked ✎, and Scan with OCR reads the saved crops, offering first to save any line still unsaved. **Delete line** (or the <kbd>Delete</kbd> key, where no outline corner is picked) removes a line outright - a stray mark the detector took for writing, or a wrongly split word - so it is never scanned or submitted, and moves on to the line that took its place, so a run of bad lines is cleared one after another. It is undone by <kbd>Ctrl</kbd>+<kbd>Z</kbd> like any other change: the line and its crop are kept on the server until the page is outlined again, and put back exactly where they were. **Add line** draws one the detector missed: click round the writing (or trace it) and close the outline, and it is cropped and placed in its ledger cell, or in the drawn box it sits inside, as the last of that box's lines; <kbd>Ctrl</kbd>+<kbd>Z</kbd> takes it away again. Both only while the page still holds Detect's result, before it is read.
- **Moving a Marker After Detect**: Detect's outlines belong to the markers and row lines as Detect placed them, so moving, resizing or snapping a marker, or changing a row line, sets the result aside: the outlines hide, and Scan with OCR outlines the page afresh from the new markers. <kbd>Ctrl</kbd>+<kbd>Z</kbd> back to Detect's markers brings the result back, line adjustments (saved or not) included. To keep the new markers instead, run Detect again.
- **No Duplicate File Check**: Files are not checked for copies or for pages saved before: every file and page is queued and saved as it is, and saving a page of a file saved before is not refused. (The account setting that switched a check on, `users.duplicate_file_check`, was taken out, with its column.) Each record still keeps its file's name, page and SHA-256 fingerprint (`source_hash`), so a batch can be resumed without picking its files again.
- **Outlining Again Reuses What Detect Found**: Finding the lines is nearly all of a page's work and depends only on the pixels, not on the markers, so it is kept beside the page under a fingerprint of the image. Scanning after a marker moved sends only the markers - the page is already on the server, already straightened - and outlines it again from the lines Detect found: measured 15.5 s → **0.4 s** on a small crop and 48.5 s → **4.8 s** on a register page, with no second upload. A page that was straightened or replaced has a different fingerprint and is detected afresh. Every line is worked out again from the new markers, so adjusted outlines cannot come with it; Staff are asked first.
- **Cancel**: The progress window's **Cancel** stops a Detect or Scan at once: a running detector is stopped within half a second, and a read stops before its next batch of 40 lines, so the next page does not wait behind it. Cancelling the read of a Detect result keeps that result; any other cancelled page is discarded.
- **Review Flags**: Lines between two ruled rows (`no_row`) or sharing a cell (`shared_cell`) are marked **Needs review** in Verify's field list, with a sentence saying what to check, and counted in the review total. On the page they are outlined like every other line, since every line is reviewed in the list anyway. A reviewer can redraw an outline; only that line is re-cropped and re-read.
- **Your Markers Decide the Rows**: Evenly ruled rows repeat, so a grid slid one row up or down matches the printed rules exactly as well as the right one. Scan with OCR therefore keeps the table's first row line within half a row of where you put it (and lets the row spacing stretch by up to 10% about that line, for a page scanned at another scale). It never jumps a whole row on its own. Detect and Snap to table can carry far-off markers onto the table, and Detect says how many rows it moved the grid.
- **A Ledger Marker on Free Text**: If a ledger template's column is placed over writing that does not sit in its rows (a list of diseases under the register's 22-row template), Detect and Scan with OCR read that column as free text, line by line ("Remarks · line 1", "· line 2", ...), exactly as an added field is, instead of forcing every line into one of the template's rows. The test is scale-free: on every real ledger page the baselines sit at the same height within their rows and one row apart; on free text they do not. Staff are told in the Detect summary.
- **Grid Notes**: When the grid may be wrong, the Detect summary and the top of Verify say so, in plain words, and change nothing: **rows that differ a lot in height** from the template's (a header taken for a row, a rule the page lacks), **written lines below the last row** (more rows than the grid, and those are not read: Snap to table, or **Add row**, puts them in), **written lines in a row-sized band above the first row** (a taller band is a header and stays quiet), and **Detect moved the grid N rows**. The page's row lines are also cut at the page's edge, so a template with more rows than the page never leaves a marker running past it.
- **Training Export**: `php artisan crms:export-training` writes verified crops and their corrected text as a TrOCR training CSV (`file_name, text, doc_id, column, row`). With `--test-set=<name>` it writes them instead as a local test set in `ml/datasets/<name>/` that `ml/test_finetuned.py` can score (see "Scoring on real ledger lines" in the OCR section).

### 3. Dynamic Document Template Builder & Type Management
- **Visual Template Designer**: Create and publish document layouts with real-time coordinate calibration.
- **Any Paper Size**: There is no paper size or orientation to set. Markers are saved as fractions of the page, so they land on every scan's own shape: Letter, Long bond, Legal, A4, A3 or any other size, wide or tall. The builder draws on the sample's own page (without a sample, on a wide Short / Letter sheet) and saves that page's shape (`page_ratio`, width : height). The server uses it to check that tilted markers stay on the page, and the Align step uses it to tell Staff when a scan looks **sideways** (tall where the layout's pages are wide, or the other way round). A PDF with more than one page is read from page 1 only; the builder and the Align step both say so.
- **Sample Document Upload**: Direct upload of a PDF, PNG, JPG, WEBP or BMP sample, rendered with PDF.js for canvas alignment.
- **Custom Document Types**: Super Admins can define custom certificate classifications with distinct icons, validation rules, and active states.
- **Archiving a Document Type**: A type that is no longer used can be archived from its menu in the Template Builder (**Archive (hide it)**). It can no longer start a scan of it, and the builder stops offering new layouts for it, but its records and layouts are kept. A scan Staff already started can still be submitted, so no work is lost. The type stays in the list marked **Archived**, with **Restore for Staff** to bring it back. Archiving and restoring are written to the audit log.
- **Field Settings**: Select a field or ledger column to set what it **holds** (the person's name or the entry number, one of each per person), its **value** (text, a date, a number, or one of a list of choices), a **hint** for Staff, and whether it is **required**. Verify and the records archive use these. They replace the one layout the code used to know by heart (an 11-column birth register whose third column was the child's name). The existing birth ledger's entry-number and child's-name columns were marked when the settings came in.
- **Layouts in Use Keep Their Versions**: A layout that is published, or that records or unsubmitted pages were read with, is never changed in place. Saving changed markers, row lines or field settings makes a **new version**, so every record keeps the layout it was read with. **Save as new draft** leaves the published one live; **Save & publish new version** swaps it in. Its name, notes and sample only describe it and are saved in place. The editor says when a layout is in use. A save made from an older copy of the editor (another admin saved in between) is refused rather than overwriting the newer version. **Duplicate** in the template library makes a draft copy, sample included.
- **Layouts Records Use Cannot Be Deleted**: Deleting a layout that any record was read with is refused ("This layout was used by N records…"), and the template library explains why instead of offering the delete, so every record keeps pointing at its layout. Pages still in progress do not block a delete; they are only unlinked, then pruned.
- **Ledger Grid Tools**: Moving or stretching the columns as a table carries their row lines along, exactly as the Align step does, and columns sitting on the first and last row line follow those lines. Each row line has a grip on the table's left and right edges, drawn by the same code as the Align step (`row-lines.js`); only the grips take the pointer, so a column under a line can still be dragged. Drag a grip to move its line, or click it and nudge with the arrow keys (<kbd>Shift</kbd>: 10 px) or press <kbd>Delete</kbd> to remove it (a double-click on a grip does nothing, so a quick second click while adjusting never deletes a line). <kbd>Shift</kbd>+drag moves every line. **+** puts a line under the selected one, **−** removes it, and typing a row count and pressing <kbd>Enter</kbd> spaces that many rows evenly between the first and last line. Once a sample is open, markers move freely and their edges snap to its printed rules only with <kbd>Alt</kbd> held; row lines likewise move freely and snap to them only with <kbd>Alt</kbd>. Lines Detect guessed (below the last printed rule, or where a printed rule was too faint to find) are drawn amber until checked, and saving with amber lines asks first. Detect also turns the columns to the sample's tilt and leaves out lines below the table's frame. **Make selected fields** turns a column back into a field. Undo (<kbd>Ctrl</kbd>+<kbd>Z</kbd>) covers row lines as well as markers. As in the Align step, a row line has a small square on every column edge it crosses: dragging one up or down moves the line there (the other squares stay). Where two columns meet (edges within 0.4% of the page width, `JOIN`), one square moves both columns' ends together, so the line is never drawn apart at a column edge; the scan reads one point there anyway (`PathRule` takes the middle of two heights at one x). The table's own two ends have one too, just inside the line's grip; the grip follows its bent end. <kbd>Shift</kbd>+drag on a square moves it on every line by the same amount (each kept between its neighbours): for a column whose printed rules are worn away, where Snap to table leaves every line a little off. A double-click on a line inside a column adds a round point there (at most 4 per column, `MAX_BEND_POINTS`) to curve the line round a capital or a tail; a double-click on the point takes it away. Only the squares of the selected line and of the line under the pointer show (`updateShown`), so they do not cover the writing. A square clicked stays picked (ringed): <kbd>↑</kbd>/<kbd>↓</kbd> nudge it 1 px (<kbd>Shift</kbd>: 10 px), <kbd>Delete</kbd> puts it back on the straight line (an added point goes) and <kbd>Esc</kbd> lets go of it. Every change is one undo step, reported through `onBendAll` in `row-lines.js`. These bends are saved with the layout (`ruled_bends`, per line each column's `[left, right]` shift, plus `[[t, dy], ...]` for added points with t across the column, cleaned to ±0.2 by `DocumentTemplateController`), and the Align step starts every page from them, along with the lines' lengths (`ruled_spans`); Reset there goes back to them. A bent line is sent to the scan as the points it is drawn through (`rowLinePaths` -> `ruled_paths`), and each crop is cut along it (`CLIP_TO_DRAWN_GRID`). **Sideways (since 2026-11-30)**: a square where two columns meet also slides sideways along its line, but only inside its columns (between the square before it on the line and the one after it, 10 px short of either; the table's own outer edges stay up/down only), and an added point slides anywhere in its column; <kbd>←</kbd>/<kbd>→</kbd> nudge a picked square. That moves the column's edge on that one row: the shift is the fourth entry of the line's bend for that column (`bends[i][c][3]` = `[left, right]`, page fractions within ±0.5, kept by `fitBends` and `DocumentTemplateController`). The row line goes through the moved square (`rowLinePaths`), and every edge moved this way is sent as the points it runs through (`column_edges`, one `[left, right]` per column, built by `columnEdgePaths`, checked in `GeometryInput`). The scan reads such an edge as drawn instead of snapping it to a printed rule (`_use_drawn_edges`: a `PathRule` of x over y), takes a line's column from it, and cuts each cell along it (`_clip_to_drawn_cell`); an edge nobody moved is snapped to the page's rule as before. Detect and Snap to table ignore `column_edges` (they refit the columns), as they ignore `ruled_paths`. An edge moved this way is drawn as a purple line through its squares (`row-line-layer--edges`, `renderPieces`), so the cell the scan cuts along can be seen; the column box's own dashed line stays where it was. A shift is kept relative to the column's box, so one made too big by narrowing or moving the column afterwards is brought back at every reader (`effectiveEdgeShifts` in `ledger-grid.js`: an edge that was moved is held back from passing its neighbour, one nobody moved never is), and the line never runs backwards. An added point is kept between the column's edges as they now run on that line, so it cannot be dragged out of sight. `tests/JavaScript/row-lines.test.js` runs the layer on a small fake page (no browser needed). Arrow keys also nudge selected markers.
- **Placing a Column in Align (since 2026-12-03)**: On a table, **+ Column** (type its name first) asks for the new column's four corners on the page, with Manual outline's own picker (`corner-picker.js`): one numbered dot per click, any order; dots are dragged; a double-click adds a dot, which joins the nearer of the left and right lines (a double-click on it, or <kbd>Delete</kbd>, removes it); nothing is added for you; <kbd>Enter</kbd> adds the column, <kbd>Esc</kbd> cancels, <kbd>Ctrl</kbd>+<kbd>Z</kbd> takes back a dot change. The column covers only the rows between its top and bottom dots (a row counts when its middle is inside them, give or take a quarter row), and the page says which when that is not all of them; a column shorter than the table by most of a row or more keeps those rows through the grid's tidy-up (`columnsOnLines`), in the Align step also when its top or bottom is dragged. Columns under the new one keep their wider side and meet it. The dots become sideways edge moves on every row line (`column_edges`), the table's outer edges included, so the scan cuts the cells along them. Adding, deleting or pasting a column keeps every row line's curve (`refitBends` in `ledger-grid.js`). Code: `resources/js/column-place.js`. The Template Builder places a column the same way when one is added to a table over an open sample (**Add field**, or a needed field's **+**); with no sample, and for a name still typed when the layout is saved, it goes where there is room.
- **Manual outline** (the button was "4 corners" until 2026-12-03; code comments still say so) **(since 2026-11-30, as the Align step's since 2026-12-01)**: For a sample whose rules **Detect** cannot read (worn faint, broken, curled near the spine), **Manual outline** beside Detect opens a bar and works as the Align step's **Manual outline** does (both use the same clicks; the builder's live in `resources/js/corner-picker.js`). Click the table's four corners (top-left and top-right of the first row, bottom-right and bottom-left of the last; any order works); the area between them lights up and each dot can be dragged. With all four down, double-click the outline to add a dot where the page curls (up to 40; double-click one, or select it and press <kbd>Delete</kbd>, to take it away); **Start over** clears the dots. **Rows** starts on *Auto* (counted on the sample between the corners, `flex_grid.count_rows`) or takes a typed number; **Columns** starts at the layout's column count, or what the sample's printed rules between the corners suggest. **Fit grid** (or <kbd>Enter</kbd>) sends it: the server (`templates.grid-from-corners` → `builder_corners` / `corners_grid` in `line_markers.py` → `grid_from_corners` in `flex_grid.py`) finds the column edges between the corners where the line evidence peaks, starts the rows evenly spaced and bent through the dots, and bends the whole grid onto the page as Snap to table does, its frame kept on the outline as clicked (`keep_to_outline`). The columns, row lines, each line's tilt and bends come back as one undo step, faint lines are shown amber, and a note under the bar says how many rows were counted. When the page already has as many columns as typed, those columns are kept (names, settings, and the gaps where printed columns are left out) and only bent onto the page; the bar then names the first and last column to click the corners of. <kbd>Esc</kbd> or **Cancel** stops; Detect, another sample, or the other page also lets the corners go. The sample image is deleted straight after.
- **Detect from Sample, Bent (since 2026-12-01)**: **Detect from sample** asks `templates.detect-grid` with `flex=1` (`grid --flex` → `sample_grid` in `line_markers.py`): the table the printed rules show (`detect_grid`, `_layout_from_page`) is then bent onto the sample as Snap to table bends a staff page's grid (`flex_snap`), and put on as **Manual outline** puts its grid (one undo step; columns already there keep their names). About 2.4 s instead of 0.9 s on a register sample; the printed lines asked for as a sample opens go without it. When no table can be bent, the straight suggestion is used as before. It bends the columns `detect_grid` finds: on a page curled steeply at the spine that can miss the outermost columns there (add them, or use **Manual outline**).
- **Manual outline in Align (since 2026-11-30)**: When **Snap to table** cannot find the table on a staff page, **Manual outline** beside it opens a bar above the page. Click the table's four corners (top-left and top-right of the first row, then the bottom ones of the last row, in any order); the area between them lights up and each dot can be dragged. **Rows** starts at the markers' own count (another number spreads that many rows evenly). **Fit grid** (or Enter) posts the corners to `documents.pages.snap` (`corners`, `rows`), which runs `line_markers.py snap --corners` (`corners_snap`): the layout's own columns, names, gaps and fields are bent onto the page from the corners with `flex_grid.fit_grid(corners=...)`, and the answer is applied exactly like Snap (one undo step). Esc cancels; page turns and leaving Align cancel too.
- **Manual outline stays open (since 2026-12-03)**: after **Fit grid** / **Set scan area** the bar and dots stay, so a dot can be dragged and the grid fitted again; **Cancel** then reads **Done** (also <kbd>Esc</kbd>). The outline last drawn on each page is remembered until the page is reloaded; **Start over** forgets it. **Snap to table**, **Reset** and **Scan** close it. <kbd>Enter</kbd> typed in a name box beside the page keeps its own meaning. Still one grid per page: each fit replaces it. <kbd>Ctrl</kbd>+<kbd>Z</kbd> while the outline is up takes back its last change: a dot placed, moved, added or removed, **Start over**, or a grid fitted from it; with nothing of the outline left to take back, it is the page’s usual undo. There is no redo. Where this differs from the entries above, this one holds.
- **Sharper PDF Pages (since 2026-11-30)**: A PDF page is drawn as sharp as the scan inside it (`pdfRenderScale` in `field-marker.js`): at least 2× its size in points, up to 3,200 px on its longer side. It used to be drawn at 2×, which halved a 300-dpi scan. Kraken took the same time on a 2,803-px page as on a 2,016-px one.
- **Grid Checks**: The ledger card lists what is wrong while you work. Row lines outside the columns, or almost on top of each other, stop the save, and the server refuses them too. A column that spans other rows than the rest is a warning. A field that covers the middle of ledger cells is reported (**Select them** / **Remove them**), because line detection would read that handwriting as the field and the rows would lose those cells; saving asks first. A tilted marker whose corner leaves the page is refused. Publishing needs a sample, real column names (no "Column 3") and a column or field that holds the person's name; the Publish window lists what is missing, and the server checks the same.
- **Unsaved Changes**: Leaving the builder with unsaved changes (closing the tab, going back, following a link) asks first.

### 4. Record Archival & Edits in Review & Export
- **Locked Records**: Once verified and submitted, a record's values change in one place only, its Review & Export page, and every change is logged.
- **Edit in Review & Export**: On a record, **Edit in Review & Export** (`GET records/{record}/review`) opens the same records table as the scan's step 4, beside the record's scan. Change cells, fill cells where nothing was read, and **Save changes** writes the changed values at once (`RecordReviewController`, `PATCH records/{record}/review`). Each save is one Audit Log entry, `record.edited`, with every old and new value. The record page shows **Edit history** (each save, who, when and what changed, with a link to the Audit Log), "Edited 2 days ago" under each changed value, and an **Edited after saving** count.
- **Change Requests Removed (2026-11-15)**: Correct record, the **Corrections** page and the `change_requests` / `change_request_items` tables are gone; the migration `2026_11_15_000100_drop_change_requests_tables` drops the tables, and their rows are **not** restored on rollback. Old `change_request.*` and `record.corrected` entries stay in the Audit Log.
- **Tick and Download (Saved Records)**: Each row has a tick box; ticks are kept from page to page in `sessionStorage` (`crms-records-selected`) until **Clear**. **Download N ticked** sends `ids[]`; **Download all N** / **Download these N** sends `all=1` with the page's filters (`data-filters`: q, type, book, batch, from, to). Both call `GET records/export` (`RecordController::export`, JSON: each record's table as `App\Services\RecordCsv::table` gives it, one row per person, edits included), at most `RecordController::EXPORT_LIMIT` (1,000) records, one `record.exported` audit entry listing the ids. The browser joins the tables by column name (`fetchRecordTables` → `downloadRecordTables` / `joinTables` in `review-table.js`): one CSV, or one Excel file with an "All records" sheet plus a sheet per record for up to 50. Removed 2026-11-26 and brought back 2026-12-01. A record's own Download CSV (`records.csv`), `SimpleXlsx` and the batch's `combineTables` stay removed.
- **Auditable Edits**: Every value a save changes or adds is kept in the `record.edited` entry, old and new, so nothing is lost. A save that changes nothing writes no entry. The Save button disables after the first click.
- **The Record Shows the Page That Was Read**: A submitted record keeps the page image its boxes were measured on (straightened, when Detect straightened a tilted page) and draws its value boxes on it, so each box sits on its handwriting. (Drawn over the original upload instead, a 3° tilt put the boxes about one line off.) **Open full size** still opens the original upload, and records submitted before this change keep showing their upload.
- **Saved Records Search & Filters**: Search by any verified value or by the file a record was scanned from, and filter by document type, by the **batch** that saved it (`batch`, via `scan_batch_pages.record_id`), and by submission date (`batch=single` is the records saved one file at a time since batches are kept; older ones cannot be told, so the **Source** column shows "—" for them). The filters, the search, the pages of results and a row's Batch link load into the page in place (`#recordsFilterCard` / `#recordsResults` are swapped from a fetch of the same address, the address bar follows with `pushState`, Back works; on a failed fetch the page loads the usual way); the lists and dates filter as soon as they change. Each row names a register page by its file and pages, with how many people and its first column's first and last value ("1978-0001 to 1978-0020", same page only); a single certificate keeps its name, with its file under it (`RecordController::listDetails`). The name opens the record (no View button), the time is shown with the date, a long type name ends in "…", and only a record that is not locked is marked. A bad filter from an edited URL (an impossible date, a list where one value belongs) is left out with a message under it, instead of an error page.
- **Book Filter and Download Book N CSV**: Picking Birth, Death or Marriage in the Type filter shows a **Book** filter (`book`, the book numbers in that type's register table; "No books saved yet", disabled, when there are none). A book picked lists that book's records, and the results card offers **Download Book N CSV** (`GET records/books/download?type=…&book_no=…`, `RecordController::downloadBook`). The type and book are picked only there: the separate "Download one book as CSV" card, which repeated both pickers, was removed on 2026-12-01. Each row of a register type's record says its book ("· Book 12"), or **Not in a book** for one saved before the register tables existed (`books` in `listDetails`). The download is one UTF-8 CSV with a byte-order mark, one row per register entry, sorted by page and then register number as numbers, with the register's columns in their fixed order. Text is in capitals, dates YYYY-MM-DD, `late_registration` 1 or 0, and formula-like cells are guarded. Each download is one `record.exported` audit entry.
- **One Record Status**: Every record is saved as **Submitted**, and therefore locked, the moment it is submitted. The unused "Draft" status was removed.

### 5. OCR Model Management & Benchmark Provenance
- **Multi-Model Registry**: Live model scanning from `ml/models/`, support for custom checkpoints and the baseline `microsoft/trocr-base-handwritten`.
- **Benchmark Provenance Radar**: Visualizes Character Error Rate (CER), Word Error Rate (WER), and Exact Match metrics strictly from locked test-split reports (`evaluation-report.json`) verified against model weight SHA-256 hashes. CRMS never fabricates benchmark statistics from operational scans.
- **Base Model Comparison**: The base model gets benchmark figures too, when `ml/models/base/` holds its own `evaluation-report.json`, so the OCR Workspace and the Dashboard can compare the active model with the unmodified Microsoft model.
- **One Active Model**: Every scan reads with the model activated in the Models panel. (The old "Staff may choose the model" setting and its `ocr_settings.allow_staff_model_choice` column were removed on 2026-11-11.)

### 6. Tamper-Evident Audit Trail
- **Append-Only Logging**: Comprehensive activity logs recording actor ID, name, IP address, user agent, action verb, and before/after diffs.
- **Automatic Secret Redaction**: Sensitive attributes (passwords, tokens, credentials) are stripped before persistence.

### 7. Analytics & Administrative Oversight
- **One Dashboard**: KPI summaries, digitisation volume and trend, document type distribution, OCR quality (average confidence, correction rate, fields below the confidence threshold), a **Processing** panel, an **Edits after saving** panel (Review & Export saves in the period, records edited, fields changed, counted from `record.edited` audit entries, with **All edits** opening them in the Audit Log), **Recent changes**, and an OCR performance radar comparing the active model with the base model (labelled with the test set it was scored on, because those scores are not accuracy on real scans; OCR Quality is that).
- **Processing**: how many Detect and Scan runs finished, failed or were cancelled, the average time of each, and TrOCR's reading speed in milliseconds per line. These come from the `page_runs` table, which `ProcessDocumentPage` writes to for every run (mode, outcome, total time, reading time, line count, model). It exists because a cancelled page is deleted at once and every other unsubmitted page after a day, so `document_pages` cannot be counted later. It holds no document text or images. Runs before the table existed are not counted, and a failed run has no time (the worker cannot say how long it ran).
- **A Reporting Period per Panel**: Each dashboard panel (volume and trend, OCR quality, corrections, processing) has its own period: the last 30 days, the last 90 days, the last 12 months (the default, in whole calendar months), or custom dates. The trend compares a period with the one of the same length before it. A bad period in an edited URL shows a message on that panel and the default period, instead of an error page.
- **Philippine Time Everywhere**: Times are stored in UTC and shown in `CRMS_REPORTING_TIMEZONE` (default `Asia/Manila`) on every page and in the CSV export, through one helper (`App\Support\LocalTime`). The date filters on Saved Records and the Audit Log both use Philippine days, so a record submitted at 7:30 AM on 2 October is found under 2 October.
- **Light List Pages**: The Saved Records list loads only what it shows (each record's title field), not every field of every record. With 15 register records of 242 fields each, it went from 3,651 loaded rows to 36.
- **Safe CSV Export**: A text cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading `'`, so Excel shows it as text instead of running it as a formula ("CSV injection"). Number columns are unchanged.
- **Light, Dark or System Colour Mode**: The picker in the top bar (sun, moon or screen icon) switches every page. **System** follows the operating system's setting. The choice is saved in that browser and applied before the page first paints, so there is no flash of the wrong colours; charts and canvases redraw in the new colours.
- **One Account**: No sign-up page and no user management. The account chooses its own password at the first sign-in, can change its name and username **once** in **Account Settings → Your details** (then they are locked), and makes its one-time **recovery codes** there. A forgotten password is reset on the sign-in page with a recovery code (**Forgot password?**), or with `php artisan crms:reset-password`.

---

## One Account (Super Admin)

The client runs CRMS on one offline PC with one account, the Super Admin. The Staff and Admin roles, the User Accounts page, change-request approval, account deactivation and the demo logins were removed on 2026-11-11 (`docs/SUPER-ADMIN-ONLY-PLAN.md`).

- **No roles, no permissions**: the `roles` table and `users.role_id` were dropped on 2026-11-29 (`2026_11_29_000200_drop_roles`), with `RoleSlug`, `Role` and `AuthServiceProvider`. Routes need only `auth` (and the password and two-factor checks); there are no `can:` or `@can` checks, and the sidebar (`app/Support/Navigation.php`) shows every page.
- **Tests**: `tests/Feature/CapabilityMatrixTest.php` checks that the account opens every page, a guest is sent to sign in, no route checks a permission, and `/users` and `/analytics` give Not Found.
- **The account**: no seeder makes it, so there is no default password. While the `users` table is empty, `EnsureSetupIsDone` (web group, ahead of `auth`) sends every page to **Set up CRMS** (`SetupController`, `/setup`), where the Super Admin types their own name, username and password once; then the page only redirects to sign-in. By default it opens only on the CRMS computer itself (`FirstRunSetup::allowedFrom`: client `127.0.0.1`/`::1`, or the client address equals the server's own, i.e. `https://<server IP>` opened on the server PC), so another PC on the LAN cannot claim the account first. `CRMS_SETUP_LOCAL_ONLY=false` turns that off (Docker does, because its port is published on `127.0.0.1` only). Audit: `user.created`. `php artisan crms:reset-password` gives it a new temporary password, printed once, and asks for a new one at the next sign-in.
- **Old data**: the migration `2026_11_11_000200_remove_staff_and_admin_accounts` moved the other accounts' records and change requests to the Super Admin and deleted those accounts. Audit Log entries keep the person's name (`actor_name`). Entries from before 2026-11-29 also keep their role (`actor_role`); new entries leave it empty.
- **Two-factor sign-in** (required; `TwoFactorChallengeController`, `TwoFactorSetupController`, `App\Services\TwoFactor`, `EnsureTwoFactorIsEnabled`): TOTP (RFC 6238) from an authenticator app, offline, via `pragmarx/google2fa`; the QR code is drawn locally with `bacon/bacon-qr-code`. A right password does not sign in: `LoginRequest` only checks it, and `SignIn::await` keeps the account in the session for 5 minutes while the code is asked (`two-factor.challenge`). The secret is stored encrypted (`encrypted` cast); `two_factor_last_step` stops a code being used twice (`User::useTwoFactorStep`, one conditional update, so not even two requests at once can use one code); 5 wrong codes pause the step for 15 minutes, each try counted before it is checked. There is no "remember me": every sign-in asks for the password and the code. `SignIn::complete` stamps the session (`App\Services\SessionStamp`: a keyed hash of the password hash and the stored authenticator key), and `EnsureSessionIsCurrent` signs out any browser whose stamp no longer matches, or that has none: changing or recovering the password, `crms:reset-password` and setting up a new phone sign out every other browser (audit `auth.session_ended`); the browser that made the change is stamped again. A recovery code works instead of the code. An account without a confirmed authenticator is held on `two-factor.setup` (after the forced password change). `crms:reset-password` and **Account Settings → Set up on a new phone** forget the authenticator. Sessions end after `CRMS_IDLE_MINUTES` (30) without use and `CRMS_SESSION_MAX_HOURS` (12) after signing in (`EnsureSessionIsCurrent`, with `resources/js/idle-signout.js` signing the screen out and warning a minute before). Background checks send `X-CRMS-Background: 1` and do not count as use (the OCR service status, the batch ping). Every response that sets no caching of its own gets `Cache-Control: no-store`; signing out sends `Clear-Site-Data: "cache"`, and the sign-in page deletes the batch files kept in IndexedDB. Typed passwords and codes are never flashed back into the session (`dontFlash` in `bootstrap/app.php`), and signing in gives a new CSRF token.
- **Password checks**: a wrong username and a wrong password get the same answer at sign-in (the audit log says which it was). Every form that asks for the current password (`App\Rules\CurrentPassword`: Account Settings and the forced password change) shares one limit per account: 5 wrong ones pause them all for 15 minutes. Audit: `auth.password_check_failed`.
- **Recovery codes** (`PasswordRecoveryController`, `User::generateRecoveryCodes`): **Account Settings → Recovery codes** (with the current password and the authenticator app's code, `App\Rules\CurrentTwoFactorCode`) makes 10 one-time codes of 10 characters (Crockford base32, e.g. `ABCDE-12345`; older 6-digit sets keep working until replaced, and Account Settings asks for a new set), shown once; the old set stops working. Only an HMAC-SHA256 of each unused code, keyed with `APP_KEY`, is stored in `users.recovery_codes`, so a new `APP_KEY` voids them all. **Forgot password?** on the sign-in page takes the username and a code (at most 5 wrong codes per username an hour, and the same answer for a wrong username or a wrong code), then gives 10 minutes to choose the new password; the code is crossed off then (under a row lock, so two requests cannot both use one code). `crms:reset-password` clears the recovery codes as well as the authenticator. The authenticator is not reset: `users.password_recovered_at` is set, and until a sign-in with the app's code clears it, the code step refuses recovery codes (`User::needsAppCode`), so recovery codes alone never replace both factors. Audit: `user.recovery_codes_generated`, `user.recovery_failed` (a wrong code for the account's username), `user.password_recovered`.
- **Name and username once**: the first save in **Your details** that changes them (it needs the current password) sets `users.details_locked_at`, and the form is locked after that. `php artisan crms:unlock-details` (audit `user.details_unlocked`) allows one more change.

---

## Project Directory Structure

```
crms-laravel-12/
├── .vscode/tasks.json                  # (local, gitignored) Kiro / VS Code tasks that start the four processes
├── app/                                # Core Laravel application logic
│   ├── Console/Commands/               # documents:prune-pages, crms:export-training, crms:reset-password, crms:unlock-details, crms:normalize-dates
│   ├── Enums/                          # DocumentType, RecordStatus, etc.
│   ├── Http/
│   │   ├── Controllers/                # Gated web controllers (Scan, Record, RecordReview, etc.)
│   │   ├── Middleware/                 # EnsurePasswordIsChanged
│   │   └── Requests/                   # Form validation request classes
│   ├── Jobs/                           # ProcessDocumentPage (Detect / outline / read)
│   ├── Models/                         # Eloquent models (CivilRecord, RecordField, DocumentPage, PageLine, AuditLog, etc.)
│   ├── Providers/                      # AppServiceProvider
│   ├── Services/                       # Business logic (AuditLogger, RecordCsv, RecordFieldGrouper, DashboardAnalytics, etc.)
│   │   ├── Lines/                      # LineMarkers (runs ml/line_markers.py), PageLineReader, GeometryInput
│   │   └── Ocr/                        # OcrClient (sends the service key), OcrModelManager, OcrUploadAuthorizer, EngineStatus
│   └── Support/                        # RegistryFields (register columns, checks, dates), CsvCell, LocalTime (Philippine time), Limits (450 fields), MarkerBounds, Navigation
├── bootstrap/                          # Application bootstrap and middleware pipeline configuration
├── config/                             # Configuration files (crms.php, services.php, database.php)
├── docker/                             # Docker images (see Running with Docker)
│   ├── app/                            # Dockerfile, php.ini, Kraken pins: website, queue worker, scheduler
│   ├── ocr/                            # Dockerfile + pins: the TrOCR service (CPU, or CUDA with the GPU add-on)
│   └── mysql/init/                     # Creates crms_test on the first start
├── docker-data/                        # (Docker only, gitignored) scans, crops, logs and database backups
├── docs/
│   ├── DEVELOPER-GUIDE.md              # This guide
│   ├── DOCKER-SETUP.md                 # Docker setup step by step, daily use, backups, troubleshooting
│   ├── SYSTEM-OVERVIEW.md              # The whole system in one document (for the manuscript)
│   ├── TRAINING-DATA.md                # What the AI model in use was trained and tested on
│   └── *-PLAN.md, *-NOTE.md            # Plans and notes behind recent work (batches, one account, layouts)
├── database/
│   ├── factories/                      # Model factories for testing
│   ├── migrations/                     # Database migrations (records, templates, audit logs, OCR)
├── finetuning-kaggle/
│   ├── trocr-finetuning-code.ipynb     # Fine-tuning from the base model, on Kaggle or a local GPU; writes both CRMS reports
│   ├── trocr-finetuning-from-model.ipynb # Continues a fine-tuned model on real samples (made the model in use, section 5d)
│   ├── trocr-sequential-finetuning.ipynb # Continues a fine-tuned model on new samples with replay (section 5b)
│   └── trocr-benchmark-models.ipynb    # Scores existing models on one test set (section 5c)
├── ml/                                 # Complete Python OCR & Machine Learning workspace
│   ├── api/
│   │   ├── main.py                     # FastAPI microservice (batched inference, health, service key, signed model uploads)
│   │   └── requirements.txt            # FastAPI microservice dependencies
│   ├── datasets/<name>/                # Training/validation/test images & manifest CSV (gitignored)
│   ├── models/                         # Fine-tuned model checkpoints (gitignored)
│   ├── evaluation-metrics/             # Evaluation charts, in base/ and finetuned/
│   ├── dataset_registry.py             # Dataset names, folders and label rules
│   ├── download_trocr.py               # Downloads Hugging Face base TrOCR weights
│   ├── hf_quiet.py                     # Hugging Face environment logging silencer
│   ├── line_markers.py                 # Deskew, template fit, line outlines and masked crops (Kraken)
│   ├── line_markers_service.py         # Optional line finder service: the same, with Kraken kept loaded (port 8002)
│   ├── metrics.py                      # CER / WER / Exact-Match computation and plot generators
│   ├── predict.py                      # Standalone CLI batch prediction tool
│   ├── regenerate_report.py            # Rewrites a model's evaluation-report.json from metrics you pass in (does not measure them)
│   ├── requirements.txt                # ML pipeline dependencies (PyTorch, Transformers, Pandas)
│   ├── requirements-kraken.txt         # Line-detection environment (ml/.venv-kraken)
│   ├── setup_kraken.ps1                # Builds ml/.venv-kraken
│   ├── test_finetuned.py               # CLI benchmark evaluator for fine-tuned models
│   ├── test_trocr.py                   # CLI benchmark evaluator for base model
│   ├── train_trocr.py                  # PyTorch TrOCR fine-tuning script
│   └── trocr_common.py                 # Shared model loading and confidence scoring (predict.py, test_finetuned.py, api/main.py)
├── OCR-REDESIGN-VERSIONS/              # Static HTML mockups of OCR Workspace redesigns (open index.html; not used by the app)
├── public/                             # Publicly accessible web root
│   └── vendor/pdfjs/                   # PDF.js worker, copied from node_modules on every build (gitignored)
├── resources/
│   ├── css/ & scss/                    # SNEAT theme & custom CRMS stylesheet rules
│   ├── js/                             # Interactive JS (Template Builder, Field Marker, Split View)
│   └── views/                          # Blade templates organized by domain
├── routes/
│   ├── console.php                     # Artisan console commands
│   └── web.php                         # Application route definitions and permission middleware
├── tests/                              # Automated test suites
│   ├── Feature/                        # PHPUnit feature test classes (RBAC, workflows, OCR)
│   ├── JavaScript/                     # Node.js test runner unit tests (controls, markers, SNEAT)
│   └── Python/                         # Line detection, OCR service key, batched reading, evaluation reports
├── tools/
│   ├── test-all.ps1                    # Runs every test suite; stops at the first failure
│   ├── copy-pdf-worker.mjs             # Copies the PDF.js worker into public/vendor/pdfjs (runs before build and dev)
│   └── subset-icons.mjs                # Builds and checks the Boxicons subset
├── serve.ps1                           # Starts the web app, queue worker, scheduler and OCR service (see Running)
├── docker-compose.yml                  # The five Docker containers (CPU, every computer)
├── docker-compose.gpu.yml              # Optional: lets the OCR container use an NVIDIA card
├── docker-start.ps1 / docker-start.sh  # Build and start in Docker, on the NVIDIA card when one works
├── .dockerignore                       # Keeps .env, records, models and Windows builds out of the images
├── vite.config.js                      # Vite asset bundler configuration
├── composer.json                       # PHP dependencies
└── package.json                        # Node.js frontend dependencies
```

---

## Prerequisites & Requirements

These are for the **manual setup** described below. With [Docker](../README.md#installation-docker), you need only Docker and Git.

Before setting up CRMS, ensure your environment meets the following requirements:

| Component | Minimum Version | Notes |
| :--- | :--- | :--- |
| **PHP** | 8.2+ | Extensions: `pdo_mysql`, `mbstring`, `fileinfo`, `openssl`, `curl`, `zip`, `gd` |
| **Composer** | 2.5+ | PHP package manager |
| **Node.js** | 20.x+ & npm 10+ | JavaScript runtime and asset compiler |
| **MySQL / MariaDB** | MySQL 8.0+ / MariaDB 10.4+ | InnoDB engine, utf8mb4 charset |
| **Python** | 3.10+ | Required for running the FastAPI OCR service and training |
| **PyTorch & CUDA** | PyTorch 2.6+ (CUDA 12.4 wheel optional) | Optional GPU acceleration for rapid TrOCR inference. On Windows, install the CUDA wheel first (see step 3) |
| **Kraken environment** | `ml/.venv-kraken` (kraken 7.1, CPU PyTorch 2.9+) | Line detection for Detect and ledger templates. Built by `ml\setup_kraken.ps1`; older rectangle-only templates work without it |

---

## Installation & Setup

### 1. Clone the Repository
```bash
git clone https://github.com/MiroLim999/crms-laravel-12.git
cd crms-laravel-12
```

### 2. Install PHP & Frontend Dependencies
```bash
composer install
npm install
```

### 3. Setup Python Virtual Environment & ML Dependencies
```bash
# Windows
python -m venv .venv
.venv\Scripts\activate

# Linux / macOS
python3 -m venv .venv
source .venv/bin/activate

# With an NVIDIA GPU, install the CUDA build of PyTorch FIRST (skip this line for CPU only)
pip install torch torchvision --index-url https://download.pytorch.org/whl/cu124

# Then everything else
pip install -r ml/requirements.txt -r ml/api/requirements.txt
```

> **PyTorch GPU Support**: On Windows, the default `torch` from PyPI is CPU-only. Installed without the line above, the OCR service still works but is very slow, and nothing warns you. Check with `python -c "import torch; print(torch.cuda.is_available())"`, which prints `True` when the GPU can be used; once the service runs, `/health` reports `"device": "cuda"`. Other CUDA versions are listed on [pytorch.org](https://pytorch.org/get-started/locally/).

#### Line-Detection Environment (Kraken)
Kraken needs a newer PyTorch than the TrOCR service, so it gets its own environment. The script uses [`uv`](https://docs.astral.sh/uv/). From the repository root:
```powershell
pip install uv            # once, if uv is not on PATH yet
.\ml\setup_kraken.ps1
```
This creates `ml\.venv-kraken` with CPU PyTorch. With an NVIDIA GPU, use `.\ml\setup_kraken.ps1 -Cuda` instead (about 2.5 GB more): Kraken's neural network then runs on the GPU, falling back to the CPU if the GPU fails. On an RTX 4050 laptop this cut Kraken from about 24 s to about 17 s per ledger page; most of Kraken's time is outline tracing on the CPU, which the GPU does not speed up. The app finds the environment automatically; set `LINE_MARKERS_PYTHON` only to use a different interpreter.

### 4. Configure Environment Files
```bash
copy .env.example .env    # Windows (PowerShell or cmd)
cp .env.example .env      # Linux / macOS
php artisan key:generate
```

Edit `.env` to configure your database connection and OCR parameters:
```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=crms
DB_USERNAME=root
DB_PASSWORD=

# OCR Service Configuration
OCR_API_URL=http://127.0.0.1:8001
OCR_BROWSER_API_URL=http://127.0.0.1:8001
# Optional shared secret (empty = APP_KEY). Don't put a comment on the same line:
# the OCR service would read the comment as part of the secret.
OCR_UPLOAD_SECRET=
CRMS_CONFIDENCE_THRESHOLD=80
CRMS_REPORTING_TIMEZONE=Asia/Manila
```

The OCR service reads this same `.env` file, so the shared service key needs no extra setup. If you change `OCR_UPLOAD_SECRET` or `APP_KEY` later, run `php artisan queue:restart`, because the queue worker keeps the old value until it restarts.

### 5. Migrate the Database
```bash
php artisan migrate
```
There are no seeders and no roles. The account is made on **Set up CRMS**, and the scanning layouts (Birth, Death, Marriage) are built by hand in the template builder before the first scan. Tests that need a layout call `makeStarterLayouts()` (`tests/TestCase.php`).

After pulling new code later, run `php artisan migrate` again to apply any new migrations.

### 6. Build Frontend Assets
```bash
npm run build
```
Before building, this copies the PDF.js worker from `node_modules` into `public/vendor/pdfjs/`, so PDFs open without internet and the worker always matches the installed PDF.js version.

### First Visit: Set up CRMS

There are no default credentials. On the first visit, CRMS opens **Set up CRMS**: type your name, the username you will sign in with, and your own password. It works once, and only on the CRMS computer itself. In Docker, where the address cannot show that, it asks for a one-time setup token instead: `docker compose exec web php artisan crms:setup-token`.

#### Recovery Codes and a Forgotten Password
After setting up, make the account's **recovery codes** in **Account Settings** and keep them somewhere safe. **Forgot the password?** On the sign-in page, **Forgot password?** takes the username and one recovery code. Without a code, run `php artisan crms:reset-password` on the CRMS computer: it prints a temporary password once, and asks for a new one at the next sign-in.

---

## Running the Application

CRMS needs **four processes** running, plus MySQL (start it in the XAMPP Control Panel; Apache is not used). A fifth, the line finder, is optional and makes scanning faster:

| Process | Command | Port |
| :--- | :--- | :--- |
| Web app | `php artisan serve` | [8000](http://127.0.0.1:8000) |
| Queue worker | `php artisan queue:listen --timeout=900 --tries=1` (each job runs the current code, no restart after a change) | – |
| Scheduler | `php artisan schedule:work` | – |
| OCR service | `python -m uvicorn ml.api.main:app --host 127.0.0.1 --port 8001` | [8001](http://127.0.0.1:8001) |
| Line finder (optional) | `ml\.venv-kraken\Scripts\python.exe ml\line_markers_service.py --port 8002` | 8002 |

> **Do not skip the queue worker.** `php artisan serve` starts the website only. Detect and Scan with OCR queue a background job, and without a worker the page stays on **"Waiting for the line detector"**.
>
> **The line finder** (`ml/line_markers_service.py`) keeps Kraken loaded between pages, so each Scan and Smoke test page skips loading it: about 8 s less per page (measured on a register page: 21 s -> 13.5 s for finding the lines; a 4-page batch 109 s -> 71 s), with the very same lines and crops (checked byte for byte on 8 runs). Laravel uses it when `LINE_MARKERS_SERVICE_URL` is set (`http://127.0.0.1:8002`) and it answers; when it is not running, each page runs `ml/line_markers.py` as before (a refused connection is remembered for 2 minutes, so pages do not keep asking). Snap, crop and grid always run the script, so they never wait behind a page. A cancelled page waits for the service to finish it (it cannot stop halfway) before its folder is deleted, so no crops are left behind; a page the service loses halfway fails ("Scan it again") instead of running again on a half-written page. Its outline helpers end themselves when it ends, however it is stopped. It holds about 2 GB of memory while running. **Restart it after changing `ml/line_markers.py`**: it runs the code it started with. Its calls need the same key as the OCR service.
>
> **The scheduler** deletes, every hour, the aligned pages nobody submitted once they are older than `LINE_MARKERS_KEEP_HOURS` (default 24). They are unsubmitted civil registry scans, so without it they stay on disk.

### Option A: Automatically When the Project Opens (Kiro / VS Code)
`.vscode/tasks.json` starts them as tabs in the editor's terminal panel whenever the project folder opens: **CRMS: website**, **CRMS: queue worker**, **CRMS: scheduler**, **CRMS: OCR service** and **CRMS: line finder**. Closing the editor stops them. Each tab skips its process if it is already running, so nothing starts twice.

- **First time only**: the editor asks whether to allow automatic tasks. Choose **Allow**. (Kiro ships with automatic tasks off; if you missed the prompt, run **Tasks: Manage Automatic Tasks → Allow Automatic Tasks** from the Command Palette.)
- **Start them by hand**: press **Ctrl+Shift+B** (it is the default build task), or Command Palette (**Ctrl+Shift+P**) → **Tasks: Run Task** → **CRMS: start services**. One tab per service: **CRMS: website**, **CRMS: queue worker**, **CRMS: scheduler**, **CRMS: OCR service**, **CRMS: line finder**.
- `.vscode/` is gitignored, so this file is local to each machine. To set it up on a new machine, create `.vscode/tasks.json` with one task per process that runs `powershell.exe -NoProfile -ExecutionPolicy Bypass -File serve.ps1 -Only web` (and `-Only worker`, `-Only scheduler`, `-Only ocr`, `-Only lines`), each with `"isBackground": true` and `"runOptions": { "runOn": "folderOpen" }`.

### Option B: The PowerShell Runner (Windows)
From the repository root, `serve.ps1` checks the environment (PHP, MySQL, Python, CUDA, Kraken) and starts the processes (the line finder too, when `ml\.venv-kraken` exists):

```powershell
.\serve.ps1               # All four. In a Kiro / VS Code terminal: inside that one terminal
                          # (Ctrl+C there stops them all). Elsewhere: one window each.
.\serve.ps1 -Windows      # One window each, even from the editor
.\serve.ps1 -Check        # Check the environment and exit
.\serve.ps1 -NoOcr        # Everything but the OCR service
.\serve.ps1 -Only worker  # One process in the current terminal (web | worker | scheduler | ocr | lines)
```

A script cannot open editor tabs: for one tab per service, use Option A (**Ctrl+Shift+B**). If PowerShell refuses to run scripts, use `powershell -ExecutionPolicy Bypass -File .\serve.ps1`.

### Option C: Manual Process Execution
Open four terminals in the repository root and run one command from the table above in each. For the OCR service, activate `.venv` first.

### If Something Stops
Run **Ctrl+Shift+B** (or `.\serve.ps1`) again: it only starts what is not running and skips the rest, so nothing starts twice.

| Symptom | What stopped |
| :--- | :--- |
| "This site can't be reached" at 127.0.0.1:8000 | web app |
| Detect or Scan stays on "Waiting for the line detector" | queue worker |
| Unsubmitted pages pile up in `storage\app\private\pages` | scheduler |
| Scan fails with an OCR / TrOCR connection error, or the OCR workspace shows the engine offline | OCR service |
| Scanning works but each page takes about 8 s longer than usual | line finder |

- **"Port 8000/8001 is already in use"**: that service is still running (perhaps in an old window); close that window or keep using it.
- **"This call needs the CRMS service key" (401)**: Laravel and the OCR service read different secrets. Both read `OCR_UPLOAD_SECRET` (or `APP_KEY` when it is empty) from `.env`. After changing either, run `php artisan queue:restart`, and `php artisan config:clear` if the configuration was cached. Also check that `.env` has no comment on the `OCR_UPLOAD_SECRET` line.
- **"A queue worker is already running"** but nothing gets processed: a worker from a closed window may be left running without its window. Find it with `Get-CimInstance Win32_Process | Where-Object CommandLine -like '*queue:work*'`, stop it with `Stop-Process -Id <id>`, and start again.
- **Database connection errors**: MySQL is not running. Start it in the XAMPP Control Panel; the queue worker reconnects by itself, the web app needs a restart.

### Notes on the Queue Worker
- The worker started by Option A or B restarts itself: after a crash, after MySQL comes up late, and after `php artisan queue:restart`. Run `queue:restart` after changing job code (for example `app/Jobs/ProcessDocumentPage.php`), because a running worker keeps the old code loaded. A worker started by hand (Option C) does not come back; start it again.
- While idle, the worker uses about 50 MB of memory and no noticeable CPU. Line detection uses the CPU for roughly 20–60 seconds per page when Detect or Scan runs; reading uses the GPU when CUDA is available.
- The yellow `PHP_CLI_SERVER_WORKERS` warning from `php artisan serve` is harmless: PHP cannot run several server workers on Windows. It does mean the website answers one request at a time, which is why every slow job runs on the queue worker instead.

---

## Command Reference

Every command here runs from the repository root, in PowerShell (the editor's terminal is PowerShell). `ml\.venv-kraken\Scripts\python.exe` is the line-detection (Kraken) environment; plain `python` means the OCR environment, so activate it first with `.venv\Scripts\activate`.

### Start the Services
```powershell
.\serve.ps1                        # Check the environment, then start all four services
.\serve.ps1 -Only web              # Only the web app, in this terminal -> http://127.0.0.1:8000
.\serve.ps1 -Only worker           # Only the queue worker, in this terminal (restarts itself)
.\serve.ps1 -Only scheduler        # Only the scheduler, in this terminal (restarts itself)
.\serve.ps1 -Only ocr              # Only the OCR service, in this terminal -> http://127.0.0.1:8001
.\serve.ps1 -Only lines            # Only the line finder (keeps Kraken loaded), in this terminal -> 127.0.0.1:8002
.\serve.ps1 -NoOcr                 # Everything but the OCR service
.\serve.ps1 -Windows               # All four, one window each, even from the editor
.\serve.ps1 -Check                 # Only check PHP, MySQL, Python, CUDA and Kraken; start nothing
.\serve.ps1 -AppPort 8080          # Web app on another port
.\serve.ps1 -OcrPort 8002          # OCR service on another port (also change OCR_API_URL and OCR_BROWSER_API_URL in .env)
```

In the editor:
- **Ctrl+Shift+B**: start all four, one terminal tab each.
- **Ctrl+Shift+P** → **Tasks: Run Task** → **CRMS: website**, **CRMS: queue worker**, **CRMS: scheduler**, **CRMS: OCR service** or **CRMS: line finder**: start one of them.
- To stop one, press **Ctrl+C** in its tab, or close the tab (trash-can icon).

Without `serve.ps1`, one command per terminal:
```powershell
php artisan serve --port=8000
php artisan queue:listen --timeout=900 --tries=1
php artisan schedule:work
python -m uvicorn ml.api.main:app --host 127.0.0.1 --port 8001
ml\.venv-kraken\Scripts\python.exe ml\line_markers_service.py --port 8002   # optional: faster scans
```

### Queue Worker
```powershell
# queue:listen (serve.ps1, the editor task) runs each job in a fresh process: a PHP change needs no restart.
php artisan queue:restart          # Only for a queue:work worker (Docker, production): reload it after a PHP change
php artisan queue:failed           # List jobs that failed
php artisan queue:flush            # Forget the failed jobs listed there

# A worker left running without its window ("A queue worker is already running"):
Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object CommandLine -like '*artisan queue:*' | Select-Object ProcessId, CommandLine
Stop-Process -Id <ProcessId>       # Stop it, then start the worker again
```

### Check What Is Running
```powershell
Get-NetTCPConnection -LocalPort 8000, 8001 -State Listen   # Web app (8000) and OCR service (8001) listening?
Invoke-RestMethod http://127.0.0.1:8001/health             # OCR service status, device (cuda / cpu) and active model
nvidia-smi                                                 # GPU memory in use
ml\.venv-kraken\Scripts\python.exe -c "import torch; print(torch.cuda.is_available())"   # Can line detection use the GPU?
```

### After Editing `.env`
```powershell
php artisan config:clear           # Only needed if the configuration was cached (php artisan config:cache)
php artisan queue:restart          # The worker reads .env when it starts (for example LINE_MARKERS_DEVICE)
```
Restart the web app too: **Ctrl+C** in its tab, then `.\serve.ps1 -Only web`.

### Frontend
```powershell
npm install                        # Install JavaScript dependencies
npm run build                      # Build the assets into public/build; needed after any change in resources/
npm run dev                        # Rebuild on every save while editing (Ctrl+C to stop; run npm run build before using the app normally)
npm run subset-icons               # Rebuild the Boxicons subset after using a new icon
npm run check:icons                # Check that every icon used is in the subset
```
After `npm run build`, press **Ctrl+F5** in the browser.

### Database
```powershell
php artisan migrate                              # Apply new migrations
php artisan migrate:status                       # Which migrations have run
php artisan migrate                              # First setup and after every update: the tables
php artisan crms:reset-password                  # Forgot the password (no recovery code): prints a temporary one
php artisan crms:unlock-details                  # Let the account change its name and username once more
php artisan crms:normalize-dates --dry-run       # Register dates not yet YYYY-MM-DD: show what would change
php artisan crms:normalize-dates                 # ... and change them (once, after upgrading past 2026-11-25)
```

### Line Detection (Kraken)
```powershell
.\ml\setup_kraken.ps1              # Create ml\.venv-kraken with CPU PyTorch
.\ml\setup_kraken.ps1 -Cuda        # The same with CUDA PyTorch, for an NVIDIA GPU
```
The detector can also be run on one page by hand, for example to look into a page that came out wrong. Each page Staff aligned is kept in `storage\app\private\pages\<id>\` (`page.png`, `geometry.json`) until it is submitted or pruned. `detect` overwrites `--page` with the straightened page, so work on a copy:
```powershell
ml\.venv-kraken\Scripts\python.exe ml\line_markers.py detect  --page page.png --geometry geometry.json --out out   # What Detect does
ml\.venv-kraken\Scripts\python.exe ml\line_markers.py process --page page.png --geometry geometry.json --out out   # What Scan with OCR does, markers as placed
ml\.venv-kraken\Scripts\python.exe ml\line_markers.py snap    --page page.png --geometry geometry.json             # What Snap to table does (--lines-only: the printed lines alone)
ml\.venv-kraken\Scripts\python.exe ml\line_markers.py corners --page sample.png --corners corners.json --columns 11 [--rows 12] [--edge-points dots.json]   # The builder's Manual outline (rows left out: counted)
ml\.venv-kraken\Scripts\python.exe ml\line_markers.py snap --page page.png --geometry g.json --corners corners.json --rows 12   # Align's Manual outline
ml\.venv-kraken\Scripts\python.exe ml\line_markers.py grid    --page sample.png                                   # Printed rules on a template sample
```
`--out` gets `lines.json`, the crops, and `overlay.png` (every outline drawn on the page).

### Housekeeping and Training Data
```powershell
php artisan documents:prune-pages                   # Delete unsubmitted pages, and batch scans queued with them, older than LINE_MARKERS_KEEP_HOURS (default 24)
                                                     # (an open batch keeps its pages for CRMS_SCAN_BATCH_KEEP_DAYS, default 7; discarded batches go at once)
php artisan documents:prune-pages --hours=2         # ... older than 2 hours
php artisan schedule:list                           # What the scheduler runs, and when (prune-pages: every hour)
php artisan schedule:work                           # Run prune-pages every hour; serve.ps1 starts it (use Task Scheduler in production)
php artisan crms:export-training                    # Verified line crops and their corrected text, as a TrOCR training CSV
php artisan crms:export-training --since=2026-09-01 --out=D:\exports\september   # Only records submitted since then, to that folder
php artisan crms:export-training --test-set=real-lines   # The same lines as a local test set in ml/datasets/real-lines (stays on this computer)
```

### TrOCR Models
With `.venv` activated. `<model>` is a folder under `ml\models\`, or `base` for the unmodified Microsoft model.
```powershell
python ml\download_trocr.py                                  # Download microsoft/trocr-base-handwritten into ml\models\base
python ml\train_trocr.py --dataset default --epochs 5        # Fine-tune; saves the best epoch to ml\models\trocr-finetuned
python ml\train_trocr.py --help                              # Every option (--output-name, --batch-size, --learning-rate, ...)
python ml\test_trocr.py                                      # Evaluate the base model on the test split
python ml\test_finetuned.py --model <model>                  # Evaluate a model: CER, WER, exact match, and a chart
python ml\test_finetuned.py --model <model> --limit 200      # ... on the first 200 samples only
python ml\test_finetuned.py --model <model> --dataset real-lines   # ... on real ledger lines exported with --test-set
python ml\predict.py --model <model> --folder ml\new_images  # Read a folder of loose images
```

### Tests and Code Style

**Before you commit, run `.\tools\test-all.ps1`.** It runs the PHP, JavaScript and both Python suites in order and stops with a clear message at the first failure. MySQL (XAMPP) must be running, because the PHP tests use the `crms_test` database.

```powershell
.\tools\test-all.ps1                                         # All four test suites
php artisan test                                             # PHP tests
php artisan test --filter=LineOutlinePipelineTest            # One test class
npm run test:js                                              # JavaScript tests
ml\.venv-kraken\Scripts\python.exe -m unittest tests.Python.test_line_markers   # Line detection tests
ml\.venv-kraken\Scripts\python.exe -m unittest tests.Python.test_grid_layouts   # Row grid on many ledger layouts (about a minute)
python -m unittest discover tests/Python                     # All Python tests (line detection ones skip without Kraken's packages)
vendor\bin\pint --test                                       # Check PHP code style
vendor\bin\pint                                              # Fix PHP code style
```

**The PHP tests need PHP's GD extension** (several tests make fake images). XAMPP ships it turned off (`;extension=gd` in `php.ini`). Either turn it on there (remove the `;`, then restart Apache), or pass it on the command line:

```powershell
php -d extension=gd vendor/bin/phpunit                       # Every suite (Unit and Feature)
php -d extension=gd vendor/bin/phpunit tests/Feature         # Feature tests only
```

`php artisan test` starts PHP again without the `-d` flag, so it needs GD turned on in `php.ini`.

---

## The TrOCR Machine Learning Pipeline

All machine learning scripts, training routines, and evaluation utilities are isolated in the `ml/` directory.

```
ml/
├── train_trocr.py        # Fine-tunes VisionEncoderDecoderModel with its own PyTorch loop (AdamW, mixed precision)
├── test_trocr.py         # Evaluates base model performance against test split
├── test_finetuned.py     # Evaluates a model on a split: CER / WER / exact match, plus a chart
├── predict.py            # CLI batch inference on directory of image crops
├── regenerate_report.py  # Rewrites evaluation-report.json from metrics you pass in (see section 5)
├── metrics.py            # CER, WER, and exact-match computation logic
├── trocr_common.py       # Model loading and confidence scoring shared with the OCR service
├── dataset_registry.py   # Dataset names and path resolution
└── download_trocr.py     # Fetches microsoft/trocr-base-handwritten weights
```
The fine-tuning notebooks live outside `ml/`, in `finetuning-kaggle/`: `trocr-finetuning-code.ipynb` (from Microsoft's base model) and `trocr-finetuning-from-model.ipynb` (continuing a model you fine-tuned), each on Kaggle or on this computer's GPU. What the model in use was trained on is in [TRAINING-DATA.md](TRAINING-DATA.md).

### 1. Dataset Layout Specification
Training datasets live in named folders under `ml/datasets/` (gitignored). The scripts use the one called `default` unless you pass `--dataset <name>`:
```
ml/datasets/default/
├── manifest.csv          # Columns: filename,label,split,source
├── train/                # Training image crops (.png, .jpg)
├── val/                  # Validation image crops
└── test/                 # Locked evaluation test split
```
*Entries labeled `UNREADABLE` or with blank labels are automatically skipped. An older checkout's single `ml/dataset/` folder is still used as `default` when `ml/datasets/default/` does not exist.*

### 2. Base Model Download
```bash
python ml/download_trocr.py
```
This saves the base model to `ml/models/base/`. Restart the OCR service, then click **Rescan models** in the OCR Workspace.

### 3. Fine-Tuning TrOCR
```bash
python ml/train_trocr.py --dataset default --epochs 5
```
Every setting is a command-line option: `--dataset`, `--output-name` (default `trocr-finetuned`), `--base-model`, `--epochs` (5), `--batch-size` (8, for a 6 GB GPU), `--learning-rate` (5e-5), `--max-label-length` (32), and more (`--help` lists them). After each epoch the model is kept only if its validation loss is the lowest so far, so `ml/models/<output-name>/` ends up holding the best epoch.

### 4. Evaluating Models
```bash
python ml/test_finetuned.py --model trocr-v1   # a folder under ml/models/
```
This prints the Character Error Rate (CER), Word Error Rate (WER) and exact-match accuracy on the test split, and saves a chart under `ml/evaluation-metrics/finetuned/` (`base/` for the base model). It also prints the **processing time**: the average milliseconds the model needs per image, batched, and on which device (a few images are not enough, because the first batch includes GPU warm-up).

### 5. Benchmark Provenance Report (`evaluation-report.json`)
The OCR Workspace shows a model's CER, WER and exact match **only** from an `evaluation-report.json` inside the model folder, never from operational scans. The fine-tuning notebook (`finetuning-kaggle/trocr-finetuning-code.ipynb`, cell 15) writes it. The OCR service accepts it only if it has:
- `schema_version: 1` and `split: "test"` (the locked test split), with a positive `sample_count`
- the `dataset` name and the SHA-256 of its manifest (`manifest_sha256`)
- the weights file name (`weights_file`) and its SHA-256 (`weights_sha256`). The service hashes the real weights file and rejects the report if they differ, so metrics from one run cannot be attached to another checkpoint
- `evaluated_at` with a timezone, and `metrics` with `cer`, `wer` and `exact_match`

A model without a report still works; it just shows no benchmark. A report that fails these checks is refused when the model is uploaded.

**Base model scores from the same run (`base-evaluation-report.json`).** The OCR Workspace overlays the base model's scores on the fine-tuned model's, which is only fair when both were measured on the same test set. So the notebook also measures the base model on that test set (cell 10, before training) and writes `base-evaluation-report.json` beside `evaluation-report.json`, in the same format, with `model_key: "base"`. Its `weights_sha256` is the base weights the notebook loaded, pinned to Hugging Face revision `eaacaf452b06415df8f10bb6fad3a4c11e609406`, the same file `download_trocr.py` installs in `ml/models/base/`. When a model is uploaded, the OCR service installs that file as `ml/models/base/evaluation-report.json` only if:
- the uploaded model has its own valid `evaluation-report.json`,
- both reports name the same `dataset`, `manifest_sha256` and `sample_count`, and
- its `weights_sha256` matches the base weights on this computer.

Otherwise the base scores stay as they were, and the service log says why. A bad base report never fails the upload. The replaced base report is kept as `ml/models/base/evaluation-report.previous.json`. Registering the upload reads the new base scores straight away (no **Rescan models** needed), and the success message says whether the base scores come from the same test set as the new model.

In cell 4, set `CRMS_MODEL_KEY` to the name you will upload the model as and `DATASET_LABEL` to the dataset's name. Left blank, the model is named after the dataset size (`TrOcr-100k-samples`) and the dataset after its Kaggle name (for example `synthetic-broken-handwritten-samples50k`, not the inner `dataset_003` folder).

`ml/regenerate_report.py` rebuilds a lost or outdated report for numbers that were already measured, for example in the fine-tuning notebook:
```bash
python ml/regenerate_report.py --model trocr-v1 --dataset <dataset-name> --samples <test-sample-count> --cer <cer> --wer <wer> --exact <exact-match>
```
It hashes the real weights file, but it **does not measure anything**: every figure (`--dataset`, `--samples`, `--cer`, `--wer`, `--exact`) is required and is written exactly as you pass it. It used to carry built-in default numbers, and one model's report ended up showing figures nobody had measured; those defaults are gone. Its `manifest_sha256` is a hash of the dataset name, not of a manifest file. Copy every figure from a real test-split run, so the benchmark shown in the app stays a real measurement.

**The model in use** since 2026-11-25 is `trocr-finetuned-final`: both of its reports were written by the notebooks and measured on 1,159 real ledger lines (CER 6.28%, WER 20.47%, exact match 79.21%; Microsoft's base model 94.15%, 135.49%, 6.21%); see [TRAINING-DATA.md](TRAINING-DATA.md) and [SYSTEM-OVERVIEW 7.7](SYSTEM-OVERVIEW.md#77-results). The rest of this paragraph is about an earlier model.

The earlier model `TrOcr-50k-broken-samples` (in use until early November) shows CER 0.03%, WER 0.10% and exact match 99.78% (4,989 of 5,000 test images). That is the result the Kaggle notebook printed for it (cell 11 of the notebook version that made that run; its outputs are in git history before 2026-11-02). That run predates `base-evaluation-report.json`, so the base model's report (CER 11.98%, WER 51.46%, exact match 33.18%, from cell 9b of the same run) was written with `regenerate_report.py`; both name the same dataset and sample count, but their `manifest_sha256` values differ because `regenerate_report.py` hashes the dataset name. All of it is measured on the synthetic test split, not on real scans. The earlier report in that folder (8% / 24% / 48%) matched no recorded run and is kept beside it as `evaluation-report.before-2026-11-01.json`. After changing a report, click **Rescan models** in the OCR Workspace so the app reads it again.

### 5a. The Fine-Tuning Notebook (from the base model)
`finetuning-kaggle/trocr-finetuning-code.ipynb` fine-tunes `microsoft/trocr-base-handwritten` on one dataset (`manifest.csv` + `train/ val/ test/`), on **Kaggle** or on **this computer's GPU** (`RUN_ON = 'auto'` in cell 4 tells them apart). `PROFILE = 'auto'` picks the preset closest to the dataset size (5k, 10k, 15k, 20k, 30k, 50k or 100k), and `GPU_SETUP` fits it to the card: a 6 GB GPU (tested on an RTX 4050 laptop) trains with Adafactor and gradient checkpointing, because AdamW needs about 10 GB. On Kaggle run it with **Save Version -> Save & Run All**; 100k samples take about 3 hours on T4 x2. On this computer each run is saved in its own folder under `trocr-runs` in the user folder (outside OneDrive, so the model and `test-errors.csv` are not synced anywhere). The copy in git has no outputs, because outputs show the training pictures.

- **Repeatable:** a fixed `SEED` for Python, NumPy, PyTorch and the training shuffle.
- **Data checks before training:** every image named in `manifest.csv` must exist; exact byte copies of test images are left out of training and validation; it counts the test texts that also appear in training and scores those apart from the unseen ones (cell 14); it warns about training labels longer than `MAX_LABEL_LENGTH` and test labels longer than CRMS reads. `UNREADABLE` labels are skipped in any case and with spaces around them, as in `ml/train_trocr.py`.
- **Picture variation (`AUGMENT`):** training pictures get small random changes (narrower or wider writing, a tilt of up to 2.5 degrees, extra margin, thicker or thinner ink, contrast, blur, JPEG compression), so the model sees something closer to real scans. Validation and test pictures never change. `augmentation-preview.png` shows eight originals beside their varied versions.
- **Reads like CRMS:** greedy, at most 32 new tokens, in half precision on a GPU (`READ_PRECISION = 'fp16'`, as `OCR_PRECISION` does in the OCR service), with CRMS's 8-pixel paper-coloured border around every crop (`CRMS_BORDER_PX`). The saved `generation_config.json` carries `use_cache: true` and `max_new_tokens: 32`, so the model reads at full speed anywhere.
- **Tokenizer fallback:** newer Transformers 5 releases cannot build this model's tokenizer from the Hugging Face files, so cell 6 then adds `tokenizer.json` from the repository's `refs/pr/11`, like `ml/download_trocr.py`. Its token ids are identical to the tokenizer `TrOcr-50k-broken-samples` was trained with.
- **Output:** `trocr-finetuned.zip` holds the model, both reports and `training-summary.json` (data checks, settings, epoch log, scores, reading time, versions). `evaluation-report.json` also carries `reading`, `training` and `test_subsets` blocks; the OCR service ignores them. `test-errors.csv` lists every test image either model read wrong.

**Scoring on real ledger lines.** All notebook scores are on the dataset's own pictures. Real ledger lines are civil registry data, so they are never uploaded to Kaggle: train and score on them on this computer (`RUN_ON = 'local'`). A synthetic set made from real lines (real words, names, paper or handwriting pieces) counts as real data too; see the open question in [TRAINING-DATA.md](TRAINING-DATA.md#3-privacy-what-to-settle-before-the-defense). To score models on the lines verified in CRMS:
```bash
php artisan crms:export-training --test-set=real-lines
python ml\test_finetuned.py --model base --dataset real-lines
python ml\test_finetuned.py --model TrOcr-100k-samples --dataset real-lines
```
The command copies every verified line crop of submitted records into `ml/datasets/real-lines/test/` with a `manifest.csv` (`filename,label,split,source,record_id,staff_corrected`). It refuses to overwrite an existing folder. Its answer for each line is the value staff verified; `staff_corrected` is 1 where staff changed the reading. A line staff left unchanged keeps the reading of whichever model scanned it, which makes that model look better, so check those lines before trusting a score on this set. `--model base` uses `ml/models/base`.

### 5b. Sequential Fine-Tuning (continuing a fine-tuned model)
`finetuning-kaggle/trocr-sequential-finetuning.ipynb` trains an already fine-tuned model (for example `TrOcr-50k-broken-samples`) further on new samples, instead of starting again from `microsoft/trocr-base-handwritten` as `trocr-finetuning-code.ipynb` does. It takes three Kaggle inputs: the model to continue from (zip `ml/models/<model>/` and upload it as a private dataset), the old dataset that model was trained on, and the new dataset. Cell 4 finds them; it tells the old dataset from the new one by the `manifest_sha256` in the start model's `evaluation-report.json`, and asks for the paths when it cannot tell.

What it does differently from the first notebook:
- **Replay:** training mixes the new samples with old training samples (`REPLAY_RATIO`, default 1 old per new), so the model does not forget what it learned.
- **Gentler learning rates:** decoder 1e-5 and encoder 5e-6, half of the first run's 50k profile.
- **Same locked test:** every model is scored on the old dataset's test split, so its numbers compare with the start model's. Validation mixes old and new samples (`VAL_OLD_SAMPLES`, `VAL_NEW_SAMPLES`), so an epoch that forgets old samples is not picked as the best.
- **No test leakage:** images that are exact byte copies of test images are left out of training and validation, and it reports any new test image the start model trained on.
- **Three-way comparison:** Microsoft's base, the start model and the new model on the same images, plus the exact match on test images whose text no model trained on. It counts the images the new model fixed and broke against the start model, with an exact McNemar test (p below 0.05: unlikely to be chance). Cell 15 then says UPLOAD, DO NOT UPLOAD (worse on the old samples: raise `REPLAY_RATIO` or lower the learning rates) or NO CLEAR GAIN.
- **Reads like CRMS:** greedy decoding with at most 32 new tokens, the same as `ml/api/main.py`. It also warns about labels longer than that. The first notebook reads the same way since 2026-11-02; its 50k run allowed 40, so that run's numbers can differ slightly.

Its ZIP (`trocr-sequential.zip`) holds the model, `evaluation-report.json` and `base-evaluation-report.json`. Both are measured on the locked test, so the upload installs the base scores as described in section 5. It also holds `sequential-summary.json` with every number of the run: data counts, copies removed, epoch log, scores, verdict, and the parent model's name and weights hash, which `evaluation-report.json` repeats under `parent_model`. `sequential-test-errors.csv` lists every test image the start or new model read wrong, with all three readings. Upload the new model under a new name and keep the start model installed, so you can switch back.

### 5c. Benchmarking Other Models on a Dataset (no training)
`finetuning-kaggle/trocr-benchmark-models.ipynb` reads one dataset's `test` split with Microsoft's base model and with a model you add as an input (for example the 50k model), then packages each as a ZIP. Use it to put models trained on different datasets on the same test, so the OCR Workspace can show them side by side and on the radar. CRMS compares two models only when their reports name the same `dataset`, `manifest_sha256` and `sample_count`; the notebook takes these from the dataset you add (default `synthetic-handwritten-samples100k`) and warns if the `manifest.csv` differs from `EXPECTED_MANIFEST_SHA256` (the 100k model's).

- The base ZIP carries the original Hugging Face weights, so its hash equals `ml/models/base`. The 50k ZIP carries your model's own files unchanged; only the reports are new.
- Each ZIP holds `config.json`, `generation_config.json`, `model.safetensors`, `processor_config.json`, `tokenizer.json`, `tokenizer_config.json`, `evaluation-report.json`, `base-evaluation-report.json` and `training-summary.json` (`kind: benchmark_only`).
- Before zipping, the notebook reloads each packaged folder and re-reads 32 test images; the readings must match the scored model's.
- The 100k model trained on this dataset's train split; the base and 50k models did not, so the scores say how well each reads 100k-style pictures, not real ledgers. Cell 10 therefore also scores the test texts that are not in the 100k training split.
- Upload names (`BASE_KEY`, `FIFTY_K_KEY` in cell 3) must be new: CRMS refuses a name that already exists.

### 5d. Continuing a Fine-Tuned Model on Real Samples (`trocr-finetuning-from-model.ipynb`)
`finetuning-kaggle/trocr-finetuning-from-model.ipynb` is the second stage of "synthetic first, then real": it continues a model you already fine-tuned (`LOCAL_START_MODEL` in cell 4, or a Kaggle input) on a real dataset (`LOCAL_DATA_ROOT`). It is `trocr-finetuning-code.ipynb` with two differences: it starts from that model instead of Microsoft's base model, and it trains for more epochs (early stopping after 3 epochs without improvement), because a few thousand real crops give few weight updates per epoch. Run it on this computer: real ledger data must not leave it.

- It scores Microsoft's base model, the start model and the new model on the same locked test set, with fixed/broken counts and an exact McNemar test against both, and the same "texts seen in training" and "never seen" split as the first notebook.
- Its ZIP holds the model, `evaluation-report.json`, `base-evaluation-report.json` and `training-summary.json` (with the start model's report and scores); `test-errors.csv` lists every test image the start or new model read wrong, with all three readings. Keep that file on this computer: it holds real texts.
- It made the model in use, `trocr-finetuned-final` (12 epochs, best epoch 10, 105 minutes on an RTX 4050 laptop); see [TRAINING-DATA.md](TRAINING-DATA.md).

### 6. Installing Models into the Web Application
1. Log in as **Super Admin** and navigate to the **OCR Workspace**.
2. Click **Add model** and upload either a `.zip` archive or the loose files: `config.json`, `model.safetensors` (or `pytorch_model.bin`), the tokenizer files, and optionally `evaluation-report.json` and `base-evaluation-report.json`. The notebook's `trocr-finetuned.zip` already holds all of them.
3. In the **Models** panel, click **Activate** next to it and confirm. Scans use the active model from then on. Use **Rescan models** after copying a model folder into `ml/models/` by hand.

---

## OCR Microservice API Reference

The FastAPI service exposes the following endpoints (bound to `127.0.0.1:8001`). "Service key" means the request must carry the header `X-CRMS-Service-Key` with the secret Laravel and the service share (`OCR_UPLOAD_SECRET`, or `APP_KEY` when that is empty); without it the answer is **401**. Laravel's `OcrClient` sends it on every call.

| Method | Endpoint | Description | Access / Authorization |
| :--- | :--- | :--- | :--- |
| `GET` | `/health` | Returns service status, hardware device (`cuda`/`cpu`), active model, and model list. | Open (no key), so "is it up?" always works |
| `GET` | `/models` | Returns available installed model metadata and provenance metrics. | Service key |
| `POST` | `/ocr` | Reads base64 data-URL crops, 16 per GPU pass, and returns text + confidence for each. | Service key |
| `POST` | `/add_model` | Direct-browser multipart upload endpoint for model archives (`.zip` or loose files). | Signed ticket from Laravel, in the `X-OCR-Upload-Authorization` header |
| `POST` | `/rename_model` | Renames a model folder directory on disk. | Service key |
| `POST` | `/delete_model` | Removes an inactive model folder from `ml/models/`. | Service key |

### Sample OCR Request (`POST /ocr`)
Header: `X-CRMS-Service-Key: <the shared secret>`
```json
{
  "model": "trocr-v1",
  "fields": [
    {
      "name": "child_first_name",
      "image": "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAA..."
    }
  ]
}
```

### Sample OCR Response
```json
{
  "results": [
    {
      "name": "child_first_name",
      "text": "MARIA CLARA",
      "confidence": 96.8
    }
  ],
  "model": "TrOCR v1",
  "modelKey": "trocr-v1"
}
```
Results come back in the order the crops were sent. `confidence` is the model's certainty in its own reading (0–100), not accuracy. A crop that could not be read gets `"text": ""`, `"confidence": 0` and an `error` message, and the other crops are still read.

---

## Production Deployment

### Direct Upload Reverse-Proxy Configuration

In production environments, both Laravel and the browser-facing OCR upload endpoint must be served over HTTPS. Expose only the signed upload endpoint (`/ocr-api/add_model`) to the public network, while keeping internal endpoints strictly on private or loopback networks.

#### Production Environment Variables
```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://crms.example.com

# Internal Laravel-to-FastAPI address
OCR_API_URL=http://127.0.0.1:8001
OCR_API_TIMEOUT=120

# Browser-facing direct upload proxy URL
OCR_BROWSER_API_URL=https://crms.example.com/ocr-api
OCR_BROWSER_ORIGIN_REGEX=^https://crms\.example\.com$

# Dedicated secret shared by Laravel and FastAPI: signs model-upload tickets
# and is the X-CRMS-Service-Key on every other call
OCR_UPLOAD_SECRET=generate-a-cryptographically-secure-production-secret
OCR_UPLOAD_TICKET_TTL=3600
```

#### Example Nginx Proxy Configuration
```nginx
# Public signed direct upload route for model installations
location = /ocr-api/add_model {
    client_max_body_size 3g;
    client_body_timeout 3600s;

    proxy_http_version 1.1;
    proxy_request_buffering off;
    proxy_send_timeout 3600s;
    proxy_read_timeout 3600s;

    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;

    proxy_pass http://127.0.0.1:8001/add_model;
}
```

### Production Checklist
1. **Persistent Model Storage**: Ensure `ml/models/` is mounted on persistent, non-ephemeral storage.
2. **Process Management**: Run FastAPI and `php artisan queue:work --timeout=900 --tries=1` under a supervisor daemon (systemd, Supervisor, NSSM on Windows, or Docker restart policies) rather than development uvicorn reloaders, and run `php artisan schedule:run` every minute so unsubmitted pages are pruned.
3. **Configuration Caching**: Rebuild Laravel caches whenever `.env` parameters change:
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
4. **A Real Web Server**: Serve `public/` through Apache or Nginx with PHP-FPM rather than `php artisan serve`, which handles one request at a time on Windows.
5. **Each Deployment**: Run `npm run build` (it also copies the PDF.js worker), `php artisan migrate --force`, then `php artisan queue:restart` so the worker loads the new code. Back up the database before a migration that drops a column.

---

## Testing & Quality Assurance

CRMS maintains a comprehensive test suite across PHP, JavaScript, and Python layers: **783 tests, 781 passing and 2 skipped** (2026-11-27). The code review of 2026-10-02 started from 409; most fixes since then added a test that reproduces the problem they fixed.

| Suite | Tests | Runs with |
| :--- | ---: | :--- |
| PHP (PHPUnit), Feature and Unit | 436 | `php artisan test` |
| JavaScript (Node.js test runner) | 194 | `npm run test:js` |
| Python: line detection and the line finder service | 123 | `ml\.venv-kraken\Scripts\python.exe` (one test runs on Linux only, so Windows skips it) |
| Python: OCR service | 30 | `.venv\Scripts\python.exe` (one test is skipped when Transformers takes the standard image processor) |

The same suites also pass inside the Docker containers (see [DOCKER-SETUP.md](DOCKER-SETUP.md)).

```
tests/
├── Feature/                    # 34 PHPUnit feature test classes
│   ├── AnalyticsDashboardTest.php           # Includes each panel's own period and bad periods in the URL
│   ├── ArrayQueryParameterTest.php          # An array in the URL (?q[]=x) never gives an error page
│   ├── AuditLogTest.php
│   ├── AuditLogViewerTest.php               # Includes times shown in Philippine time
│   ├── AuthenticationTest.php
│   ├── CapabilityMatrixTest.php             # The one account opens every page; no permission checks; removed pages give Not Found
│   ├── DetailsLockTest.php                  # Name and username change once, then locked; crms:unlock-details
│   ├── DocumentReferenceTest.php            # Book No. and Page No.: the "already saved" lookup per type, required on save
│   ├── DocumentTemplateBuilderTest.php      # Includes refusing to delete a layout records use
│   ├── DocumentTypeArchiveTest.php          # Archiving hides a type from scanning but keeps it; restoring
│   ├── DocumentUploadWorkflowTest.php       # Includes the missing-required-fields confirmation and TIFF refusal
│   ├── LedgerTemplateAndExportTest.php      # Ledger grids, row line tilts, lengths and bends, training CSV export
│   ├── LineOutlinePipelineTest.php          # Page job, Detect, outlines, manual fixes, queuing a smoke-tested page
│   ├── MultiPageSourceTest.php              # Pages of one PDF: fingerprint, source page and file name
│   ├── OcrClientTest.php                    # Every call to the OCR service carries the service key
│   ├── OcrModelPerformanceTest.php
│   ├── OcrWorkspaceTest.php
│   ├── PasswordRecoveryTest.php             # Forgot password? with recovery codes: once each, wrong codes limited
│   ├── RecordArchiveFilterTest.php          # Records filters: bad dates, Philippine days
│   ├── RecordsArchiveListTest.php           # Archive rows: file and pages, people, range; file-name search; batch filter
│   ├── RecordsExportTest.php                # Tick and Download ticked / Download all: one table per record, filters and dates, limit
│   ├── RecordDetailPresentationTest.php     # Includes the straightened page kept with a record
│   ├── RecordPersonNameTest.php             # Each person named by entry number and name
│   ├── RecordReviewTest.php                 # Review & Export on a saved record: edits, added cells, record.edited
│   ├── RegistryRowsTest.php                 # Register rows checked and saved; a book and page saved once, even from two tabs
│   ├── SavedRegisterEditTest.php            # Editing a saved record's register rows; book download order and guard
│   ├── ScanBatchTest.php                    # Batches kept on the server: versions, resume where left, release
│   ├── SingleAccountTest.php                # Your details, first-sign-in password, crms:reset-password
│   ├── TemplateBuilderGridChecksTest.php    # Grid checks, tilted markers, printed rules
│   ├── TemplateFieldSettingsTest.php        # Roles, value types, required fields, record identity
│   ├── TemplatePublishFlowTest.php          # Publish checks, duplicates of layouts in use, column presets
│   ├── TemplateVersioningTest.php           # Layouts in use saved as duplicates, stale saves
│   └── TwoPageRecordTest.php                # Layouts with a page 2, saved as one record
├── Unit/
│   └── RegisterDatesTest.php                # Dates to YYYY-MM-DD; a one-digit misread repaired from the page
├── JavaScript/                 # Node.js unit tests (SNEAT controls, shortcuts, markers, line geometry)
│   ├── field-marker.test.js
│   ├── icon-coverage.test.js
│   ├── layout-publish-checks.test.js
│   ├── ledger-grid.test.js                  # Row lines following the table, row tools, adding a column, merging fields, grid checks
│   ├── line-geometry.test.js                # Includes polygon resampling and outline-to-box morphing
│   ├── person-grouping.test.js
│   ├── record-detail.test.js
│   ├── review-table.test.js                 # Review & Export table: rows and columns, cell inputs, CSV and Excel, keys, a batch as one table
│   ├── scan-progress.test.js
│   ├── scan-source.test.js                  # File fingerprints, pages of a PDF, page pairs
│   ├── sneat-controls.test.js
│   ├── template-builder-shortcuts.test.js
│   ├── template-history.test.js             # Undo covering row lines
│   ├── value-types.test.js                  # Date, number and choice checks in Verify
│   └── verification-groups.test.js
└── Python/                     # Python unit tests
    ├── test_evaluation_report.py   # ML evaluation report verification
    ├── test_grid_layouts.py        # Row grid on ledgers of many layouts, rows taken from the page, and the grid notes (needs ml/.venv-kraken)
    ├── test_line_markers.py        # Line detection on synthetic pages, page-wide marks ignored (needs ml/.venv-kraken)
    ├── test_line_markers_service.py # The line finder service: one page at a time, the service key (needs ml/.venv-kraken)
    ├── test_no_model_installed.py  # With no model installed: lists none, downloads nothing, says so
    ├── test_ocr_batch.py           # Batched reading (a broken crop, order, per-crop confidence) and the switch to the CPU when the GPU fails
    └── test_service_key.py         # The OCR service refuses calls without the right key; /health stays open
```

### Running Test Suites

#### All at Once
```powershell
.\tools\test-all.ps1
```
Runs the four suites in the order of the table above, using the right Python environment for each, and stops with a clear message at the first failure. MySQL must be running, and the `crms_test` database must exist (see below).

#### 1. PHPUnit Automated Tests
Create an isolated test database (`crms_test`) once, then run the test suite. The tests empty and rebuild that database, never your real `crms` one:
```bash
mysql -u root -e "CREATE DATABASE IF NOT EXISTS crms_test;"
php artisan test
```

#### 2. JavaScript / UI Unit Tests
Run frontend logic and SNEAT design token validation tests using Node.js's built-in test runner:
```bash
npm run test:js
```

#### 3. Python Unit Tests
The Python tests need two environments. The line-detection tests need scipy, scikit-image and shapely, which the Kraken environment has; the OCR service tests need FastAPI and PyTorch, which `.venv` has:
```powershell
ml\.venv-kraken\Scripts\python.exe -m unittest tests.Python.test_line_markers tests.Python.test_grid_layouts tests.Python.test_line_markers_service
.venv\Scripts\python.exe -m unittest tests.Python.test_evaluation_report tests.Python.test_service_key tests.Python.test_ocr_batch tests.Python.test_no_model_installed
```
`python -m unittest discover tests/Python` also works, but under one interpreter the tests that need the other environment's packages are skipped or fail to import.
`test_grid_layouts` draws ledgers with different numbers of columns and rows, row heights, headers, missing rules and template mismatches, and checks every line lands in its own row both by Scan with OCR and by Detect. Add a layout there when a real page goes wrong, so the fix cannot be tuned to that one page.

#### 4. Pre-Commit Validation Checklist
```powershell
.\tools\test-all.ps1                     # Every test suite: PHP, JavaScript and both Python environments
npm run check:icons                      # Verify Boxicons icon subset coverage
npm run build                            # Verify production asset compilation (and copy the PDF.js worker)
vendor\bin\pint --test                   # Verify PHP code style
```

---

## Environment Configuration Reference

| Variable | Default | Description |
| :--- | :--- | :--- |
| `APP_NAME` | `"Civil Registry Management System"` | Application branding name. |
| `APP_ENV` | `local` | Application environment (`local`, `production`, `testing`). |
| `APP_KEY` | *(Generated)* | Laravel encryption key. |
| `APP_URL` | `http://localhost` | Canonical base web URL. |
| `DB_CONNECTION` | `mysql` | Database driver (`mysql`). |
| `DB_HOST` | `127.0.0.1` | Database server host. |
| `DB_PORT` | `3306` | Database server port. |
| `DB_DATABASE` | `crms` | Main application database name. |
| `DB_USERNAME` | `root` | Database user username. |
| `DB_PASSWORD` | `""` | Database user password. |
| `OCR_API_URL` | `http://127.0.0.1:8001` | Private address for Laravel-to-FastAPI server calls. |
| `OCR_BROWSER_API_URL` | `http://127.0.0.1:8001` | Browser-resolvable URL for direct multipart model uploads. |
| `OCR_API_TIMEOUT` | `120` | HTTP request timeout (seconds) for OCR inference operations. |
| `OCR_DEVICE` | `auto` | Where the OCR service reads: `auto` (the NVIDIA card when there is one, else the CPU), `cuda`, or `cpu`. If the card fails (a driver too old, a card the CUDA build does not support), the service switches to the CPU by itself and logs why. A card that is only out of memory gets one retry after freeing torch's cache, then the CPU for 2 minutes, then the card again. Read when the service starts. |
| `OCR_PRECISION` | `fp16` | How models are kept on the NVIDIA card: `fp16` (uses the Tensor Cores; on an RTX 4050 a 225-line page read in 2.8 s instead of 8.1 s with the other speed-ups, half the GPU memory, same accuracy on 517 corrected lines) or `fp32` (the old way). The CPU always reads in fp32. The OCR page's status pill shows the mode, e.g. "OCR service online (GPU, fp16)". Read when the service starts. |
| `OCR_UPLOAD_SECRET` | *(Empty / Falls back to `APP_KEY`)* | Secret shared by Laravel and the OCR service: signs direct model-upload tickets and is the `X-CRMS-Service-Key` sent on every other call. Both sides read it from `.env`. |
| `OCR_UPLOAD_TICKET_TTL` | `900` | Validity lifetime in seconds for model upload tickets (max 3600). |
| `QUEUE_CONNECTION` | `database` | Queue for the page job (Detect / outline / read). A worker must be running. |
| `DB_QUEUE_RETRY_AFTER` | `960` | Seconds before a stuck page job is retried; keep it above the worker's `--timeout=900`. |
| `LINE_MARKERS_PYTHON` | *(Empty: uses `ml/.venv-kraken`)* | Python interpreter that runs `ml/line_markers.py`. |
| `LINE_MARKERS_TIMEOUT` | `600` | Seconds one page's line detection may take. |
| `LINE_MARKERS_DEVICE` | `auto` | Where Kraken runs: `auto` (the GPU when `ml/.venv-kraken` has CUDA PyTorch, else the CPU), `cuda`, or `cpu`. |
| `LINE_MARKERS_WORKERS` | `4` | Processes that trace Kraken's outlines; `1` keeps Kraken's own single process. |
| `LINE_MARKERS_SERVICE_URL` | `http://127.0.0.1:8002` | The line finder service (`ml/line_markers_service.py`). When it does not answer, each page runs `ml/line_markers.py` as before; empty means always the script. |
| `LINE_MARKERS_KEEP_HOURS` | `24` | Unsubmitted pages, older than this are removed by `documents:prune-pages`. |
| `CRMS_SCAN_BATCH_KEEP_DAYS` | `7` | An open batch untouched this long is removed by `documents:prune-pages`, with its pages and queued files. |
| `OCR_BROWSER_ORIGIN_REGEX` | *(Loopback regex)* | Allowed browser origins regex for CORS upload requests. |
| `CRMS_CONFIDENCE_THRESHOLD` | `80` | Default OCR confidence threshold below which fields flag for review. |
| `CRMS_REPORTING_TIMEZONE` | `Asia/Manila` | Timezone every page and the CSV show times in, and whose days the date filters and dashboard use. Stored times stay UTC. |
| `CRMS_SETUP_LOCAL_ONLY` | `true` | The one-time Set up CRMS page opens only on the CRMS computer itself. `false` in Docker, where the page asks for the token from `php artisan crms:setup-token` instead. |
| `CRMS_TRUSTED_HOSTS` | `localhost,127.0.0.1` | Host names the site answers to besides `APP_URL`'s (not checked when `APP_ENV=local`). |

---

## Known Limitations & Planned Work

These items from the code review of 2026-10-02 were deliberately left for after the capstone defense. (The review's notes and plan were removed from `docs/` on 2026-10-13; they remain in the git history.) None of them changes what users see.

- **The document type is stored twice.** The `document_types` table is the source of truth, but the older `doc_type` column (on `records` and `document_templates`) and the `DocumentType` enum still repeat it, and every custom type is saved there as `custom`. Removing them touches most models and controllers.
- **Very large files.** `resources/views/scan/workspace.blade.php` (15,682 lines, most of it inline JavaScript), `ml/line_markers.py` (4,035 lines), `resources/js/template-builder.js` (3,094), `resources/js/review-table.js` (2,753) and `app/Http/Controllers/DocumentTemplateController.php` (1,853) are due to be split into smaller modules. The tests that cover them are in place first. (Counted 2026-11-27.)
- **The hidden Smoke test scan.** Its button is hidden, but its code, routes and tests remain (section 2). Either show it again or remove it.
- **Archive search uses `LIKE`.** That is fast enough for a few hundred records. Once there is much more data, a FULLTEXT index on `record_fields.verified_value` would be faster, but it matches whole words only, so search results would change slightly.
- **Old migrations create and later drop `ml_jobs` and `ml_datasets`.** Model training and dataset preparation once ran from the website; that work moved to the command-line scripts in `ml/`. The migrations stay, because a migration that has already run on a database is never edited or deleted.

<?php

namespace App\Services\Lines;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Bridge to ml/line_markers.py.
 *
 * Every call is a local subprocess in the line-detection Python environment
 * (see config/services.php), except Scan and Smoke test pages when the line
 * finder service (ml/line_markers_service.py) is running: it keeps Kraken
 * loaded, so a page skips about 8 s of loading. Pages and crops never leave the machine, and the
 * Python side is the only place that knows how a line is outlined, placed in
 * a row, or cropped - this class only moves files and JSON.
 */
class LineMarkers
{
    /** Asked while a run is under way; true stops it. */
    private ?Closure $cancelled = null;

    /**
     * The same bridge, but a run is stopped - the Python process and its
     * children killed - as soon as $cancelled returns true (asked twice a
     * second), throwing LineMarkersCancelled. Cancelling a page then frees the
     * queue worker at once, instead of after the detector would have finished.
     */
    public function stoppingWhen(Closure $cancelled): static
    {
        $copy = clone $this;
        $copy->cancelled = $cancelled;

        return $copy;
    }

    /**
     * Outline, flag and crop every line on an aligned page.
     *
     * @param  array<string, mixed>  $geometry  Template aligned to the page, in page fractions.
     * @return array<string, mixed> The decoded lines.json.
     */
    public function process(string $pagePath, array $geometry, string $outDirectory): array
    {
        File::ensureDirectoryExists($outDirectory);
        $geometryPath = $outDirectory.DIRECTORY_SEPARATOR.'geometry.json';
        File::put($geometryPath, json_encode($geometry, JSON_THROW_ON_ERROR));

        $this->run(['process', '--page', $pagePath, '--geometry', $geometryPath, '--out', $outDirectory,
            '--cache', $this->cachePath($outDirectory)]);

        $linesPath = $outDirectory.DIRECTORY_SEPARATOR.'lines.json';
        if (! File::exists($linesPath)) {
            throw new LineMarkersException('Line detection finished without writing its results.');
        }

        return json_decode(File::get($linesPath), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Straighten a page, fit the template to its own table, and outline every line.
     *
     * The straightened image replaces $pagePath. The result carries the
     * rotation ("deskew"), how the template was fitted ("fit"), and the
     * geometry that was used ("geometry", page fractions).
     *
     * @param  array<string, mixed>  $geometry  Template markers as left in Align, page fractions.
     * @return array<string, mixed> The decoded lines.json.
     */
    public function detect(string $pagePath, array $geometry, string $outDirectory): array
    {
        File::ensureDirectoryExists($outDirectory);
        $geometryPath = $outDirectory.DIRECTORY_SEPARATOR.'geometry.json';
        File::put($geometryPath, json_encode($geometry, JSON_THROW_ON_ERROR));

        $this->run(['detect', '--page', $pagePath, '--geometry', $geometryPath, '--out', $outDirectory,
            '--cache', $this->cachePath($outDirectory)]);

        $linesPath = $outDirectory.DIRECTORY_SEPARATOR.'lines.json';
        if (! File::exists($linesPath)) {
            throw new LineMarkersException('Detection finished without writing its results.');
        }

        return json_decode(File::get($linesPath), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Crop one hand-drawn outline and place it in the page's grid.
     *
     * @param  list<list<float>>  $polygon  Page pixels.
     * @return array{bbox: list<int>, column_index: int|null, row: int|null, flags: list<string>}
     */
    public function crop(string $pagePath, array $polygon, string $outPath, ?string $linesPath = null): array
    {
        File::ensureDirectoryExists(dirname($outPath));
        $polygonPath = $outPath.'.polygon.json';
        File::put($polygonPath, json_encode($polygon, JSON_THROW_ON_ERROR));

        try {
            $arguments = ['crop', '--page', $pagePath, '--polygon', $polygonPath, '--out', $outPath];
            if ($linesPath !== null && File::exists($linesPath)) {
                array_push($arguments, '--lines', $linesPath);
            }

            $result = $this->run($arguments);
        } finally {
            File::delete($polygonPath);
        }

        return [
            'bbox' => $result['bbox'] ?? [0, 0, 0, 0],
            'column_index' => $result['column_index'] ?? null,
            'row' => $result['row'] ?? null,
            'flags' => $result['flags'] ?? [],
        ];
    }

    /**
     * Printed rules on a template sample, with a suggested ledger grid. With
     * $flex ("Detect from sample") also that table bent onto the sample as
     * Snap to table bends a staff page's grid ("flex", or null): a second or
     * two more, so the printed lines asked for as a sample opens go without.
     *
     * @return array<string, mixed>
     */
    public function grid(string $imagePath, bool $flex = false): array
    {
        return $this->run(['grid', '--page', $imagePath, ...($flex ? ['--flex'] : [])]);
    }

    /**
     * Snap to table: the markers bent onto the page's table (about two seconds, no
     * handwriting is detected), plus printed lines for magnetic edges. With
     * $linesOnly only the page's printed lines are found, nothing is fitted.
     *
     * @param  array<string, mixed>  $geometry
     * @return array{fit: array<string, mixed>, geometry: array<string, mixed>, lines: array{vertical: list<float>, horizontal: list<float>}, size: list<int>}
     */
    public function snap(string $imagePath, array $geometry, bool $linesOnly = false): array
    {
        $geometryPath = tempnam(sys_get_temp_dir(), 'crms-snap-');
        File::put($geometryPath, json_encode($geometry, JSON_THROW_ON_ERROR));
        try {
            return $this->run(['snap', '--page', $imagePath, '--geometry', $geometryPath, ...($linesOnly ? ['--lines-only'] : [])]);
        } finally {
            File::delete($geometryPath);
        }
    }

    /**
     * Align step, "4 corners": Snap to table from the table's four corners
     * clicked on the page (page fractions), for a page Snap cannot find the
     * table on. The markers' own columns and fields are kept and bent onto the
     * page from there; $rows, when another number than the markers have,
     * spreads that many rows evenly between the first and last row line.
     * Markers with no columns (all deleted) get a new grid of $rows by
     * $columns inside the corners instead. $edgePoints: extra dots clicked on
     * the outline where the page curls; the grid starts bent through them.
     *
     * @param  array<string, mixed>  $geometry
     * @param  list<array{0: float, 1: float}>  $corners
     * @param  list<array{0: float, 1: float}>  $edgePoints
     * @return array{fit: array<string, mixed>, geometry: array<string, mixed>, lines: array{vertical: list<float>, horizontal: list<float>}, size: list<int>}
     */
    public function snapFromCorners(string $imagePath, array $geometry, array $corners, ?int $rows = null, ?int $columns = null, array $edgePoints = []): array
    {
        $geometryPath = tempnam(sys_get_temp_dir(), 'crms-snap-');
        $cornersPath = tempnam(sys_get_temp_dir(), 'crms-corners-');
        File::put($geometryPath, json_encode($geometry, JSON_THROW_ON_ERROR));
        File::put($cornersPath, json_encode($corners, JSON_THROW_ON_ERROR));
        $edgePath = null;
        if ($edgePoints !== []) {
            $edgePath = tempnam(sys_get_temp_dir(), 'crms-edge-points-');
            File::put($edgePath, json_encode($edgePoints, JSON_THROW_ON_ERROR));
        }
        try {
            return $this->run(['snap', '--page', $imagePath, '--geometry', $geometryPath, '--corners', $cornersPath,
                ...($rows !== null ? ['--rows', (string) $rows] : []),
                ...($columns !== null ? ['--columns', (string) $columns] : []),
                ...($edgePath !== null ? ['--edge-points', $edgePath] : [])]);
        } finally {
            File::delete($geometryPath);
            File::delete($cornersPath);
            if ($edgePath !== null) {
                File::delete($edgePath);
            }
        }
    }

    /**
     * A grid of $rows rows and $columns columns inside four corners clicked on a
     * template sample (page fractions), bent onto its printed rules, as the
     * Align step's "4 corners" places one: the outline as clicked is the
     * grid's frame. $rows null: counted on the sample between the corners.
     *
     * With $layout (the layout's own columns, [left, right] shares of its
     * table's width) those columns are kept and bent onto the page instead.
     * $edgePoints: extra dots clicked on the outline where the page curls.
     *
     * @param  list<array{0: float, 1: float}>  $corners
     * @param  list<array{0: float, 1: float}>|null  $layout
     * @param  list<array{0: float, 1: float}>  $edgePoints
     * @return array{columns: list<array<string, mixed>>, ruled_ys: list<float>, tilts: list<float>, bends: list<mixed>, estimated: list<int>, counted?: bool}
     */
    public function corners(string $imagePath, array $corners, ?int $rows, int $columns, ?array $layout = null, array $edgePoints = []): array
    {
        $cornersPath = tempnam(sys_get_temp_dir(), 'crms-corners-');
        File::put($cornersPath, json_encode($corners, JSON_THROW_ON_ERROR));
        $layoutPath = null;
        if ($layout !== null) {
            $layoutPath = tempnam(sys_get_temp_dir(), 'crms-corners-layout-');
            File::put($layoutPath, json_encode($layout, JSON_THROW_ON_ERROR));
        }
        $edgePath = null;
        if ($edgePoints !== []) {
            $edgePath = tempnam(sys_get_temp_dir(), 'crms-edge-points-');
            File::put($edgePath, json_encode($edgePoints, JSON_THROW_ON_ERROR));
        }
        try {
            return $this->run(['corners', '--page', $imagePath, '--corners', $cornersPath,
                ...($rows !== null ? ['--rows', (string) $rows] : []),
                '--columns', (string) $columns,
                ...($layoutPath !== null ? ['--layout', $layoutPath] : []),
                ...($edgePath !== null ? ['--edge-points', $edgePath] : [])]);
        } finally {
            File::delete($cornersPath);
            if ($layoutPath !== null) {
                File::delete($layoutPath);
            }
            if ($edgePath !== null) {
                File::delete($edgePath);
            }
        }
    }

    /**
     * Where a page keeps what the detector found, so scanning it again with
     * moved markers reuses that instead of detecting the page a second time.
     * It is kept under a fingerprint of the page image, so a straightened or
     * replaced page is detected afresh.
     */
    private function cachePath(string $outDirectory): string
    {
        return $outDirectory.DIRECTORY_SEPARATOR.'detector.json';
    }

    /**
     * The interpreter that runs line_markers.py.
     *
     * An explicit LINE_MARKERS_PYTHON wins. Otherwise the Kraken environment is
     * used when it exists, then the project's main environment, which can still
     * crop older templates' rectangles but cannot detect lines.
     */
    public function python(): string
    {
        $configured = config('services.line_markers.python');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        foreach ([
            'ml/.venv-kraken/Scripts/python.exe',
            'ml/.venv-kraken/bin/python',
            '.venv/Scripts/python.exe',
            '.venv/bin/python',
        ] as $candidate) {
            if (File::exists(base_path($candidate))) {
                return base_path($candidate);
            }
        }

        return 'python';
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, mixed>
     */
    private function run(array $arguments): array
    {
        // Pages go to the line finder service when it answers; anything else,
        // or a service that is not running, runs the script as before.
        if (in_array($arguments[0] ?? '', self::SERVICE_COMMANDS, true)) {
            $summary = $this->runOnService($arguments);
            if ($summary !== null) {
                return $this->checked($summary, '');
            }
        }

        $systemRoot = getenv('SystemRoot') ?: (getenv('SYSTEMROOT') ?: 'C:\\Windows');
        $windir = getenv('WINDIR') ?: $systemRoot;
        $path = getenv('PATH') ?: '';
        $temp = getenv('TEMP') ?: (getenv('TMP') ?: sys_get_temp_dir());

        $pending = Process::timeout((int) config('services.line_markers.timeout', 600))
            ->path(base_path())
            ->env([
                'PYTHONIOENCODING' => 'utf-8',
                'PYTHONWARNINGS' => 'ignore',
                'PYTHONHASHSEED' => '0',
                'SystemRoot' => $systemRoot,
                'SYSTEMROOT' => $systemRoot,
                'WINDIR' => $windir,
                'PATH' => $path,
                'TEMP' => $temp,
                'TMP' => $temp,
                'LINE_MARKERS_DEVICE' => (string) config('services.line_markers.device', 'auto'),
                'LINE_MARKERS_WORKERS' => (string) config('services.line_markers.workers', 4),
            ]);
        $command = [$this->python(), config('services.line_markers.script'), ...$arguments];

        if ($this->cancelled === null) {
            $result = $pending->run($command);
        } else {
            $process = $pending->start($command);
            while ($process->running()) {
                if (($this->cancelled)()) {
                    $process->stop(1);
                    throw new LineMarkersCancelled('Line detection was stopped: the page was cancelled.');
                }
                $process->ensureNotTimedOut();
                usleep(500_000);
            }
            $result = $process->wait();
        }

        $summary = $this->lastJsonLine($result->output());

        if (! $result->successful()) {
            $summary['ok'] = false;
        }

        return $this->checked($summary, trim($result->errorOutput()));
    }

    /**
     * The summary, or the reason it failed as a LineMarkersException.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function checked(array $summary, string $errorOutput): array
    {
        if (($summary['ok'] ?? false) !== true) {
            $reason = $summary['error'] ?? ($errorOutput ?: 'no output');
            throw new LineMarkersException('Line detection failed: '.mb_strimwidth($reason, 0, 400, '…'));
        }

        return $summary;
    }

    /** What the line finder service does; the rest always runs as a script (see ml/line_markers_service.py). */
    private const SERVICE_COMMANDS = ['process', 'detect'];

    /** Set for a while after the service did not answer, so pages go straight to the script. */
    private const SERVICE_DOWN_KEY = 'line_markers.service_down';

    private const SERVICE_DOWN_SECONDS = 120;

    /** How long a cancelled page waits for the service to finish it (a page takes about 13 s). */
    private const CANCEL_WAIT_SECONDS = 120;

    /**
     * Run a page on the line finder service: its summary, or null when the
     * service is not set up or not running (the script then does the page).
     * A service that goes away during the page fails it (see $lost).
     *
     * @param  list<string>  $arguments
     * @return array<string, mixed>|null
     */
    private function runOnService(array $arguments): ?array
    {
        $url = rtrim((string) config('services.line_markers.service_url'), '/');
        if ($url === '' || Cache::get(self::SERVICE_DOWN_KEY)) {
            return null;
        }

        $http = fn (): PendingRequest => Http::baseUrl($url)
            ->withHeaders(['X-CRMS-Service-Key' => (string) config('services.ocr.upload_secret')])
            ->acceptJson()
            // A running service on this machine answers in milliseconds; one that
            // is not running would keep Windows retrying for 2 s.
            ->connectTimeout(0.5)
            ->timeout(10);

        try {
            $started = $http()->post('/jobs', ['argv' => $arguments]);
        } catch (ConnectionException) {
            Cache::put(self::SERVICE_DOWN_KEY, true, self::SERVICE_DOWN_SECONDS);

            return null;
        }
        $id = $started->successful() ? $started->json('id') : null;
        if (! is_string($id) || $id === '') {
            report(new LineMarkersException('The line finder service refused a page (HTTP '.$started->status().'); the script did it instead.'));

            return null;
        }

        // The service cannot stop a page halfway: it finishes it unseen. Wait for
        // that before giving up on the page, or the page's folder could be
        // deleted (cancelled) or scanned again while the service still writes
        // crops into it, and those crops would be left behind. The service
        // does one page at a time, so the next page would wait for it anyway.
        $stopAndWait = function () use ($http, $id): void {
            try {
                $http()->post("/jobs/{$id}/cancel");
                $until = microtime(true) + self::CANCEL_WAIT_SECONDS;
                while (microtime(true) < $until) {
                    $status = $http()->get("/jobs/{$id}");
                    if ($status->status() === 404 || $status->json('state') === 'done') {
                        return;
                    }
                    usleep(300_000);
                }
            } catch (Throwable) {
                // The service is gone: nothing is writing any more.
            }
        };
        $deadline = microtime(true) + (int) config('services.line_markers.timeout', 600);
        $missed = 0;
        // Lost during the page: it may be half written (a tilted page already
        // straightened), so it is not done again here; it fails, and scanning it
        // again starts from the image its markers were placed on.
        $lost = fn (): LineMarkersException => new LineMarkersException(
            'Line detection failed: the line finder service stopped while working on this page. Scan it again.'
        );

        while (true) {
            usleep(300_000);
            if ($this->cancelled !== null && ($this->cancelled)()) {
                $stopAndWait();
                throw new LineMarkersCancelled('Line detection was stopped: the page was cancelled.');
            }
            if (microtime(true) > $deadline) {
                $stopAndWait();
                throw new LineMarkersException('Line detection failed: it took longer than '.config('services.line_markers.timeout', 600).' s.');
            }

            try {
                $status = $http()->get("/jobs/{$id}");
            } catch (ConnectionException) {
                // A moment's hiccup is waited out; a service that stopped is not.
                if (++$missed >= 10) {
                    Cache::put(self::SERVICE_DOWN_KEY, true, self::SERVICE_DOWN_SECONDS);
                    throw $lost();
                }

                continue;
            }
            $missed = 0;

            if ($status->status() === 404) {
                throw $lost();  // The service restarted and lost the page.
            }
            if ($status->successful() && $status->json('state') === 'done') {
                $summary = $status->json('summary');

                return is_array($summary) ? $summary : ['ok' => false, 'error' => 'The line finder service sent no result.'];
            }
        }
    }

    /**
     * The script prints one JSON summary as its last stdout line; libraries may
     * print other things before it.
     *
     * @return array<string, mixed>
     */
    private function lastJsonLine(string $output): array
    {
        $lines = preg_split('/\R/', trim($output)) ?: [];

        foreach (array_reverse($lines) as $line) {
            $decoded = json_decode(trim($line), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }
}

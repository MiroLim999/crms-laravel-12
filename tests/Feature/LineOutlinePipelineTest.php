<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Jobs\ProcessDocumentPage;
use App\Models\CivilRecord;
use App\Models\DocumentPage;
use App\Models\DocumentTemplate;
use App\Models\OcrModel;
use App\Models\PageLine;
use App\Models\PageRun;
use App\Models\User;
use App\Services\Lines\LineMarkers;
use App\Services\Lines\LineMarkersCancelled;
use App\Services\Lines\LineMarkersException;
use App\Services\Lines\PageLineReader;
use App\Services\Ocr\OcrServiceException;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Align -> line detection job -> Verify -> manual fix -> submit, with the
 * Python detector replaced by a stub that writes crops like line_markers.py
 * and the TrOCR service faked over HTTP.
 */
class LineOutlinePipelineTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $ocrCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->makeStarterLayouts();
        OcrModel::create(['key' => 'test-model', 'label' => 'Test model']);

        $this->ocrCalls = [];
        Http::fake([
            '*/ocr' => function (HttpRequest $request) {
                $this->ocrCalls[] = $request->data();

                return Http::response([
                    'results' => array_map(fn (array $field) => [
                        'name' => $field['name'],
                        'text' => 'read '.$field['name'],
                        'confidence' => 88.5,
                    ], $request->data()['fields']),
                    'model' => 'Test model',
                    'modelKey' => 'test-model',
                ]);
            },
        ]);
    }

    public function test_finishing_align_stores_the_page_and_queues_line_detection(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $template = $this->ledgerTemplate();

        $response = $this->actingAs($user)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $template->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
            ]);

        $response->assertAccepted()->assertJsonPath('status', DocumentPage::STATUS_QUEUED);
        $page = DocumentPage::firstOrFail();
        $this->assertSame([800, 600], [$page->width, $page->height]);
        $this->assertSame(['Name', 'Date'], array_column($page->geometry['columns'], 'name'));
        Storage::disk('local')->assertExists($page->image_path);
        Queue::assertPushed(ProcessDocumentPage::class, fn ($job) => $job->pageId === $page->getKey());
    }

    public function test_tilted_markers_reach_the_line_detector_with_their_angles(): void
    {
        Queue::fake();
        $geometry = $this->geometry();
        // The user tilted each column and one field, each on its own.
        $geometry['columns'][0]['angle'] = 2.04;
        $geometry['columns'][1]['angle'] = -1.26;
        $geometry['fields'] = [
            ['name' => 'Remarks', 'box' => [0.1, 0.8, 0.3, 0.05], 'angle' => -6],
            ['name' => 'Page', 'box' => [0.6, 0.8, 0.1, 0.05], 'angle' => 0],
        ];

        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $this->ledgerTemplate()->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($geometry, JSON_THROW_ON_ERROR),
            ])
            ->assertAccepted();

        $stored = DocumentPage::firstOrFail()->geometry;
        $this->assertEquals([2.0, -1.3], array_column($stored['columns'], 'angle'));
        $this->assertEquals(-6.0, $stored['fields'][0]['angle']);
        $this->assertArrayNotHasKey('angle', $stored['fields'][1]);
    }

    public function test_a_marker_person_group_past_the_field_limit_is_refused(): void
    {
        Queue::fake();
        $geometry = $this->geometry();
        $geometry['fields'] = [
            ['name' => 'Remarks', 'box' => [0.1, 0.8, 0.3, 0.05], 'person_group' => 451, 'person_field_order' => 0],
        ];

        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $this->ledgerTemplate()->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($geometry, JSON_THROW_ON_ERROR),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('geometry.fields.0.person_group');

        $this->assertDatabaseCount('document_pages', 0);
        Queue::assertNothingPushed();
    }

    public function test_a_scan_the_detector_straightened_keeps_the_straightened_page(): void
    {
        $inner = $this->stubMarkers();
        $this->app->instance(LineMarkers::class, new class($inner) extends LineMarkers
        {
            public function __construct(private readonly LineMarkers $inner) {}

            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                // A tilted grid: line_markers.py straightened the page first.
                return [...$this->inner->process($pagePath, $geometry, $outDirectory),
                    'size' => [830, 640], 'deskew' => 2.0, 'geometry' => [...$geometry, 'ruled_ys' => [0.11, 0.21, 0.31, 0.41]]];
            }
        });
        $page = $this->storedPage();

        ProcessDocumentPage::dispatchSync($page->getKey());

        $page->refresh();
        $this->assertSame(DocumentPage::STATUS_READY, $page->status);
        $this->assertSame([830, 640], [$page->width, $page->height]);
        $this->assertSame(2.0, $page->deskew_degrees);
        $this->assertSame([0.11, 0.21, 0.31, 0.41], $page->geometry['ruled_ys']);
    }

    public function test_a_cancelled_page_is_dropped_by_the_worker_with_its_files(): void
    {
        $this->app->instance(LineMarkers::class, $this->stubMarkers());
        $page = $this->storedPage();

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.cancel', $page))
            ->assertOk()
            ->assertJsonPath('status', DocumentPage::STATUS_CANCELLED);

        ProcessDocumentPage::dispatchSync($page->getKey(), ProcessDocumentPage::MODE_DETECT);

        $this->assertNull(DocumentPage::find($page->getKey()));
        Storage::disk('local')->assertMissing($page->image_path);
        $this->assertSame([], $this->ocrCalls);
    }

    public function test_each_run_is_kept_for_the_dashboard_after_its_page_is_gone(): void
    {
        $this->app->instance(LineMarkers::class, $this->stubMarkers());

        // A finished Detect, a finished Scan, and a cancelled one that never started.
        $detected = $this->storedPage();
        ProcessDocumentPage::dispatchSync($detected->getKey(), ProcessDocumentPage::MODE_DETECT);
        ProcessDocumentPage::dispatchSync($detected->getKey(), ProcessDocumentPage::MODE_READ);

        $cancelled = $this->storedPage();
        $this->actingAs($cancelled->creator)->postJson(route('documents.pages.cancel', $cancelled))->assertOk();
        ProcessDocumentPage::dispatchSync($cancelled->getKey(), ProcessDocumentPage::MODE_DETECT);
        $this->assertNull(DocumentPage::find($cancelled->getKey()));

        $runs = PageRun::query()->orderBy('id')->get();
        $this->assertSame(
            [['detect', 'completed'], ['read', 'completed'], ['detect', 'cancelled']],
            $runs->map(fn (PageRun $run) => [$run->mode, $run->outcome])->all(),
        );
        $this->assertSame($detected->created_by, $runs[0]->user_id);
        $this->assertNotNull($runs[0]->duration_ms);
        $this->assertGreaterThan(0, $runs[0]->lines);
        $this->assertSame('test-model', $runs[0]->ocr_model_key);
        $this->assertNull($runs[2]->duration_ms, 'A run cancelled while waiting never started.');
        $this->assertNull($runs[0]->read_ms, 'Detect reads nothing.');
        $this->assertNotNull($runs[1]->read_ms, 'A Scan says how long the reading took.');
    }

    /**
     * The progress window paces its ring by how long this machine's last scans
     * took, so a faster or slower computer needs no setting.
     */
    public function test_the_progress_window_is_paced_by_this_machines_last_scans(): void
    {
        // No scan yet: the defaults.
        $this->assertSame(['find' => 20.0, 'read' => 5.0, 'detect' => 20.0], PageRun::typicalSeconds());

        $user = User::factory()->create();
        $run = fn (string $mode, string $outcome, ?int $ms, ?int $readMs = null) => PageRun::create([
            'user_id' => $user->getKey(), 'mode' => $mode, 'outcome' => $outcome,
            'duration_ms' => $ms, 'read_ms' => $readMs,
        ]);
        // Ten full scans: lines found in 11-20 s, read in 2-11 s.
        foreach (range(1, 10) as $k) {
            $run('full', PageRun::COMPLETED, (10 + $k) * 1000 + (1 + $k) * 1000, (1 + $k) * 1000);
        }
        $run('detect', PageRun::COMPLETED, 18_400);
        // Not counted: a failed scan, and one cancelled before it began.
        $run('full', PageRun::FAILED, 500_000, 400_000);
        $run('detect', PageRun::CANCELLED, null);

        // Of the last five (16-20 s and 7-11 s), the time four stayed within:
        // a step is more often early than late.
        $this->assertSame(['find' => 19.0, 'read' => 10.0, 'detect' => 18.4], PageRun::typicalSeconds());

        // One slow scan (30 s) does not set the pace, but it pushes the oldest out.
        $run('full', PageRun::COMPLETED, 31_000, 1_000);
        $this->assertSame(20.0, PageRun::typicalSeconds()['find']);

        // The Align page is given these numbers.
        $this->actingAs($user)
            ->get(route('documents.workspace', ['type' => $this->ledgerTemplate()->documentTypeDefinition->key]))
            ->assertOk()
            ->assertViewHas('scanSeconds', PageRun::typicalSeconds())
            ->assertSee('scanSeconds: {"find":20', escape: false);
    }

    public function test_cancelling_while_the_lines_are_found_stops_the_detector_and_drops_the_page(): void
    {
        $markers = new class extends LineMarkers
        {
            public ?Closure $cancelled = null;

            public function stoppingWhen(Closure $cancelled): static
            {
                $this->cancelled = $cancelled;

                return $this;
            }

            public function detect(string $pagePath, array $geometry, string $outDirectory): array
            {
                // The user presses Cancel while the detector is running.
                DocumentPage::query()->update(['status' => DocumentPage::STATUS_CANCELLED]);
                if ($this->cancelled !== null && ($this->cancelled)()) {
                    throw new LineMarkersCancelled('Line detection was stopped: the page was cancelled.');
                }

                throw new LineMarkersException('The detector was not told the page was cancelled.');
            }
        };
        $this->app->instance(LineMarkers::class, $markers);
        $page = $this->storedPage();

        ProcessDocumentPage::dispatchSync($page->getKey(), ProcessDocumentPage::MODE_DETECT);

        $this->assertNull(DocumentPage::find($page->getKey()));
        Storage::disk('local')->assertMissing($page->image_path);
    }

    public function test_a_cancelled_detector_process_is_killed_rather_than_left_to_finish(): void
    {
        // A stand-in detector that takes 2 s and leaves a mark if it finishes.
        $folder = Storage::disk('local')->path('slow');
        File::ensureDirectoryExists($folder);
        $finished = $folder.'/finished';
        File::put($folder.'/slow.php', '<?php sleep(2); file_put_contents('.var_export($finished, true).', "yes");');
        config(['services.line_markers.python' => PHP_BINARY, 'services.line_markers.script' => $folder.'/slow.php']);

        $started = microtime(true);
        try {
            app(LineMarkers::class)
                ->stoppingWhen(fn () => microtime(true) - $started > 0.3)
                ->detect('page.png', $this->geometry(), $folder);
            $this->fail('The run was not stopped.');
        } catch (LineMarkersCancelled) {
            $this->assertLessThan(1.5, microtime(true) - $started);
        }

        usleep(2_500_000);
        $this->assertFileDoesNotExist($finished);
    }

    public function test_a_read_stops_at_the_next_batch_once_it_is_cancelled(): void
    {
        $page = $this->detectedPage();

        app(PageLineReader::class)->read($page, $page->lines()->get(), fn () => true);

        $this->assertSame([], $this->ocrCalls);
        $this->assertSame(0, $page->lines()->whereNotNull('ocr_text')->count());
    }

    public function test_cancelling_the_read_of_a_detect_result_keeps_the_result(): void
    {
        $page = $this->detectedPage();
        $page->forceFill(['status' => DocumentPage::STATUS_READING])->save();

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.cancel', $page), ['keep_detection' => true])
            ->assertOk()
            ->assertJsonPath('status', DocumentPage::STATUS_DETECTED);

        $this->assertSame(3, $page->lines()->count());
        // Read again from there, as Scan with OCR would.
        $this->actingAs($page->creator)->postJson(route('documents.pages.read', $page))->assertAccepted();
    }

    public function test_a_page_queued_again_without_its_file_gets_its_own_copy_of_the_original(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $template = $this->ledgerTemplate();
        $disk = Storage::disk('local');
        $upload = fn (array $extra) => $this->actingAs($user)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $template->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                'batch_key' => 'batch_9_xyz',
                'defer_scan' => '1',
                ...$extra,
            ]);

        // Queued first with its file.
        $first = $upload(['scan' => UploadedFile::fake()->create('BOOK (page 1).pdf', 12, 'application/pdf')])->assertAccepted();
        $firstPath = $first->json('workspaceScanPath');
        $disk->assertExists($firstPath);

        // Re-aligned after a resume (no file at hand): the server copies the original.
        $second = $upload(['scan_from_page' => $first->json('id')])->assertAccepted();
        $secondId = $second->json('id');
        $secondPath = "documents/workspace/batch_9_xyz/{$secondId}-BOOK__page_1_.pdf";
        $second->assertJsonPath('workspaceScanPath', $secondPath);
        $disk->assertExists($secondPath);
        $this->assertSame($disk->get($firstPath), $disk->get($secondPath));

        // The copy is the new page's own: the old page's original going does not take it.
        $disk->delete($firstPath);
        $disk->assertExists($secondPath);

        // An original that is gone is refused, and nothing is stored for it.
        $before = DocumentPage::count();
        $upload(['scan_from_page' => $first->json('id')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scan_from_page');
        $this->assertSame($before, DocumentPage::count());

        // Another account's page is never copied from.
        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $template->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                'scan_from_page' => $secondId,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scan_from_page');
    }

    public function test_a_smoke_tested_page_queued_again_without_its_file_gets_a_copy_too(): void
    {
        $page = $this->detectedPage();
        Queue::fake();
        // An earlier page of the same user, queued with its file.
        $earlier = $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $page->document_template_id,
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                'scan' => UploadedFile::fake()->create('BOOK (page 2).pdf', 12, 'application/pdf'),
                'batch_key' => 'batch_9_xyz',
                'defer_scan' => '1',
            ])->assertAccepted();

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.queue', $page), [
                'scan_from_page' => $earlier->json('id'),
                'batch_key' => 'batch_9_xyz',
            ])
            ->assertOk()
            ->assertJsonPath('workspaceScanPath', "documents/workspace/batch_9_xyz/{$page->getKey()}-BOOK__page_2_.pdf");
        Storage::disk('local')->assertExists("documents/workspace/batch_9_xyz/{$page->getKey()}-BOOK__page_2_.pdf");
    }

    public function test_a_smoke_tested_page_joins_a_batch_queue_as_it_is(): void
    {
        $page = $this->detectedPage();
        // Queuing it starts nothing: Scan all reads it later.
        Queue::fake();

        $response = $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.queue', $page), [
                'scan' => UploadedFile::fake()->create('BIRTHS-1995 (page 3).pdf', 12, 'application/pdf'),
                'batch_key' => 'batch_123_abc',
            ]);

        $path = "documents/workspace/batch_123_abc/{$page->getKey()}-BIRTHS-1995__page_3_.pdf";
        $response->assertOk()
            ->assertJsonPath('id', $page->getKey())
            ->assertJsonPath('status', DocumentPage::STATUS_DETECTED)
            ->assertJsonPath('workspaceScanPath', $path);
        Storage::disk('local')->assertExists($path);
        // Its lines are kept: Scan all only reads them.
        $this->assertSame(3, $page->lines()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_smoke_tested_page_queued_with_read_is_read_at_once(): void
    {
        $page = $this->detectedPage();
        Queue::fake();

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.queue', $page), [
                'scan' => UploadedFile::fake()->create('BIRTHS-1995 (page 3).pdf', 12, 'application/pdf'),
                'batch_key' => 'batch_123_abc',
                'read' => '1',
            ])
            ->assertAccepted()
            ->assertJsonPath('id', $page->getKey())
            ->assertJsonPath('status', DocumentPage::STATUS_READING);

        // Its lines are read as Smoke test left them: nothing is detected again.
        Queue::assertPushed(ProcessDocumentPage::class, fn ($job) => $job->pageId === $page->getKey()
            && $job->mode === ProcessDocumentPage::MODE_READ);
        $this->assertSame(3, $page->lines()->count());
    }

    public function test_only_a_smoke_tested_page_of_ones_own_joins_a_batch_queue(): void
    {
        $scan = fn () => ['scan' => UploadedFile::fake()->create('scan.pdf', 12, 'application/pdf')];

        $read = $this->processedPage();
        $this->actingAs($read->creator)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.queue', $read), $scan())
            ->assertStatus(409);

        $detected = $this->detectedPage();
        $this->actingAs(User::factory()->create())->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.queue', $detected), $scan())
            ->assertNotFound();
        $this->actingAs($detected->creator)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.queue', $detected), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scan');
    }

    public function test_a_finished_page_or_someone_elses_cannot_be_cancelled(): void
    {
        $page = $this->processedPage();

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.cancel', $page))
            ->assertOk()
            ->assertJsonPath('status', DocumentPage::STATUS_READY);
        $this->actingAs(User::factory()->create())
            ->postJson(route('documents.pages.cancel', $page))
            ->assertNotFound();
    }

    public function test_snap_to_table_returns_the_fitted_markers_and_printed_lines_without_storing_anything(): void
    {
        Queue::fake();
        $this->app->instance(LineMarkers::class, $this->stubMarkers());

        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
            ])
            ->assertOk()
            ->assertJsonPath('fitted', true)
            ->assertJsonPath('geometry.columns.0.box', [0.06, 0.11, 0.44, 0.3])
            // The rows are the page's: four printed rows where the template has three.
            ->assertJsonPath('geometry.ruled_ys', [0.11, 0.21, 0.31, 0.41, 0.51])
            ->assertJsonPath('rows', ['from_page' => true, 'count' => 4, 'template' => 3, 'estimated' => [4]])
            ->assertJsonPath('lines.vertical', [0.06, 0.5, 0.8]);

        $this->assertSame(0, DocumentPage::count());
        Queue::assertNothingPushed();

        $this->actingAs(User::factory()->create())
            ->postJson(route('documents.pages.snap'), ['geometry_json' => json_encode($this->geometry())])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');
    }

    public function test_column_edges_a_square_moved_sideways_reach_the_scan_as_points_top_to_bottom(): void
    {
        $markers = new class extends LineMarkers
        {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct() {}

            public function snap(string $imagePath, array $geometry, bool $linesOnly = false): array
            {
                $this->calls[] = $geometry;

                return ['fit' => ['fitted' => false], 'geometry' => $geometry, 'size' => [800, 600],
                    'lines' => ['vertical' => [], 'horizontal' => []]];
            }
        };
        $this->app->instance(LineMarkers::class, $markers);
        $user = User::factory()->create();
        // Column 1's right edge and column 2's left edge are one square: both get the same points (given
        // here bottom to top: they are sent top to bottom). Nothing else moved.
        $edge = [[0.55, 0.4], [0.5, 0.1]];
        $post = fn (array $edges) => $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry() + ['column_edges' => $edges], JSON_THROW_ON_ERROR),
            ]);

        $post([[null, $edge], [$edge, null]])->assertOk();
        $this->assertSame([[null, [[0.5, 0.1], [0.55, 0.4]]], [[[0.5, 0.1], [0.55, 0.4]], null]],
            $markers->calls[0]['column_edges']);

        // One pair per column or they are left out (the edges are found on the page), and so are empty ones.
        $post([[null, $edge]])->assertOk();
        $this->assertArrayNotHasKey('column_edges', $markers->calls[1]);
        $post([[null, null], [null, null]])->assertOk();
        $this->assertArrayNotHasKey('column_edges', $markers->calls[2]);
        // A point off the page is refused.
        $post([[null, [[0.5, 0.1], [1.4, 0.4]]], [null, null]])->assertUnprocessable();
    }

    public function test_four_corners_clicked_in_align_snap_the_grid_from_there(): void
    {
        $markers = new class extends LineMarkers
        {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct() {}

            public function snap(string $imagePath, array $geometry, bool $linesOnly = false): array
            {
                $this->calls[] = ['snap' => true];

                return ['fit' => ['fitted' => false], 'geometry' => $geometry, 'size' => [800, 600],
                    'lines' => ['vertical' => [], 'horizontal' => []]];
            }

            public function snapFromCorners(string $imagePath, array $geometry, array $corners, ?int $rows = null, ?int $columns = null, array $edgePoints = []): array
            {
                $this->calls[] = ['corners' => $corners, 'rows' => $rows, ...($columns !== null ? ['columns' => $columns] : []),
                    ...($edgePoints !== [] ? ['edge_points' => $edgePoints] : [])];
                if ($corners[0] === [0.5, 0.5]) {
                    throw new LineMarkersException('Line detection failed: ValueError: The four corners are too close together: click the corners of the whole table.');
                }

                return ['fit' => ['fitted' => true, 'flexible' => true, 'corners' => true,
                    'rows' => ['from_page' => true, 'count' => 3, 'template' => 3, 'estimated' => [2]],
                    'ruled_tilts' => [0.0, 0.0, 0.0, 0.0], 'ruled_bends' => [null, null, null, null]],
                    'geometry' => $geometry, 'size' => [800, 600],
                    'lines' => ['vertical' => [0.05, 0.8], 'horizontal' => [0.1, 0.4]]];
            }
        };
        $this->app->instance(LineMarkers::class, $markers);
        $user = User::factory()->create();
        $post = fn (array $extra) => $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                ...$extra,
            ]);
        $corners = [[0.05, 0.1], [0.8, 0.1], [0.8, 0.4], [0.05, 0.4]];

        $post(['corners' => $corners, 'rows' => 3])
            ->assertOk()
            ->assertJsonPath('fitted', true)
            ->assertJsonPath('rows.estimated', [2])
            ->assertJsonPath('lines.vertical', [0.05, 0.8]);
        // The corners reach line_markers.py as clicked, with the rows; Snap's own search is not run.
        $this->assertSame([['corners' => $corners, 'rows' => 3]], $markers->calls);

        // Without rows the markers' own are kept.
        $post(['corners' => $corners])->assertOk();
        $this->assertNull($markers->calls[1]['rows']);

        // A page whose columns were all deleted: the columns typed for its new grid reach the script too.
        $post(['corners' => $corners, 'rows' => 20, 'columns' => 11])->assertOk();
        $this->assertSame(['corners' => $corners, 'rows' => 20, 'columns' => 11], array_pop($markers->calls));

        // Extra dots double-clicked onto a curled outline reach the script too.
        $edgePoints = [[0.4, 0.12], [0.81, 0.25]];
        $post(['corners' => $corners, 'rows' => 3, 'edge_points' => $edgePoints])->assertOk();
        $this->assertSame(['corners' => $corners, 'rows' => 3, 'edge_points' => $edgePoints], array_pop($markers->calls));

        // Corners too close together: the reason in plain words, without the script's prefix.
        $post(['corners' => [[0.5, 0.5], [0.51, 0.5], [0.51, 0.51], [0.5, 0.51]]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The four corners are too close together: click the corners of the whole table.');

        // Three corners, or one off the page, are refused before anything runs.
        $post(['corners' => array_slice($corners, 0, 3)])->assertUnprocessable()->assertJsonValidationErrors('corners');
        $post(['corners' => [[0.05, 0.1], [1.3, 0.1], [0.8, 0.4], [0.05, 0.4]]])
            ->assertUnprocessable()->assertJsonValidationErrors('corners.1.0');
        $post(['corners' => $corners, 'rows' => 0])->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->assertCount(3, $markers->calls);

        // No corners: Snap to table as before.
        $post([])->assertOk()->assertJsonPath('fitted', false);
        $this->assertSame(['snap' => true], $markers->calls[3]);
    }

    public function test_snap_to_table_sends_bent_row_lines_and_returns_the_grid_bent_onto_the_page(): void
    {
        $markers = new class extends LineMarkers
        {
            /** @var list<array{geometry: array<string, mixed>, linesOnly: bool}> */
            public array $calls = [];

            public function __construct() {}

            public function snap(string $imagePath, array $geometry, bool $linesOnly = false): array
            {
                $this->calls[] = ['geometry' => $geometry, 'linesOnly' => $linesOnly];
                $fit = $linesOnly ? ['fitted' => false] : [
                    'fitted' => true, 'flexible' => true,
                    'rows' => ['from_page' => true, 'count' => 3, 'template' => 3, 'estimated' => []],
                    'ruled_tilts' => [0.0, 0.4, 0.0, 0.0],
                    'ruled_bends' => [null, [[0.0, 0.004], [0.004, 0.0]], null, null],
                ];

                return ['fit' => $fit, 'geometry' => $geometry, 'size' => [800, 600],
                    'lines' => ['vertical' => [0.05], 'horizontal' => [0.1]]];
            }
        };
        $this->app->instance(LineMarkers::class, $markers);
        $bent = [[0.05, 0.2], [0.5, 0.21], [0.8, 0.2]];
        $geometry = $this->geometry() + ['ruled_paths' => [
            [[0.05, 0.1], [0.8, 0.1]], $bent, [[0.8, 0.3], [0.05, 0.3]], [[0.05, 0.4], [0.8, 0.4]],
        ]];
        $user = User::factory()->create();

        $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($geometry, JSON_THROW_ON_ERROR),
            ])
            ->assertOk()
            ->assertJsonPath('flexible', true)
            ->assertJsonPath('tilts', [0, 0.4, 0, 0])
            ->assertJsonPath('bends.1', [[0, 0.004], [0.004, 0]]);

        // The bent lines reach line_markers.py, each one left to right.
        $sent = $markers->calls[0]['geometry']['ruled_paths'];
        $this->assertSame($bent, $sent[1]);
        $this->assertSame([[0.05, 0.3], [0.8, 0.3]], $sent[2]);
        $this->assertFalse($markers->calls[0]['linesOnly']);

        // As a page opens only its printed lines are asked for.
        $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                'lines_only' => '1',
            ])
            ->assertOk()
            ->assertJsonPath('fitted', false)
            ->assertJsonPath('lines.horizontal', [0.1]);
        $this->assertTrue($markers->calls[1]['linesOnly']);
        $this->assertArrayNotHasKey('ruled_paths', $markers->calls[1]['geometry']);

        // The same page again (a page switch, a spread): its lines are remembered, Python is not started again.
        $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                'lines_only' => '1',
            ])
            ->assertOk()
            ->assertJsonPath('lines.horizontal', [0.1]);
        $this->assertCount(2, $markers->calls);

        // Paths that do not match the row lines one for one are left out: the rows are read straight.
        $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry() + ['ruled_paths' => [$bent]], JSON_THROW_ON_ERROR),
            ])
            ->assertOk();
        $this->assertArrayNotHasKey('ruled_paths', $markers->calls[2]['geometry']);

        // A point off the page is refused.
        $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode(['ruled_paths' => [[[0.05, 1.4], [0.8, 0.1]], $bent, $bent, $bent]] + $this->geometry(), JSON_THROW_ON_ERROR),
            ])
            ->assertUnprocessable();

        // Every field deleted: Snap still runs, and finds the page's table from scratch.
        $this->actingAs($user)->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.snap'), [
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode(['columns' => [], 'ruled_ys' => [], 'fields' => []], JSON_THROW_ON_ERROR),
            ])
            ->assertOk();
        $this->assertSame([], $markers->calls[3]['geometry']['columns']);
        $this->assertSame([], $markers->calls[3]['geometry']['fields']);
    }

    public function test_detect_is_queued_as_detection_only(): void
    {
        Queue::fake();

        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $this->ledgerTemplate()->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                'detect' => '1',
            ])
            ->assertAccepted();

        Queue::assertPushed(ProcessDocumentPage::class, fn ($job) => $job->mode === ProcessDocumentPage::MODE_DETECT);
    }

    public function test_row_lines_set_by_hand_are_marked_so_detect_keeps_them(): void
    {
        Queue::fake();
        $account = User::factory()->create();
        $send = fn (array $geometry) => $this->actingAs($account)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $this->ledgerTemplate()->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($geometry, JSON_THROW_ON_ERROR),
                'detect' => '1',
            ])
            ->assertAccepted()
            ->json('id');

        $edited = DocumentPage::findOrFail($send([...$this->geometry(), 'keep_rows' => true]));
        $untouched = DocumentPage::findOrFail($send($this->geometry()));

        $this->assertTrue($edited->geometry['keep_rows']);
        $this->assertArrayNotHasKey('keep_rows', $untouched->geometry);
    }

    public function test_a_grid_placed_on_the_page_is_marked_so_detect_reads_it_as_it_is(): void
    {
        Queue::fake();
        $account = User::factory()->create();
        $send = fn (array $geometry) => $this->actingAs($account)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $this->ledgerTemplate()->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($geometry, JSON_THROW_ON_ERROR),
                'detect' => '1',
            ])
            ->assertAccepted()
            ->json('id');

        // Snap to table (or 4 corners) placed it: Detect is told not to fit it again.
        $placed = DocumentPage::findOrFail($send([...$this->geometry(), 'keep_grid' => true]));
        $template = DocumentPage::findOrFail($send([...$this->geometry(), 'keep_grid' => false]));

        $this->assertTrue($placed->geometry['keep_grid']);
        $this->assertArrayNotHasKey('keep_grid', $template->geometry);
    }

    public function test_detect_straightens_fits_and_outlines_without_reading(): void
    {
        $page = $this->detectedPage();

        $this->assertSame(DocumentPage::STATUS_DETECTED, $page->status);
        $this->assertSame(1.5, $page->deskew_degrees);
        $this->assertSame([820, 610], [$page->width, $page->height]);
        $this->assertSame([0.12, 0.22, 0.32, 0.42], $page->geometry['ruled_ys']);
        $this->assertSame([], $this->ocrCalls, 'Detect must not read anything.');

        $this->actingAs($page->creator)
            ->getJson(route('documents.pages.show', $page))
            ->assertOk()
            ->assertJsonPath('status', 'detected')
            ->assertJsonPath('deskew', 1.5)
            ->assertJsonPath('geometry.columns.0.box', [0.08, 0.12, 0.44, 0.3])
            ->assertJsonCount(3, 'lines')
            ->assertJsonPath('lines.0.text', '');
    }

    public function test_scan_after_detect_reads_the_detected_crops_without_detecting_again(): void
    {
        $page = $this->detectedPage();
        $crops = $page->lines->pluck('crop_path', 'id');
        $this->app->instance(LineMarkers::class, new class extends LineMarkers
        {
            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                throw new \LogicException('Reading after Detect must not outline the page again.');
            }

            public function detect(string $pagePath, array $geometry, string $outDirectory): array
            {
                throw new \LogicException('Reading after Detect must not outline the page again.');
            }
        });

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.read', $page))
            ->assertAccepted();

        $page->refresh();
        $this->assertSame(DocumentPage::STATUS_READY, $page->status);
        $this->assertSame($crops->all(), $page->lines()->pluck('crop_path', 'id')->all());
        $this->assertCount(3, collect($this->ocrCalls)->flatMap(fn ($call) => $call['fields']));
        $this->assertSame('read line-'.$page->lines->first()->getKey(), $page->lines()->first()->ocr_text);
    }

    public function test_only_a_detected_page_can_be_read_that_way(): void
    {
        $page = $this->processedPage();

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.read', $page))
            ->assertStatus(409);
    }

    public function test_the_straightened_page_image_is_only_for_its_uploader(): void
    {
        $page = $this->detectedPage();

        $this->actingAs($page->creator)
            ->get(route('documents.pages.image', $page))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->actingAs(User::factory()->create())
            ->get(route('documents.pages.image', $page))
            ->assertNotFound();
    }

    public function test_the_record_keeps_the_rotation_its_outlines_were_made_in(): void
    {
        $page = $this->detectedPage();
        $this->actingAs($page->creator)->postJson(route('documents.pages.read', $page))->assertAccepted();
        $line = $page->lines()->firstWhere('column_name', 'Name');

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.store'), [
                'doc_type' => DocumentType::Birth->value,
                'document_template_id' => $page->document_template_id,
                'document_page_id' => $page->getKey(),
                'ocr_model_key' => 'test-model',
                'scan' => UploadedFile::fake()->image('certificate.png', 800, 600),
                'fields' => [[
                    'verified' => '1', 'name' => 'Name · row 1', 'verified_value' => 'Juan',
                    'x' => 0.05, 'y' => 0.1, 'width' => 0.2, 'height' => 0.05,
                    'line_id' => $line->getKey(),
                ]],
                // One cell of the register: the user confirmed leaving out the rest.
                'allow_missing' => '1',
            ])
            ->assertCreated();

        $this->assertSame(1.5, (float) CivilRecord::firstOrFail()->scan_rotation);
    }

    public function test_geometry_with_columns_but_no_ruled_lines_is_rejected(): void
    {
        Queue::fake();
        $geometry = $this->geometry();
        $geometry['ruled_ys'] = [];

        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.pages.store'), [
                'document_template_id' => $this->ledgerTemplate()->getKey(),
                'page' => UploadedFile::fake()->image('page.png', 800, 600),
                'geometry_json' => json_encode($geometry, JSON_THROW_ON_ERROR),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('geometry.ruled_ys');

        $this->assertDatabaseCount('document_pages', 0);
        Queue::assertNothingPushed();
    }

    public function test_the_grid_notes_are_saved_with_the_page_and_sent_to_the_workspace(): void
    {
        $page = $this->processedPage();

        // A JSON column does not keep the order of an object's keys, so compare the values.
        $this->assertEquals([
            ['code' => 'lines_below_grid', 'count' => 8, 'rows' => 2],
            ['code' => 'grid_moved', 'rows' => -1],
        ], $page->notes);

        $this->actingAs($page->creator)
            ->getJson(route('documents.pages.show', $page))
            ->assertOk()
            ->assertJsonPath('notes.0.code', 'lines_below_grid')
            ->assertJsonPath('notes.0.count', 8)
            ->assertJsonPath('notes.1.rows', -1)
            ->assertJsonCount(2, 'notes');
    }

    public function test_reading_a_detected_page_keeps_the_notes_detect_made(): void
    {
        $page = $this->detectedPage();
        $this->assertCount(2, $page->notes);

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.read', $page), [])
            ->assertStatus(202);
        ProcessDocumentPage::dispatchSync($page->getKey(), ProcessDocumentPage::MODE_READ);

        $this->assertCount(2, $page->fresh()->notes);
    }

    public function test_notes_are_cleaned_to_what_the_workspace_words(): void
    {
        $this->assertSame([], DocumentPage::cleanNotes(null));
        $this->assertSame([], DocumentPage::cleanNotes('rows_uneven'));
        $this->assertSame([
            ['code' => 'rows_uneven', 'count' => 9, 'rows' => [1, 2, 3, 4, 5, 6]],
            ['code' => 'grid_moved', 'rows' => -2],
            ['code' => 'lines_above_grid', 'count' => 0],
            ['code' => 'rows_empty', 'count' => 1, 'rows' => [9]],
        ], DocumentPage::cleanNotes([
            ['code' => 'rows_uneven', 'count' => '9', 'rows' => [1, 2, 3, 4, 5, 6, 7, 8], 'text' => '<script>'],
            'nonsense',
            ['code' => 'made_up', 'count' => 1],
            ['code' => 'grid_moved', 'rows' => '-2'],
            ['code' => 'lines_above_grid', 'count' => -4],
            ['code' => 'rows_empty', 'count' => 1, 'rows' => [9]],
        ]));
    }

    public function test_the_job_saves_every_outline_and_reads_each_masked_crop(): void
    {
        $page = $this->processedPage();

        $this->assertSame(DocumentPage::STATUS_READY, $page->status);
        $this->assertSame('test-model', $page->ocr_model_key);
        $lines = $page->lines;
        $this->assertCount(3, $lines);

        $flagged = $lines->firstWhere('column_name', 'Date');
        $this->assertSame([PageLine::FLAG_NO_ROW], $flagged->flags);
        $this->assertNull($flagged->row);
        $this->assertSame('read line-'.$flagged->getKey(), $flagged->ocr_text);

        // TrOCR received exactly the stored crop files, and nothing else.
        $sent = collect($this->ocrCalls)->flatMap(fn ($call) => $call['fields']);
        $this->assertCount(3, $sent);
        foreach ($lines as $line) {
            $image = $sent->firstWhere('name', 'line-'.$line->getKey())['image'];
            $this->assertSame(
                'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($line->crop_path)),
                $image,
            );
        }
    }

    public function test_verify_loads_stored_lines_without_recomputing_them(): void
    {
        $page = $this->processedPage();
        $this->ocrCalls = [];
        $this->app->instance(LineMarkers::class, new class extends LineMarkers
        {
            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                throw new \LogicException('A page load must not run line detection.');
            }
        });

        $response = $this->actingAs($page->creator)
            ->getJson(route('documents.pages.show', $page))
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonCount(3, 'lines')
            ->assertJsonPath('lines.0.column', 'Name')
            ->assertJsonPath('lines.0.row', 1)
            ->assertJsonPath('lines.2.flags', ['no_row']);

        $this->assertSame([], $this->ocrCalls);

        $this->actingAs($page->creator)
            ->get($response->json('lines.0.cropUrl'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
    }

    public function test_another_user_cannot_see_an_unsubmitted_page_or_its_crops(): void
    {
        $page = $this->processedPage();
        $line = $page->lines->first();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->getJson(route('documents.pages.show', $page))->assertNotFound();
        $this->actingAs($stranger)
            ->get(route('documents.pages.lines.crop', ['page' => $page, 'line' => $line]))
            ->assertNotFound();
        $this->actingAs($stranger)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $line]), [
                'polygon' => [[1, 1], [9, 1], [9, 9]],
            ])
            ->assertNotFound();
    }

    public function test_a_manual_fix_recrops_and_rereads_that_line_only(): void
    {
        $page = $this->processedPage();
        $flagged = $page->lines->firstWhere('column_name', 'Date');
        $this->ocrCalls = [];

        $response = $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $flagged]), [
                'polygon' => [[410, 120], [560, 120], [560, 150], [410, 150]],
            ]);

        $response->assertOk()
            ->assertJsonPath('line.row', 2)
            ->assertJsonPath('line.flags', [])
            ->assertJsonPath('line.adjusted', true)
            ->assertJsonPath('line.text', 'read line-'.$flagged->getKey());

        $flagged->refresh();
        $this->assertEquals([[410, 120], [560, 120], [560, 150], [410, 150]], $flagged->polygon);
        $this->assertSame(2, $flagged->crop_version);
        Storage::disk('local')->assertExists($flagged->crop_path);

        // One OCR request, for that one line.
        $this->assertCount(1, $this->ocrCalls);
        $this->assertSame(['line-'.$flagged->getKey()], array_column($this->ocrCalls[0]['fields'], 'name'));
    }

    public function test_after_detect_an_outline_is_recropped_but_not_read_until_scan(): void
    {
        $page = $this->detectedPage();
        $line = $page->lines->firstWhere('column_name', 'Date');
        $this->ocrCalls = [];

        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $line]), [
                'polygon' => [[405, 118], [565, 118], [565, 152], [405, 152]],
            ])
            ->assertOk()
            ->assertJsonPath('line.adjusted', true)
            ->assertJsonPath('line.text', '');

        $this->assertSame([], $this->ocrCalls, 'Nothing is read before Scan with OCR.');
        $this->assertSame(DocumentPage::STATUS_DETECTED, $page->fresh()->status);
        $line->refresh();
        $this->assertSame(2, $line->crop_version);
        Storage::disk('local')->assertExists($line->crop_path);

        // Reset: the detector's outline again, no longer counted as adjusted.
        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $line]), [
                'polygon' => [[400, 105], [560, 105], [560, 130], [400, 130]],
                'reset' => true,
            ])
            ->assertOk()
            ->assertJsonPath('line.adjusted', false);
        $this->assertSame([], $this->ocrCalls);

        // Scan with OCR then reads the crops as they now are.
        $this->actingAs($page->creator)->postJson(route('documents.pages.read', $page))->assertAccepted();
        $this->assertSame(DocumentPage::STATUS_READY, $page->fresh()->status);
        $this->assertContains('line-'.$line->getKey(), array_merge(...array_map(fn ($call) => array_column($call['fields'], 'name'), $this->ocrCalls)));
    }

    public function test_moving_a_line_into_an_occupied_cell_flags_both_as_shared(): void
    {
        $page = $this->processedPage();
        $flagged = $page->lines->firstWhere('column_name', 'Date');
        $nameRowOne = $page->lines->firstWhere('column_name', 'Name');

        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => 0, 'row' => 1]));

        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $flagged]), [
                'polygon' => [[60, 70], [200, 70], [200, 95], [60, 95]],
            ])
            ->assertOk()
            ->assertJsonPath('line.column', 'Name')
            ->assertJsonPath('flags.'.$nameRowOne->getKey(), ['shared_cell']);

        $this->assertSame(['shared_cell'], $flagged->fresh()->flags);
    }

    public function test_an_outline_redrawn_over_another_persons_cell_is_not_saved_without_confirmation(): void
    {
        // The Name of row 1, redrawn over the Date of row 2 (someone else's cell).
        $page = $this->processedPage();
        $name = $page->lines->firstWhere('column_name', 'Name');
        $before = $name->only(['column_index', 'column_name', 'row', 'polygon', 'crop_path', 'flags']);
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => 1, 'row' => 2]));
        $this->ocrCalls = [];

        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $name]), [
                'polygon' => [[410, 120], [560, 120], [560, 150], [410, 150]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('move.from', ['column' => 'Name', 'row' => 1])
            ->assertJsonPath('move.to', ['column' => 'Date', 'row' => 2]);

        $this->assertSame($before, $name->fresh()->only(array_keys($before)));
        $this->assertSame([], $this->ocrCalls, 'nothing is read again');
        $edits = array_filter(
            Storage::disk('local')->files($page->directory().'/crops'),
            fn (string $path) => str_contains($path, '-edit'),
        );
        $this->assertSame([], array_values($edits), 'the refused crop is not left behind');

        // Confirmed by the reviewer: the field moves.
        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $name]), [
                'polygon' => [[410, 120], [560, 120], [560, 150], [410, 150]],
                'allow_move' => true,
            ])
            ->assertOk()
            ->assertJsonPath('line.column', 'Date')
            ->assertJsonPath('line.row', 2);
    }

    public function test_a_deleted_crop_is_drawn_again_in_its_own_cell_and_read(): void
    {
        // The Name of row 1 took in the wrong writing: the user deletes its crop.
        $page = $this->processedPage();
        $name = $page->lines->firstWhere('column_name', 'Name');
        $this->ocrCalls = [];

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.redraw', ['page' => $page, 'line' => $name]), ['needed' => true])
            ->assertOk()
            ->assertJsonPath('line.flags', [PageLine::FLAG_REDRAW]);
        $this->assertSame([], $this->ocrCalls, 'deleting reads nothing');

        // The new box sits over Date, row 2, but it is this field drawn again:
        // it stays Name, row 1, is read at once, and is no longer waiting.
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => 1, 'row' => 2]));
        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $name]), [
                'polygon' => [[42, 58], [302, 58], [302, 112], [42, 112]],
                'keep_place' => true,
            ])
            ->assertOk()
            ->assertJsonPath('line.column', 'Name')
            ->assertJsonPath('line.row', 1)
            ->assertJsonPath('line.flags', [])
            ->assertJsonPath('line.text', 'read line-'.$name->getKey());

        $this->assertCount(1, $this->ocrCalls);
        $this->assertEquals([[42, 58], [302, 58], [302, 112], [42, 112]], $name->fresh()->polygon);
    }

    public function test_deleting_a_crop_can_be_taken_back_and_only_on_a_read_page(): void
    {
        $page = $this->processedPage();
        $name = $page->lines->firstWhere('column_name', 'Name');
        $route = route('documents.pages.lines.redraw', ['page' => $page, 'line' => $name]);

        $this->actingAs($page->creator)->postJson($route, ['needed' => true])->assertOk();
        // Ctrl+Z: the old crop and reading are back as they were.
        $this->actingAs($page->creator)
            ->postJson($route, ['needed' => false])
            ->assertOk()
            ->assertJsonPath('line.flags', [])
            ->assertJsonPath('line.text', $name->ocr_text);

        // Someone else's page, or a page still being outlined, is refused.
        $this->actingAs(User::factory()->create())->postJson($route, ['needed' => true])->assertNotFound();
        $page->forceFill(['status' => DocumentPage::STATUS_DETECTED])->save();
        $this->actingAs($page->creator)->postJson($route, ['needed' => true])->assertStatus(409);
        $this->assertSame([], $name->fresh()->flags);
    }

    public function test_a_deleted_crop_not_drawn_again_is_left_out_of_the_record(): void
    {
        $page = $this->processedPage();
        $name = $page->lines->firstWhere('column_name', 'Name');
        $date = $page->lines->firstWhere('column_name', 'Date');
        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.redraw', ['page' => $page, 'line' => $date]), ['needed' => true])
            ->assertOk();

        $submit = fn (array $field) => $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.store'), [
                'doc_type' => DocumentType::Birth->value,
                'document_template_id' => $page->document_template_id,
                'document_page_id' => $page->getKey(),
                'ocr_model_key' => 'test-model',
                'scan' => UploadedFile::fake()->image('certificate.png', 800, 600),
                'fields' => [[
                    'verified' => '1',
                    'name' => 'Name · row 1',
                    'ocr_text' => 'x',
                    'ocr_confidence' => 88.5,
                    'verified_value' => 'Juan Dela Cruz',
                    'person_group' => 1,
                    'person_field_order' => 0,
                    'x' => 0.05, 'y' => 0.1, 'width' => 0.2, 'height' => 0.05,
                    ...$field,
                ]],
                'allow_missing' => '1',
            ]);

        // A field still sent with the deleted crop's outline is refused.
        $submit(['name' => 'Date · row 1', 'line_id' => $date->getKey()])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fields' => 'One field has a deleted crop. Draw it again before submitting.']);
        $this->assertSame(0, CivilRecord::count());

        // The other fields save; the deleted one is simply not in the record.
        $submit(['line_id' => $name->getKey()])->assertCreated();
        $this->assertSame(1, CivilRecord::count());
    }

    public function test_an_outline_adjusted_within_its_own_cell_saves_without_asking(): void
    {
        $page = $this->processedPage();
        $name = $page->lines->firstWhere('column_name', 'Name');
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => 0, 'row' => 1]));

        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $name]), [
                'polygon' => [[42, 58], [302, 58], [302, 112], [42, 112]],
            ])
            ->assertOk()
            ->assertJsonPath('line.column', 'Name')
            ->assertJsonPath('line.row', 1);
    }

    public function test_a_redrawn_line_of_a_detected_field_keeps_its_field_and_line_number(): void
    {
        $page = $this->processedPage();
        // Detect split a drawn "Diseases" box into written lines; this is its line 2.
        $fieldLine = $page->lines->firstWhere('source', 'ink');
        $fieldLine->forceFill(['source' => PageLine::SOURCE_FIELD, 'column_index' => null, 'column_name' => 'Diseases', 'row' => 2])->save();
        $nameRowOne = $page->lines->firstWhere('column_name', 'Name');

        // Redrawn over where the ledger's Name row 1 would be.
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => 0, 'row' => 1]));

        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.lines.update', ['page' => $page, 'line' => $fieldLine]), [
                'polygon' => [[60, 70], [200, 70], [200, 95], [60, 95]],
            ])
            ->assertOk()
            ->assertJsonPath('line.column', 'Diseases')
            ->assertJsonPath('line.row', 2)
            ->assertJsonPath('line.flags', [])
            ->assertJsonPath('flags.'.$nameRowOne->getKey(), []);

        $this->assertNull($fieldLine->fresh()->column_index);
    }

    public function test_submitting_keeps_the_exact_crop_and_outline_then_removes_the_page(): void
    {
        $page = $this->processedPage();
        $line = $page->lines->firstWhere('column_name', 'Name');
        $cropBytes = Storage::disk('local')->get($line->crop_path);
        $pageBytes = Storage::disk('local')->get($page->image_path);

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.store'), [
                'doc_type' => DocumentType::Birth->value,
                'document_template_id' => $page->document_template_id,
                'document_page_id' => $page->getKey(),
                'ocr_model_key' => 'test-model',
                'scan' => UploadedFile::fake()->image('certificate.png', 800, 600),
                'fields' => [[
                    'verified' => '1',
                    'name' => 'Name · row 1',
                    'ocr_text' => $line->ocr_text,
                    'ocr_confidence' => 88.5,
                    'verified_value' => 'Juan Dela Cruz',
                    'person_group' => 1,
                    'person_field_order' => 0,
                    'x' => 0.05, 'y' => 0.1, 'width' => 0.2, 'height' => 0.05,
                    'line_id' => $line->getKey(),
                ]],
                // One cell of the register: the user confirmed leaving out the rest.
                'allow_missing' => '1',
            ])
            ->assertCreated();

        $record = CivilRecord::firstOrFail();
        $field = $record->fields->first();
        $this->assertSame('Name', $field->line_column);
        $this->assertSame(1, $field->line_row);
        $this->assertSame([], $field->line_flags);
        $this->assertEqualsWithDelta(0.05, $field->polygon[0][0], 0.00001);
        // Kept byte for byte, and encrypted on disk (App\Support\FileVault).
        $cropFile = Storage::disk('local')->path($field->crop_path);
        $this->assertTrue(\App\Support\FileVault::isEncrypted($cropFile));
        $this->assertSame($cropBytes, \App\Support\FileVault::contents($cropFile));

        // The outlines are fractions of this page, which Detect may have
        // straightened, so the record keeps it, byte for byte.
        $this->assertSame('records/'.$record->getKey().'/page.png', $record->page_image_path);
        $pageFile = Storage::disk('local')->path($record->page_image_path);
        $this->assertTrue(\App\Support\FileVault::isEncrypted($pageFile));
        $this->assertSame($pageBytes, \App\Support\FileVault::contents($pageFile));

        $this->assertDatabaseCount('document_pages', 0);
        $this->assertDatabaseCount('page_lines', 0);
        Storage::disk('local')->assertMissing($page->image_path);
    }

    public function test_a_submission_still_saves_when_the_page_image_is_gone(): void
    {
        $page = $this->processedPage();
        $line = $page->lines->firstWhere('column_name', 'Name');
        Storage::disk('local')->delete($page->image_path);

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.store'), [
                'doc_type' => DocumentType::Birth->value,
                'document_template_id' => $page->document_template_id,
                'document_page_id' => $page->getKey(),
                'ocr_model_key' => 'test-model',
                'scan' => UploadedFile::fake()->image('certificate.png', 800, 600),
                'fields' => [[
                    'verified' => '1', 'name' => 'Name · row 1', 'verified_value' => 'Juan',
                    'x' => 0.05, 'y' => 0.1, 'width' => 0.2, 'height' => 0.05,
                    'line_id' => $line->getKey(),
                ]],
                'allow_missing' => '1',
            ])
            ->assertCreated();

        // The record page then shows the upload, as before pages were kept.
        $this->assertNull(CivilRecord::firstOrFail()->page_image_path);
    }

    public function test_a_line_from_someone_elses_page_cannot_be_submitted(): void
    {
        $page = $this->processedPage();
        $line = $page->lines->first();

        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('documents.store'), [
                'doc_type' => DocumentType::Birth->value,
                'document_template_id' => $page->document_template_id,
                'document_page_id' => $page->getKey(),
                'ocr_model_key' => 'test-model',
                'scan' => UploadedFile::fake()->image('certificate.png', 800, 600),
                'fields' => [[
                    'verified' => '1', 'name' => 'Name', 'verified_value' => 'X',
                    'x' => 0.1, 'y' => 0.1, 'width' => 0.1, 'height' => 0.1,
                    'line_id' => $line->getKey(),
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('document_page_id');

        $this->assertDatabaseCount('records', 0);
    }

    public function test_a_failed_detection_is_reported_on_the_page(): void
    {
        $this->app->instance(LineMarkers::class, new class extends LineMarkers
        {
            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                throw new LineMarkersException('Line detection failed: Kraken is not installed.');
            }
        });

        $page = $this->storedPage();

        try {
            ProcessDocumentPage::dispatchSync($page->getKey());
        } catch (LineMarkersException) {
            // The sync queue rethrows after calling failed().
        }

        $page->refresh();
        $this->assertSame(DocumentPage::STATUS_FAILED, $page->status);

        $run = PageRun::sole();
        $this->assertSame([PageRun::FAILED, $page->created_by], [$run->outcome, $run->user_id]);
        $this->assertSame('Line detection failed: Kraken is not installed.', $run->error);

        $this->actingAs($page->creator)
            ->getJson(route('documents.pages.show', $page))
            ->assertJsonPath('error', 'Line detection failed: Kraken is not installed.');
    }

    public function test_once_the_ocr_service_is_found_down_the_next_pages_fail_before_their_lines_are_found(): void
    {
        $outlined = 0;
        $inner = $this->stubMarkers();
        $this->app->instance(LineMarkers::class, new class($inner, $outlined) extends LineMarkers
        {
            public function __construct(private readonly LineMarkers $inner, private int &$outlined) {}

            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                $this->outlined++;

                return $this->inner->process($pagePath, $geometry, $outDirectory);
            }
        });
        Http::swap(new HttpFactory);
        Http::fake(['*/ocr' => Http::failedConnection(), '*/health' => Http::failedConnection()]);
        $scan = function (DocumentPage $page): DocumentPage {
            try {
                ProcessDocumentPage::dispatchSync($page->getKey());
            } catch (OcrServiceException) {
                // The sync queue rethrows after calling failed().
            }

            return $page->fresh();
        };

        // The first page finds its lines, then cannot be read.
        $first = $scan($this->storedPage());
        $this->assertSame([DocumentPage::STATUS_FAILED, 1], [$first->status, $outlined]);
        $this->actingAs($first->creator)
            ->getJson(route('documents.pages.show', $first))
            ->assertJsonPath('ocrUnreachable', true);

        // The next one fails at once: its lines are not found for nothing.
        $second = $scan($this->storedPage());
        $this->assertSame([DocumentPage::STATUS_FAILED, 1], [$second->status, $outlined]);
        $this->assertStringStartsWith(OcrServiceException::UNREACHABLE, $second->error);

        // The service is back: pages are read again, and the mark is gone.
        Http::swap(new HttpFactory);
        Http::fake([
            '*/health' => Http::response(['status' => 'ok']),
            '*/ocr' => fn (HttpRequest $request) => Http::response([
                'results' => array_map(fn (array $field) => ['name' => $field['name'], 'text' => 'x', 'confidence' => 90.0], $request->data()['fields']),
                'model' => 'Test model',
                'modelKey' => 'test-model',
            ]),
        ]);
        $third = $scan($this->storedPage());
        $this->assertSame([DocumentPage::STATUS_READY, 2], [$third->status, $outlined]);
        $this->assertNull(Cache::get('ocr.down'));
    }

    public function test_a_tilted_page_scanned_again_with_the_same_markers_is_not_turned_twice(): void
    {
        $seen = [];
        $inner = $this->stubMarkers();
        $this->app->instance(LineMarkers::class, new class($inner, $seen) extends LineMarkers
        {
            public function __construct(private readonly LineMarkers $inner, private array &$seen) {}

            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                // As line_markers.py does with a tilted grid: the page is straightened in place.
                $this->seen[] = File::get($pagePath);
                File::put($pagePath, 'straightened '.File::get($pagePath));
                File::put($outDirectory.'/geometry.json', json_encode($geometry));

                return [...$this->inner->process($pagePath, $geometry, $outDirectory), 'size' => [830, 640], 'deskew' => 2.0];
            }
        });
        $page = $this->storedPage();
        $page->forceFill(['image_path' => $page->directory().'/page.png'])->save();
        Storage::disk('local')->put($page->image_path, 'original');

        // Scanned, then scanned again with the very same markers (it failed at the read, say).
        ProcessDocumentPage::dispatchSync($page->getKey());
        $page->refresh()->forceFill(['status' => DocumentPage::STATUS_QUEUED, 'geometry' => $this->geometry()])->save();
        ProcessDocumentPage::dispatchSync($page->getKey());
        $this->assertSame(['original', 'original'], $seen);

        // New markers were placed on the page as it is now (Re-align draws the straightened page).
        $moved = $this->geometry();
        $moved['columns'][0]['box'][0] += 0.01;
        $page->refresh()->forceFill(['status' => DocumentPage::STATUS_QUEUED, 'geometry' => $moved])->save();
        ProcessDocumentPage::dispatchSync($page->getKey());
        $this->assertSame('straightened original', $seen[2]);
    }

    public function test_a_page_failed_for_its_own_reason_is_not_blamed_on_the_ocr_service(): void
    {
        $this->app->instance(LineMarkers::class, new class extends LineMarkers
        {
            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                throw new LineMarkersException('Line detection failed: Kraken is not installed.');
            }
        });
        $page = $this->storedPage();
        try {
            ProcessDocumentPage::dispatchSync($page->getKey());
        } catch (LineMarkersException) {
        }

        $this->actingAs($page->creator)
            ->getJson(route('documents.pages.show', $page))
            ->assertJsonPath('status', DocumentPage::STATUS_FAILED)
            ->assertJsonPath('ocrUnreachable', false);
    }

    public function test_scan_all_can_ask_whether_the_ocr_service_is_up(): void
    {
        $user = User::factory()->create();
        Http::swap(new HttpFactory);
        Http::fake(['*/health' => Http::failedConnection()]);
        $this->actingAs($user)->getJson(route('documents.ocr-status'))
            ->assertOk()->assertJsonPath('reachable', false);

        Cache::put('ocr.down', true, 600);
        Http::swap(new HttpFactory);
        Http::fake(['*/health' => Http::response(['status' => 'ok'])]);
        $this->actingAs($user)->getJson(route('documents.ocr-status'))
            ->assertOk()->assertJsonPath('reachable', true);
        $this->assertNull(Cache::get('ocr.down'));

        auth()->logout();
        $this->getJson(route('documents.ocr-status'))->assertUnauthorized();
    }

    public function test_workspace_offers_ledger_columns_as_markers_and_legacy_rectangles_unchanged(): void
    {
        $account = User::factory()->create();
        $legacy = DocumentTemplate::activeFor(DocumentType::Birth);
        $legacyBoxes = $legacy->fields->map->toBox()->values()->all();

        $this->assertSame($legacyBoxes, $legacy->markerBoxes());
        $this->actingAs($account)
            ->get(route('documents.workspace', ['type' => DocumentType::Birth->value]))
            ->assertOk()
            ->assertSee('ruledYs: []', escape: false)
            ->assertSee('<span><span id="submitLabelHead">Submit</span> <span id="submitVerifiedCount">0</span> verified</span>', escape: false)
            ->assertSee('id="lineEditToolbar"', escape: false);

        $this->ledgerTemplate();
        $this->actingAs($account)
            ->get(route('documents.workspace', ['type' => DocumentType::Birth->value]))
            ->assertOk()
            ->assertSee('"kind":"column"', escape: false)
            ->assertSee('ruledYs: [0.1,0.2,0.3,0.4]', escape: false);
    }

    public function test_the_line_markers_service_passes_the_page_and_reads_the_summary(): void
    {
        Process::fake([
            '*' => Process::result(output: "some library noise\n".json_encode(['ok' => true, 'lines' => 0])),
        ]);
        config(['services.line_markers.python' => 'C:/python/python.exe']);
        $out = Storage::disk('local')->path('pages/99');
        File::ensureDirectoryExists($out);
        File::put($out.'/lines.json', json_encode(['lines' => [], 'size' => [10, 10]]));

        $result = app(LineMarkers::class)->process('page.png', $this->geometry(), $out);

        $this->assertSame([], $result['lines']);
        Process::assertRan(fn ($process) => $process->command[0] === 'C:/python/python.exe'
            && in_array('process', $process->command, true)
            && in_array('--geometry', $process->command, true));
    }

    public function test_the_line_markers_service_surfaces_python_errors(): void
    {
        Process::fake([
            '*' => Process::result(output: json_encode(['ok' => false, 'error' => 'ValueError: bad polygon']), exitCode: 1),
        ]);

        $this->expectException(LineMarkersException::class);
        $this->expectExceptionMessage('bad polygon');

        app(LineMarkers::class)->crop('page.png', [[0, 0], [1, 0], [1, 1]], Storage::disk('local')->path('x.png'));
    }

    public function test_a_page_goes_to_the_line_finder_service_when_it_runs(): void
    {
        config(['services.line_markers.service_url' => 'http://lines.test', 'services.ocr.upload_secret' => 'secret']);
        Process::fake();
        Http::swap(new HttpFactory);
        Http::fake([
            'lines.test/jobs' => Http::response(['id' => 'job1'], 202),
            'lines.test/jobs/job1' => Http::sequence()
                ->push(['state' => 'running', 'summary' => null])
                ->push(['state' => 'done', 'summary' => ['ok' => true, 'lines' => 0]]),
        ]);
        $out = Storage::disk('local')->path('pages/99');
        File::ensureDirectoryExists($out);
        File::put($out.'/lines.json', json_encode(['lines' => [], 'size' => [10, 10]]));

        $result = app(LineMarkers::class)->process('page.png', $this->geometry(), $out);

        $this->assertSame([], $result['lines']);
        Process::assertNothingRan();
        Http::assertSent(fn ($request) => $request->url() === 'http://lines.test/jobs'
            && $request->header('X-CRMS-Service-Key') === ['secret']
            && $request->data()['argv'][0] === 'process'
            && in_array('--geometry', $request->data()['argv'], true));
    }

    public function test_a_failure_on_the_line_finder_service_is_reported_like_the_scripts(): void
    {
        config(['services.line_markers.service_url' => 'http://lines.test']);
        Process::fake();
        Http::swap(new HttpFactory);
        Http::fake([
            'lines.test/jobs' => Http::response(['id' => 'job1'], 202),
            'lines.test/jobs/job1' => Http::response(['state' => 'done', 'summary' => ['ok' => false, 'error' => 'ValueError: no table']]),
        ]);

        $this->expectException(LineMarkersException::class);
        $this->expectExceptionMessage('Line detection failed: ValueError: no table');

        app(LineMarkers::class)->detect('page.png', $this->geometry(), Storage::disk('local')->path('pages/98'));
    }

    public function test_without_the_line_finder_service_pages_run_the_script(): void
    {
        config(['services.line_markers.service_url' => 'http://lines.test']);
        Process::fake(['*' => Process::result(output: json_encode(['ok' => true, 'lines' => 0]))]);
        Http::swap(new HttpFactory);
        Http::fake(['lines.test/*' => Http::failedConnection()]);
        $out = Storage::disk('local')->path('pages/99');
        File::ensureDirectoryExists($out);
        File::put($out.'/lines.json', json_encode(['lines' => [], 'size' => [10, 10]]));

        app(LineMarkers::class)->process('page.png', $this->geometry(), $out);
        app(LineMarkers::class)->process('page.png', $this->geometry(), $out);

        Process::assertRanTimes(fn ($process) => in_array('process', $process->command, true), 2);
        // Asked once: for two minutes after, pages go straight to the script.
        Http::assertSentCount(1);
    }

    public function test_a_cancelled_page_waits_for_the_line_finder_service_to_finish_it(): void
    {
        config(['services.line_markers.service_url' => 'http://lines.test']);
        Process::fake();
        Http::swap(new HttpFactory);
        // The service cannot stop halfway: it is still on the page twice, then done.
        Http::fake([
            'lines.test/jobs' => Http::response(['id' => 'job1'], 202),
            'lines.test/jobs/job1/cancel' => Http::response(['cancelled' => true]),
            'lines.test/jobs/job1' => Http::sequence()
                ->push(['state' => 'running'])
                ->push(['state' => 'running'])
                ->push(['state' => 'done', 'summary' => ['ok' => true]]),
        ]);

        try {
            app(LineMarkers::class)->stoppingWhen(fn () => true)
                ->process('page.png', $this->geometry(), Storage::disk('local')->path('pages/97'));
            $this->fail('The page should have been stopped.');
        } catch (LineMarkersCancelled) {
        }

        Http::assertSent(fn ($request) => $request->url() === 'http://lines.test/jobs/job1/cancel');
        // Only once it was done is the page let go (its folder can then be deleted safely).
        $this->assertSame(3, collect(Http::recorded())->filter(fn ($pair) => $pair[0]->url() === 'http://lines.test/jobs/job1')->count());
        Process::assertNothingRan();
    }

    public function test_a_page_the_line_finder_service_lost_fails_rather_than_running_again(): void
    {
        config(['services.line_markers.service_url' => 'http://lines.test']);
        Process::fake();
        Http::swap(new HttpFactory);
        Http::fake([
            'lines.test/jobs' => Http::response(['id' => 'job1'], 202),
            'lines.test/jobs/job1' => Http::response(['error' => 'No such job'], 404),
        ]);

        try {
            app(LineMarkers::class)->process('page.png', $this->geometry(), Storage::disk('local')->path('pages/96'));
            $this->fail('The page should have failed.');
        } catch (LineMarkersException $exception) {
            $this->assertStringContainsString('stopped while working on this page', $exception->getMessage());
        }
        // Half written maybe: it is scanned again later, from the image its markers were placed on.
        Process::assertNothingRan();
    }

    public function test_quick_calls_never_wait_behind_a_page_on_the_line_finder_service(): void
    {
        config(['services.line_markers.service_url' => 'http://lines.test']);
        Process::fake(['*' => Process::result(output: json_encode(['ok' => true, 'bbox' => [0, 0, 1, 1]]))]);
        Http::swap(new HttpFactory);
        Http::fake();

        app(LineMarkers::class)->crop('page.png', [[0, 0], [1, 0], [1, 1]], Storage::disk('local')->path('x.png'));

        Process::assertRan(fn ($process) => in_array('crop', $process->command, true));
        Http::assertNothingSent();
    }

    /**
     * The real PHP-to-Python contract, on the rectangle path that needs no
     * Kraken: an older template's fields come back as four-point polygons with
     * crops on disk.
     */
    public function test_line_markers_python_crops_template_rectangles(): void
    {
        $python = app(LineMarkers::class)->python();
        if ($python === 'python' || ! File::exists($python)) {
            $this->markTestSkipped('No project Python environment (ml/.venv-kraken or .venv).');
        }

        $out = Storage::disk('local')->path('pages/real');
        File::ensureDirectoryExists($out);
        $pagePath = $out.'/page.png';
        File::put($pagePath, UploadedFile::fake()->image('page.png', 400, 300)->getContent());

        $result = app(LineMarkers::class)->process($pagePath, [
            'columns' => [],
            'ruled_ys' => [],
            'fields' => [['name' => 'Registry number', 'box' => [0.1, 0.1, 0.5, 0.2]]],
        ], $out);

        $this->assertEquals([[40, 30], [240, 30], [240, 90], [40, 90]], $result['lines'][0]['polygon']);
        $this->assertSame('template', $result['lines'][0]['source']);
        $this->assertFileExists($out.'/'.$result['lines'][0]['crop']);
        $this->assertFileExists($out.'/overlay.png');
    }

    // ------------------------------------------------------------------ helpers

    public function test_moving_a_marker_after_detect_outlines_the_same_page_again(): void
    {
        $page = $this->detectedPage();
        $this->assertNotSame([], $page->notes);
        Storage::disk('local')->put($page->directory().'/crops/stale.png', 'left over');

        $moved = $this->geometry();
        $moved['columns'][0]['box'] = [0.07, 0.12, 0.45, 0.3];

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->putJson(route('documents.pages.reoutline', $page), [
                'geometry_json' => json_encode($moved, JSON_THROW_ON_ERROR),
            ])
            ->assertAccepted()
            ->assertJsonPath('id', $page->getKey())
            ->assertJsonPath('status', DocumentPage::STATUS_READY);

        // The same page, read with the markers as the user left them.
        $this->assertSame(1, DocumentPage::count());
        $page->refresh();
        $this->assertSame(0.07, $page->geometry['columns'][0]['box'][0]);
        $this->assertSame(DocumentPage::STATUS_READY, $page->status);
        // Worked out afresh for the markers as they are now.
        $this->assertSame(['lines_below_grid', 'grid_moved'], array_column($page->notes, 'code'));
        $this->assertSame(3, $page->lines()->count());
        // Outlined again and read, not just re-cut.
        $this->assertStringStartsWith('read ', (string) $page->lines()->first()->ocr_text);
        // The previous run's crops do not pile up beside the new ones.
        Storage::disk('local')->assertMissing($page->directory().'/crops/stale.png');
    }

    public function test_re_aligning_reads_only_the_fields_that_were_cut_differently(): void
    {
        $page = $this->processedPage();
        $before = $page->lines()->orderBy('position')->get();
        $this->assertCount(3, $before);
        $this->assertSame('read line-'.$before[0]->getKey(), $before[0]->ocr_text);

        // The third field was moved: its crop is not what it was read from any more.
        Storage::disk('local')->put($before[2]->crop_path, 'cut where the field was before');
        $this->ocrCalls = [];

        $response = $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->putJson(route('documents.pages.reoutline', $page), [
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
                'keep_readings' => true,
            ])
            ->assertAccepted();

        $after = $page->fresh()->lines()->orderBy('position')->get();
        $this->assertCount(3, $after);
        // Only the moved field went to OCR.
        $this->assertCount(1, $this->ocrCalls);
        $this->assertSame(['line-'.$after[2]->getKey()], array_column($this->ocrCalls[0]['fields'], 'name'));
        // The other two kept what they read (their old line's reading), on new lines.
        $this->assertSame('read line-'.$before[0]->getKey(), $after[0]->ocr_text);
        $this->assertSame('read line-'.$before[1]->getKey(), $after[1]->ocr_text);
        $this->assertSame('read line-'.$after[2]->getKey(), $after[2]->ocr_text);
        // Which old line became which new one, so what was typed on them follows: the moved
        // field too (same outline, same cell), though it was read again.
        $kept = $this->actingAs($page->creator)->getJson(route('documents.pages.show', $page))->json('keptLines');
        $this->assertEquals([
            (string) $before[0]->getKey() => $after[0]->getKey(),
            (string) $before[1]->getKey() => $after[1]->getKey(),
            (string) $before[2]->getKey() => $after[2]->getKey(),
        ], $kept);

        // Without keep_readings every line is read again, and the map is gone.
        $this->ocrCalls = [];
        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->putJson(route('documents.pages.reoutline', $page), [
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
            ])
            ->assertAccepted()
            ->assertJsonPath('keptLines', []);
        $this->assertCount(3, $this->ocrCalls[0]['fields']);
    }

    public function test_outlining_again_queues_the_page_without_detects_stale_notes(): void
    {
        $page = $this->detectedPage();
        Queue::fake();

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->putJson(route('documents.pages.reoutline', $page), [
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
            ])
            ->assertAccepted()
            ->assertJsonPath('status', DocumentPage::STATUS_QUEUED)
            ->assertJsonPath('notes', []);

        // Scan with OCR: outline from the new markers, then read.
        Queue::assertPushed(ProcessDocumentPage::class, fn ($job) => $job->pageId === $page->getKey()
            && $job->mode === ProcessDocumentPage::MODE_FULL);
        $this->assertSame([], $page->refresh()->notes);
    }

    public function test_a_page_being_processed_is_not_outlined_again(): void
    {
        $page = $this->detectedPage();
        $page->forceFill(['status' => DocumentPage::STATUS_DETECTING])->save();

        $this->actingAs($page->creator)
            ->withHeader('Accept', 'application/json')
            ->putJson(route('documents.pages.reoutline', $page), [
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
            ])
            ->assertStatus(409);
    }

    public function test_outlining_again_checks_the_markers_and_the_owner(): void
    {
        $page = $this->detectedPage();
        $broken = ['columns' => $this->geometry()['columns'], 'ruled_ys' => [], 'fields' => []];

        $this->actingAs($page->creator)
            ->putJson(route('documents.pages.reoutline', $page), [
                'geometry_json' => json_encode($broken, JSON_THROW_ON_ERROR),
            ])
            ->assertJsonValidationErrors('geometry.ruled_ys');

        // Another user's unsubmitted page does not exist for them.
        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->putJson(route('documents.pages.reoutline', $page), [
                'geometry_json' => json_encode($this->geometry(), JSON_THROW_ON_ERROR),
            ])
            ->assertNotFound();
    }

    public function test_the_detector_keeps_what_it_found_beside_the_page(): void
    {
        $markers = new class extends LineMarkers
        {
            /** @var list<string> */
            public array $commands = [];

            protected function runFor(array $arguments): void
            {
                $this->commands[] = implode(' ', $arguments);
            }

            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                $this->runFor(['process', '--cache', $outDirectory.DIRECTORY_SEPARATOR.'detector.json']);

                return ['lines' => [], 'size' => [800, 600]];
            }
        };

        // The bridge asks the script to keep the detector's lines in the page's
        // own directory, so outlining it again reuses them.
        $page = $this->storedPage();
        $markers->process('page.png', [], $page->directory());
        $this->assertStringContainsString('detector.json', $markers->commands[0]);
    }

    public function test_deleting_a_line_takes_it_out_of_the_page_but_keeps_it_to_put_back(): void
    {
        $page = $this->detectedPage();
        $line = $page->lines->firstWhere('column_name', 'Date');

        $this->actingAs($page->creator)
            ->deleteJson(route('documents.pages.lines.destroy', ['page' => $page, 'line' => $line]))
            ->assertOk();

        // Out of the page: nothing reads, shows or submits it.
        $this->assertSame(2, $page->lines()->count());
        $this->assertSoftDeleted('page_lines', ['id' => $line->getKey()]);
        // Kept, with its crop, so Ctrl+Z can put it back.
        Storage::disk('local')->assertExists($line->crop_path);

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.restore', ['page' => $page, 'line' => $line]))
            ->assertOk()
            ->assertJsonPath('line.id', $line->getKey())
            ->assertJsonPath('line.column', 'Date');

        $this->assertSame(3, $page->lines()->count());
        $this->assertNull($line->fresh()->deleted_at);
    }

    public function test_outlining_the_page_again_clears_deleted_lines_for_good(): void
    {
        $page = $this->detectedPage();
        $line = $page->lines->firstWhere('column_name', 'Date');
        $this->actingAs($page->creator)
            ->deleteJson(route('documents.pages.lines.destroy', ['page' => $page, 'line' => $line]))
            ->assertOk();

        ProcessDocumentPage::dispatchSync($page->getKey(), ProcessDocumentPage::MODE_DETECT);

        // The removed row does not linger once its page is outlined afresh.
        $this->assertDatabaseMissing('page_lines', ['id' => $line->getKey()]);
        $this->assertSame(3, $page->fresh()->lines()->count());
    }

    public function test_deleting_a_line_clears_the_shared_cell_flag_it_leaves_behind(): void
    {
        [$page, $stray, $kept] = $this->pageWithTwoLinesInOneCell();

        $this->actingAs($page->creator)
            ->deleteJson(route('documents.pages.lines.destroy', ['page' => $page, 'line' => $stray]))
            ->assertOk()
            ->assertJsonPath('flags.'.$kept->getKey(), []);

        $this->assertSame([], $kept->fresh()->flags);
    }

    public function test_deleting_a_rectangle_field_line_does_not_touch_ledger_cells(): void
    {
        $page = $this->storedPage();
        $page->forceFill(['status' => DocumentPage::STATUS_DETECTED])->save();
        $field = $this->makeLine($page, [
            'source' => PageLine::SOURCE_FIELD, 'column_index' => null, 'column_name' => 'Remarks', 'row' => 1,
        ]);

        $this->actingAs($page->creator)
            ->deleteJson(route('documents.pages.lines.destroy', ['page' => $page, 'line' => $field]))
            ->assertOk();

        $this->assertSoftDeleted('page_lines', ['id' => $field->getKey()]);
        $this->assertSame(0, $page->lines()->count());
    }

    public function test_a_detected_line_cannot_be_deleted_once_the_page_has_been_read(): void
    {
        $page = $this->processedPage();
        $line = $page->lines->firstWhere('column_name', 'Name');

        $this->actingAs($page->creator)
            ->deleteJson(route('documents.pages.lines.destroy', ['page' => $page, 'line' => $line]))
            ->assertStatus(409);

        $this->assertDatabaseHas('page_lines', ['id' => $line->getKey()]);
        $this->assertNull($line->fresh()->deleted_at);

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.restore', ['page' => $page, 'line' => $line]))
            ->assertStatus(409);
    }

    public function test_an_added_field_or_one_between_rows_can_be_removed_in_verify(): void
    {
        $page = $this->processedPage();
        $added = $this->makeLine($page, ['source' => PageLine::SOURCE_MANUAL, 'column_index' => 1, 'column_name' => 'Date', 'row' => 3]);
        $between = $page->lines->first(fn (PageLine $line) => in_array('no_row', $line->flags, true));

        foreach ([$added, $between] as $line) {
            $this->actingAs($page->creator)
                ->deleteJson(route('documents.pages.lines.destroy', ['page' => $page, 'line' => $line]))
                ->assertOk();
            $this->assertSoftDeleted('page_lines', ['id' => $line->getKey()]);

            // Ctrl+Z in Verify puts it back.
            $this->actingAs($page->creator)
                ->postJson(route('documents.pages.lines.restore', ['page' => $page, 'line' => $line->getKey()]))
                ->assertOk()
                ->assertJsonPath('line.id', $line->getKey());
            $this->assertNotSoftDeleted('page_lines', ['id' => $line->getKey()]);
        }
    }

    public function test_a_detected_line_stays_removed_once_the_page_has_been_read(): void
    {
        $page = $this->processedPage();
        $detected = $page->lines->first(fn (PageLine $line) => $line->source === 'kraken' && ! in_array('no_row', $line->flags, true));
        $detected->delete();

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.restore', ['page' => $page, 'line' => $detected->getKey()]))
            ->assertStatus(409);
    }

    public function test_a_missed_field_added_in_verify_is_placed_and_read_at_once(): void
    {
        $page = $this->processedPage();
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => 1, 'row' => 3]));
        $this->ocrCalls = [];

        $response = $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.store', $page), [
                'polygon' => [[410, 180], [560, 180], [560, 210], [410, 210]],
            ])
            ->assertCreated()
            ->assertJsonPath('line.source', PageLine::SOURCE_MANUAL)
            // Not placed by itself: it waits for the reviewer to choose its
            // person, with where it seems to sit only suggested.
            ->assertJsonPath('line.column', 'Drawn line')
            ->assertJsonPath('line.row', null)
            ->assertJsonPath('line.flags', ['no_row'])
            ->assertJsonPath('suggestion', ['row' => 3, 'column_index' => 1]);

        // Read on its own, with nothing else on the page read again.
        $this->assertCount(1, $this->ocrCalls);
        $this->assertSame(['line-'.$response->json('line.id')], array_column($this->ocrCalls[0]['fields'], 'name'));
        $response->assertJsonPath('line.text', 'read line-'.$response->json('line.id'));
    }

    public function test_a_field_in_verify_can_be_moved_to_another_person_and_column(): void
    {
        $page = $this->processedPage();
        $between = $page->lines->first(fn (PageLine $line) => in_array('no_row', $line->flags, true));

        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.lines.place', ['page' => $page, 'line' => $between]), [
                'column_index' => 0,
                'row' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('line.column', 'Name')
            ->assertJsonPath('line.row', 3)
            ->assertJsonPath('line.flags', []);

        // Into a cell that already holds a line: both are flagged to check.
        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.lines.place', ['page' => $page, 'line' => $between]), [
                'column_index' => 0,
                'row' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('line.flags', ['shared_cell']);

        // Only rows and columns the page's table has.
        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.lines.place', ['page' => $page, 'line' => $between]), [
                'column_index' => 2,
                'row' => 4,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['column_index', 'row']);

        // Not another user's page.
        $this->actingAs(User::factory()->create())
            ->patchJson(route('documents.pages.lines.place', ['page' => $page, 'line' => $between]), [
                'column_index' => 0,
                'row' => 2,
            ])
            ->assertNotFound();
    }

    /**
     * A field added where a deleted crop was (Verify) takes that cell: the
     * deleted crop is left out of the record, so the cell is not shared.
     */
    public function test_a_field_placed_over_a_deleted_crop_does_not_share_its_cell(): void
    {
        $page = $this->processedPage();
        $between = $page->lines->first(fn (PageLine $line) => in_array('no_row', $line->flags, true));
        $occupant = $page->lines->first(fn (PageLine $line) => $line->column_index === 0 && $line->row === 1);

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.redraw', ['page' => $page, 'line' => $occupant]), ['needed' => true])
            ->assertOk();

        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.lines.place', ['page' => $page, 'line' => $between]), [
                'column_index' => 0,
                'row' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('line.column', 'Name')
            ->assertJsonPath('line.flags', []);
        $this->assertSame(['redraw'], $occupant->fresh()->flags);
    }

    /**
     * A row of a register's second page that landed on the wrong person is put
     * right in Verify by moving the whole row, or swapping two rows at once.
     */
    public function test_whole_rows_move_or_swap_together(): void
    {
        $page = $this->storedPage();
        $page->forceFill(['status' => DocumentPage::STATUS_READY])->save();
        $oneName = $this->makeLine($page, ['row' => 1, 'column_index' => 0]);
        $oneDate = $this->makeLine($page, ['row' => 1, 'column_index' => 1, 'column_name' => 'Date']);
        $two = $this->makeLine($page, ['row' => 2, 'column_index' => 0]);
        $three = $this->makeLine($page, ['row' => 3, 'column_index' => 0]);
        // Neither a layout box's field nor a line between two rows moves with a row.
        $field = $this->makeLine($page, ['source' => PageLine::SOURCE_FIELD, 'row' => 1, 'column_index' => null, 'column_name' => 'Remarks']);
        $between = $this->makeLine($page, ['row' => 2, 'flags' => ['no_row']]);
        $rowOf = fn (PageLine $line) => $line->fresh()->row;

        // Rows 1 and 2 swap in one request, every column of each going together.
        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.rows', $page), ['moves' => [['from' => 1, 'to' => 2], ['from' => 2, 'to' => 1]]])
            ->assertOk()
            ->assertJsonPath('moved', 3)
            ->assertJsonCount(6, 'lines');
        $this->assertSame([2, 2, 1, 3, 1, 2], array_map($rowOf, [$oneName, $oneDate, $two, $three, $field, $between]));

        // Into a row that has a line in that column already: both are flagged to check.
        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.rows', $page), ['moves' => [['from' => 3, 'to' => 1]]])
            ->assertOk();
        $this->assertSame(1, $rowOf($three));
        $this->assertContains('shared_cell', $two->fresh()->flags);
        $this->assertContains('shared_cell', $three->fresh()->flags);

        // Rows the page has, each moved once; and not another user's page.
        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.rows', $page), ['moves' => [['from' => 9, 'to' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('moves.0.from');
        $this->actingAs($page->creator)
            ->patchJson(route('documents.pages.rows', $page), ['moves' => [['from' => 1, 'to' => 2], ['from' => 1, 'to' => 3]]])
            ->assertUnprocessable();
        $this->actingAs(User::factory()->create())
            ->patchJson(route('documents.pages.rows', $page), ['moves' => [['from' => 1, 'to' => 2]]])
            ->assertNotFound();
    }

    public function test_a_missed_field_under_a_column_removed_in_align_can_join_a_person(): void
    {
        $page = $this->processedPage();
        // The template has a third column; the user removed it in Align, so the
        // page's grid has only Name and Date.
        $page->template->update(['columns' => [
            ...$page->template->columns,
            ['name' => "Mother's Name", 'box' => [0.8, 0.1, 0.15, 0.3]],
        ]]);
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => null, 'row' => 2]));

        // No column under the box: its row is only suggested.
        $line = $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.store', $page), [
                'polygon' => [[650, 130], [760, 130], [760, 160], [650, 160]],
            ])
            ->assertCreated()
            ->assertJsonPath('line.column', 'Drawn line')
            ->assertJsonPath('line.columnIndex', null)
            ->assertJsonPath('line.row', null)
            ->assertJsonPath('suggestion', ['row' => 2, 'column_index' => null])
            ->json('line');
        $route = route('documents.pages.lines.place', ['page' => $page, 'line' => $line['id']]);

        // Another person, with no column: allowed, and two such fields in one
        // row are not one cell shared.
        $this->actingAs($page->creator)->patchJson($route, ['row' => 1])
            ->assertOk()
            ->assertJsonPath('line.row', 1)
            ->assertJsonPath('line.columnIndex', null)
            ->assertJsonPath('line.flags', []);

        // Filed under the removed column, by its name.
        $this->actingAs($page->creator)->patchJson($route, ['row' => 1, 'column_name' => "Mother's Name"])
            ->assertOk()
            ->assertJsonPath('line.column', "Mother's Name")
            ->assertJsonPath('line.columnIndex', null);

        // Only a column the template has and the page does not, and not both ways at once.
        $this->actingAs($page->creator)->patchJson($route, ['row' => 1, 'column_name' => 'Name'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('column_name');
        $this->actingAs($page->creator)->patchJson($route, ['row' => 1, 'column_index' => 0, 'column_name' => "Mother's Name"])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('column_name');
        // A person is still needed.
        $this->actingAs($page->creator)->patchJson($route, ['column_index' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('row');
    }

    public function test_a_field_of_a_layout_box_joins_a_person_but_never_the_table(): void
    {
        $page = $this->processedPage();
        $columns = count($page->geometry['columns']);
        $rows = count($page->geometry['ruled_ys']) - 1;
        $field = $this->makeLine($page, ['source' => PageLine::SOURCE_FIELD, 'column_index' => null, 'column_name' => 'Remarks', 'row' => 1]);
        $route = route('documents.pages.lines.place', ['page' => $page, 'line' => $field]);

        // It joins person 1 and keeps its name and line number: it is not a cell.
        $this->actingAs($page->creator)->patchJson($route, ['column_index' => 0, 'row' => 1])
            ->assertOk()
            ->assertJsonPath('line.column', 'Remarks')
            ->assertJsonPath('line.columnIndex', null)
            ->assertJsonPath('line.row', 1)
            ->assertJsonPath('line.personGroup', 1)
            // After the person's columns.
            ->assertJsonPath('line.personFieldOrder', $columns);

        // Group fields: it starts a new person past the table's last row ...
        $person = $this->actingAs($page->creator)->patchJson($route, ['new_person' => true])
            ->assertOk()
            ->json('line.personGroup');
        $this->assertGreaterThan($rows, $person);

        // ... which a table field can join, and the next new person comes after it.
        $name = $page->lines()->where('column_name', 'Name')->where('row', 1)->firstOrFail();
        $nameRoute = route('documents.pages.lines.place', ['page' => $page, 'line' => $name]);
        $this->actingAs($page->creator)->patchJson($nameRoute, ['row' => $person, 'column_index' => 0])
            ->assertOk()
            ->assertJsonPath('line.row', $person);
        $this->actingAs($page->creator)->patchJson($nameRoute, ['new_person' => true, 'column_index' => 0])
            ->assertOk()
            ->assertJsonPath('line.row', $person + 1);

        // Ctrl+Z: back to the page's details.
        $this->actingAs($page->creator)->patchJson($route, ['page_details' => true])
            ->assertOk()
            ->assertJsonPath('line.personGroup', null)
            ->assertJsonPath('line.personFieldOrder', null)
            ->assertJsonPath('line.column', 'Remarks');

        // A person is needed, and only one way at once.
        $this->actingAs($page->creator)->patchJson($route, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('row');
        $this->actingAs($page->creator)->patchJson($route, ['page_details' => true, 'row' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page_details');
    }

    public function test_a_hand_drawn_line_is_cropped_and_placed_in_its_ledger_cell(): void
    {
        $page = $this->detectedPage();
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => 1, 'row' => 3]));

        $response = $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.store', $page), [
                'polygon' => [[410, 180], [560, 180], [560, 210], [410, 210]],
            ])
            ->assertCreated()
            ->assertJsonPath('line.column', 'Date')
            ->assertJsonPath('line.row', 3)
            ->assertJsonPath('line.adjusted', true)
            ->assertJsonPath('line.text', '');

        $this->assertSame(4, $page->lines()->count());
        $line = PageLine::findOrFail($response->json('line.id'));
        $this->assertSame(PageLine::SOURCE_MANUAL, $line->source);
        // Past every position used, so its crop cannot land on another's file.
        $this->assertSame(3, $line->position);
        Storage::disk('local')->assertExists($line->crop_path);
        $this->assertSame([], $this->ocrCalls, 'a drawn line is not read until Scan with OCR');
    }

    public function test_a_line_drawn_inside_a_rectangle_field_joins_that_field(): void
    {
        $page = $this->storedPage();
        $page->forceFill([
            'status' => DocumentPage::STATUS_DETECTED,
            'geometry' => [
                'columns' => [], 'ruled_ys' => [],
                'fields' => [['name' => 'Diseases', 'box' => [0.05, 0.1, 0.5, 0.6],
                    'person_group' => 2, 'person_field_order' => 1]],
            ],
        ])->save();
        $this->makeLine($page, ['source' => PageLine::SOURCE_FIELD, 'column_index' => null,
            'column_name' => 'Diseases', 'row' => 1]);
        // No ledger grid on this page, so the crop places it nowhere.
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => null, 'row' => null]));

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.store', $page), [
                'polygon' => [[60, 200], [300, 200], [300, 230], [60, 230]],
            ])
            ->assertCreated()
            ->assertJsonPath('line.source', PageLine::SOURCE_FIELD)
            ->assertJsonPath('line.column', 'Diseases')
            // After the line already there, so none of them is renumbered.
            ->assertJsonPath('line.row', 2)
            ->assertJsonPath('line.personGroup', 2)
            ->assertJsonPath('line.flags', []);
    }

    public function test_a_line_drawn_outside_every_column_and_field_is_flagged_for_review(): void
    {
        $page = $this->storedPage();
        $page->forceFill(['status' => DocumentPage::STATUS_DETECTED])->save();
        $this->app->instance(LineMarkers::class, $this->stubMarkers(cropPlacement: ['column_index' => null, 'row' => null]));

        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.store', $page), [
                'polygon' => [[10, 560], [200, 560], [200, 590], [10, 590]],
            ])
            ->assertCreated()
            ->assertJsonPath('line.column', 'Drawn line')
            ->assertJsonPath('line.flags', ['no_row']);
    }

    public function test_a_line_cannot_be_drawn_while_the_page_is_processed_or_by_another_user(): void
    {
        $page = $this->processedPage();

        $page->forceFill(['status' => DocumentPage::STATUS_READING])->save();
        $this->actingAs($page->creator)
            ->postJson(route('documents.pages.lines.store', $page), [
                'polygon' => [[10, 10], [50, 10], [50, 30]],
            ])
            ->assertStatus(409);
        $page->forceFill(['status' => DocumentPage::STATUS_READY])->save();

        $this->actingAs(User::factory()->create())
            ->postJson(route('documents.pages.lines.store', $page), [
                'polygon' => [[10, 10], [50, 10], [50, 30]],
            ])
            ->assertNotFound();
    }

    public function test_deleting_a_line_is_scoped_to_its_own_page_and_owner(): void
    {
        $page = $this->detectedPage();
        $line = $page->lines->first();
        $otherPage = $this->storedPage();

        // A line that belongs to a different page than the one named: 404.
        $this->actingAs($page->creator)
            ->deleteJson(route('documents.pages.lines.destroy', ['page' => $otherPage, 'line' => $line]))
            ->assertNotFound();

        // Another user's unsubmitted page does not exist for them.
        $this->actingAs(User::factory()->create())
            ->deleteJson(route('documents.pages.lines.destroy', ['page' => $page, 'line' => $line]))
            ->assertNotFound();

        $this->assertDatabaseHas('page_lines', ['id' => $line->getKey()]);
    }

    /**
     * A page holding two lines in the same ledger cell, both already flagged
     * shared_cell, for testing that removing one clears the other's flag.
     *
     * @return array{0: DocumentPage, 1: PageLine, 2: PageLine}
     */
    private function pageWithTwoLinesInOneCell(): array
    {
        $page = $this->storedPage();
        $page->forceFill(['status' => DocumentPage::STATUS_DETECTED])->save();
        $shared = ['source' => 'kraken', 'column_index' => 0, 'column_name' => 'Name', 'row' => 1, 'flags' => ['shared_cell']];
        $stray = $this->makeLine($page, $shared);
        $kept = $this->makeLine($page, $shared);

        return [$page, $stray, $kept];
    }

    /** @param array<string, mixed> $overrides */
    private function makeLine(DocumentPage $page, array $overrides = []): PageLine
    {
        $line = $page->lines()->create(array_merge([
            'position' => $page->lines()->count(),
            'source' => 'kraken',
            'column_index' => 0,
            'column_name' => 'Name',
            'row' => 1,
            'polygon' => [[10, 10], [50, 10], [50, 30], [10, 30]],
            'bbox' => [10, 10, 40, 20],
            'crop_path' => $page->directory().'/crops/'.Str::random(8).'.png',
            'flags' => [],
        ], $overrides));
        Storage::disk('local')->put($line->crop_path, 'crop');

        return $line;
    }

    private function ledgerTemplate(): DocumentTemplate
    {
        $template = DocumentTemplate::activeFor(DocumentType::Birth);
        $template->update([
            'columns' => [
                ['name' => 'Name', 'box' => [0.05, 0.1, 0.45, 0.3]],
                ['name' => 'Date', 'box' => [0.5, 0.1, 0.3, 0.3]],
            ],
            'ruled_ys' => [0.1, 0.2, 0.3, 0.4],
        ]);

        return $template->fresh(['fields', 'documentTypeDefinition']);
    }

    /** @return array<string, mixed> */
    private function geometry(): array
    {
        return [
            'columns' => [
                ['name' => 'Name', 'box' => [0.05, 0.1, 0.45, 0.3]],
                ['name' => 'Date', 'box' => [0.5, 0.1, 0.3, 0.3]],
            ],
            'ruled_ys' => [0.1, 0.2, 0.3, 0.4],
            'fields' => [],
        ];
    }

    private function storedPage(): DocumentPage
    {
        $template = $this->ledgerTemplate();
        $page = DocumentPage::create([
            'document_template_id' => $template->getKey(),
            'created_by' => User::factory()->create()->getKey(),
            'status' => DocumentPage::STATUS_QUEUED,
            'image_path' => '',
            'width' => 800,
            'height' => 600,
            'geometry' => $this->geometry(),
            'ocr_model_key' => 'test-model',
        ]);
        $path = $page->directory().'/page.png';
        Storage::disk('local')->put($path, UploadedFile::fake()->image('page.png', 800, 600)->getContent());
        $page->forceFill(['image_path' => $path])->save();

        return $page;
    }

    private function detectedPage(): DocumentPage
    {
        $this->app->instance(LineMarkers::class, $this->stubMarkers());
        $page = $this->storedPage();
        ProcessDocumentPage::dispatchSync($page->getKey(), ProcessDocumentPage::MODE_DETECT);

        return $page->fresh(['lines', 'creator']);
    }

    private function processedPage(): DocumentPage
    {
        $this->app->instance(LineMarkers::class, $this->stubMarkers());
        $page = $this->storedPage();
        ProcessDocumentPage::dispatchSync($page->getKey());

        return $page->fresh(['lines', 'creator']);
    }

    /**
     * Stands in for line_markers.py: writes crop files where the script would
     * and returns lines.json-shaped data.
     *
     * @param  array{column_index: int|null, row: int|null}  $cropPlacement
     */
    private function stubMarkers(array $cropPlacement = ['column_index' => 1, 'row' => 2]): LineMarkers
    {
        return new class($cropPlacement) extends LineMarkers
        {
            public function __construct(private readonly array $placement) {}

            public function process(string $pagePath, array $geometry, string $outDirectory): array
            {
                $lines = [
                    ['source' => 'kraken', 'column_index' => 0, 'column' => 'Name', 'row' => 1, 'flags' => [],
                        'polygon' => [[40, 60], [300, 60], [300, 110], [40, 110]], 'bbox' => [40, 60, 260, 50]],
                    ['source' => 'ink', 'column_index' => 0, 'column' => 'Name', 'row' => 2, 'flags' => [],
                        'polygon' => [[40, 120], [200, 120], [200, 170], [40, 170]], 'bbox' => [40, 120, 160, 50]],
                    ['source' => 'kraken', 'column_index' => 1, 'column' => 'Date', 'row' => null, 'flags' => ['no_row'],
                        'polygon' => [[400, 105], [560, 105], [560, 130], [400, 130]], 'bbox' => [400, 105, 160, 25]],
                ];
                File::ensureDirectoryExists($outDirectory.'/crops');
                foreach ($lines as $index => &$line) {
                    $line['crop'] = sprintf('crops/%03d.png', $index + 1);
                    $line['baseline'] = null;
                    File::put($outDirectory.'/'.$line['crop'], 'crop-'.$index);
                }
                File::put($outDirectory.'/lines.json', json_encode(['lines' => $lines]));

                // What ml/line_markers.py reports about the grid as a whole; one code the app
                // does not know, to be dropped.
                $notes = [
                    ['code' => 'lines_below_grid', 'count' => 8, 'rows' => 2],
                    ['code' => 'grid_moved', 'rows' => -1],
                    ['code' => 'something_new', 'count' => 3],
                ];

                return ['lines' => $lines, 'size' => [800, 600], 'notes' => $notes];
            }

            public function detect(string $pagePath, array $geometry, string $outDirectory): array
            {
                // Straightened and fitted: the page grew a little when rotated,
                // and the columns moved to where this page has its table.
                $result = $this->process($pagePath, $geometry, $outDirectory);
                $fitted = $geometry;
                $fitted['columns'][0]['box'] = [0.08, 0.12, 0.44, 0.3];
                $fitted['ruled_ys'] = [0.12, 0.22, 0.32, 0.42];

                return array_merge($result, ['size' => [820, 610], 'deskew' => 1.5, 'geometry' => $fitted,
                    'fit' => ['fitted' => true]]);
            }

            public function snap(string $imagePath, array $geometry, bool $linesOnly = false): array
            {
                // Fitted to the page's table, whose rows go one further than the
                // template's; the last line has no printed rule (estimated).
                $fitted = $geometry;
                $fitted['columns'][0]['box'] = [0.06, 0.11, 0.44, 0.3];
                $fitted['ruled_ys'] = [0.11, 0.21, 0.31, 0.41, 0.51];
                $rows = ['from_page' => true, 'count' => 4, 'template' => 3, 'estimated' => [4]];

                return ['fit' => ['fitted' => true, 'rows' => $rows], 'geometry' => $fitted, 'size' => [800, 600],
                    'lines' => ['vertical' => [0.06, 0.5, 0.8], 'horizontal' => [0.11, 0.21, 0.31, 0.41]]];
            }

            public function crop(string $pagePath, array $polygon, string $outPath, ?string $linesPath = null): array
            {
                File::ensureDirectoryExists(dirname($outPath));
                File::put($outPath, 'recrop');

                return ['bbox' => [410, 120, 150, 30], 'column_index' => $this->placement['column_index'],
                    'row' => $this->placement['row'], 'flags' => $this->placement['row'] === null ? ['no_row'] : []];
            }
        };
    }
}

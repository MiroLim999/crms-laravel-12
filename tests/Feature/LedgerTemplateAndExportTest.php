<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\RecordStatus;
use App\Models\AuditLog;
use App\Models\CivilRecord;
use App\Models\DocumentPage;
use App\Models\DocumentTemplate;
use App\Models\User;
use App\Services\Lines\LineMarkers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Ledger templates (columns + ruled row lines), grid detection, the training
 * export and pruning of unsubmitted pages.
 */
class LedgerTemplateAndExportTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = [
        ['name' => "Child's Name", 'box' => [0.1, 0.2, 0.3, 0.6]],
        ['name' => 'Date of Birth', 'box' => [0.4, 0.2, 0.2, 0.6]],
    ];

    public function test_a_ledger_template_stores_columns_and_ruled_lines_instead_of_row_rectangles(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create())->post(route('templates.store'), [
            'name' => 'Register of births 1950s',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 11 / 8.5,
            'grouping_mode' => 'auto',
            'fields_json' => json_encode([], JSON_THROW_ON_ERROR),
            'columns_json' => json_encode([
                [...self::COLUMNS[0], 'role' => 'name'],
                self::COLUMNS[1],
            ], JSON_THROW_ON_ERROR),
            'ruled_ys_json' => json_encode([0.2, 0.35, 0.5, 0.65, 0.8], JSON_THROW_ON_ERROR),
            'sample_document' => UploadedFile::fake()->image('register.png', 1200, 900),
            'publish' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $template = DocumentTemplate::where('name', 'Register of births 1950s')->firstOrFail();
        $this->assertTrue($template->isLedger());
        $this->assertTrue($template->is_active);
        $this->assertSame(0, $template->fields()->count());
        $this->assertSame("Child's Name", $template->columns[0]['name']);
        $this->assertSame([0.2, 0.35, 0.5, 0.65, 0.8], $template->ruled_ys);
        $this->assertSame('column', $template->columnBoxes()[1]['kind']);
        $this->assertSame(1, $template->columnBoxes()[1]['columnIndex']);
    }

    public function test_tilted_fields_and_a_tilted_grid_are_saved_and_offered_to_the_scan(): void
    {
        $this->actingAs(User::factory()->create())->post(route('templates.store'), [
            'name' => 'Tilted register',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 11 / 8.5,
            'grouping_mode' => 'auto',
            'fields_json' => json_encode([
                ['name' => 'Remarks', 'x' => 0.1, 'y' => 0.05, 'width' => 0.3, 'height' => 0.05, 'angle' => -4.26],
                ['name' => 'Page number', 'x' => 0.6, 'y' => 0.05, 'width' => 0.1, 'height' => 0.05],
            ], JSON_THROW_ON_ERROR),
            // Each column keeps its own tilt.
            'columns_json' => json_encode([
                [...self::COLUMNS[0], 'angle' => 1.5],
                [...self::COLUMNS[1], 'angle' => -0.5],
            ], JSON_THROW_ON_ERROR),
            'ruled_ys_json' => json_encode([0.2, 0.35, 0.5, 0.65, 0.8], JSON_THROW_ON_ERROR),
            'publish' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $template = DocumentTemplate::where('name', 'Tilted register')->firstOrFail();
        $this->assertSame([-4.3, 0.0], $template->fields->pluck('angle')->all());
        $this->assertEquals([1.5, -0.5], array_column($template->columns, 'angle'));

        $boxes = collect($template->markerBoxes())->keyBy('name');
        $this->assertSame(-4.3, $boxes['Remarks']['angle']);
        $this->assertSame(0.0, $boxes['Page number']['angle']);
        $this->assertSame(1.5, $boxes["Child's Name"]['angle']);

        $this->actingAs(User::factory()->create())->post(route('templates.store'), [
            'name' => 'Over-turned',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 11 / 8.5,
            'grouping_mode' => 'auto',
            'fields_json' => json_encode([['name' => 'A', 'x' => 0.1, 'y' => 0.1, 'width' => 0.2, 'height' => 0.1, 'angle' => 200]], JSON_THROW_ON_ERROR),
        ])->assertSessionHasErrors('fields.0.angle');
    }

    public function test_row_line_column_bends_are_kept_with_the_layout_and_the_scan_starts_from_them(): void
    {
        $this->makeStarterLayouts();
        $admin = User::factory()->create();
        $this->actingAs($admin)->post(route('templates.store'), [
            'name' => 'Bent register',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 11 / 8.5,
            'grouping_mode' => 'auto',
            'fields_json' => json_encode([], JSON_THROW_ON_ERROR),
            'columns_json' => json_encode(self::COLUMNS, JSON_THROW_ON_ERROR),
            'ruled_ys_json' => json_encode([0.2, 0.4, 0.6, 0.8], JSON_THROW_ON_ERROR),
            // Line 1 bent: column 2's left end up, its right end down. An older lone number is a
            // left end, a shift past ±0.2 is held there, and a line moved nowhere is straight (null).
            // Line 3 straight at its ends but curved by points added inside column 1: kept, sorted
            // across the column, those outside it (t not between 0 and 1) dropped, at most 4.
            'ruled_bends_json' => json_encode([
                [[0, 0], [-0.01, 0.02]],
                [0.5, 0],
                [[0, 0, [[0.7, 0.01], [0.3, -0.005], [1.2, 0.01]]], [0, 0]],
                // Line 4 straight up and down, but the square where the columns meet slid sideways
                // (a fourth entry [left, right]); a slide past ±0.5 is held there.
                [[0, 0, [], [0, 9]], [0, 0, [], [-0.03, 0]]],
            ], JSON_THROW_ON_ERROR),
            'publish' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $template = DocumentTemplate::where('name', 'Bent register')->firstOrFail();
        $this->assertEquals([
            [[0, 0], [-0.01, 0.02]],
            [[0.2, 0], [0, 0]],
            [[0, 0, [[0.3, -0.005], [0.7, 0.01]]], [0, 0]],
            [[0, 0, [], [0, 0.5]], [0, 0, [], [-0.03, 0]]],
        ], $template->ruled_bends);

        $this->actingAs($admin)->get(route('templates.edit', $template))
            ->assertOk()
            ->assertSee('initialRuledBends', false);

        // The Align step starts its row lines from them.
        // As the birth layout in use, the Align step starts its row lines from its bends.
        DocumentTemplate::whereKeyNot($template->getKey())->update(['is_active' => false]);
        $template->forceFill(['is_active' => true])->save();
        $this->assertTrue(DocumentTemplate::activeFor(DocumentType::Birth)->is($template));
        $this->actingAs($admin)->get(route('documents.workspace', ['type' => 'birth']))
            ->assertOk()
            ->assertViewHas('ruledBends', $template->ruled_bends);
    }

    public function test_each_row_line_keeps_its_own_tilt_and_the_builder_and_scan_are_given_it(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->post(route('templates.store'), [
            'name' => 'Wavy register',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 11 / 8.5,
            'grouping_mode' => 'auto',
            'fields_json' => json_encode([], JSON_THROW_ON_ERROR),
            'columns_json' => json_encode(self::COLUMNS, JSON_THROW_ON_ERROR),
            'ruled_ys_json' => json_encode([0.2, 0.35, 0.5, 0.65, 0.8], JSON_THROW_ON_ERROR),
            // Only three given: the rest are 0. Tenths of a degree.
            'ruled_tilts_json' => json_encode([0.0, 1.24, -0.8], JSON_THROW_ON_ERROR),
            // Line 2 stretched, line 3 too short to count, the rest the table's width.
            'ruled_spans_json' => json_encode([null, null, [0.05, 0.9], null, [0.4, 0.42]], JSON_THROW_ON_ERROR),
            'publish' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $template = DocumentTemplate::where('name', 'Wavy register')->firstOrFail();
        $this->assertSame([0.0, 1.2, -0.8, 0.0, 0.0], array_map('floatval', $template->ruled_tilts));
        $this->assertSame([null, null, [0.05, 0.9], null, null], $template->ruled_spans);

        $this->actingAs($admin)->get(route('templates.edit', $template))
            ->assertOk()
            ->assertSee('initialRuledTilts', false);

        $this->actingAs($admin)->post(route('templates.store'), [
            'name' => 'Over-tilted line',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 11 / 8.5,
            'grouping_mode' => 'auto',
            'fields_json' => json_encode([], JSON_THROW_ON_ERROR),
            'columns_json' => json_encode(self::COLUMNS, JSON_THROW_ON_ERROR),
            'ruled_ys_json' => json_encode([0.2, 0.5, 0.8], JSON_THROW_ON_ERROR),
            'ruled_tilts_json' => json_encode([0, 90, 0], JSON_THROW_ON_ERROR),
        ])->assertSessionHasErrors('ruled_tilts.1');
    }

    public function test_columns_need_ruled_lines_running_top_to_bottom(): void
    {
        $admin = User::factory()->create();
        $payload = [
            'name' => 'Broken ledger',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 8.5 / 11,
            'fields_json' => json_encode([], JSON_THROW_ON_ERROR),
            'columns_json' => json_encode(self::COLUMNS, JSON_THROW_ON_ERROR),
        ];

        $this->actingAs($admin)->post(route('templates.store'), [...$payload, 'ruled_ys_json' => '[]'])
            ->assertSessionHasErrors('ruled_ys');
        $this->actingAs($admin)->post(route('templates.store'), [...$payload, 'ruled_ys_json' => '[0.5, 0.3]'])
            ->assertSessionHasErrors('ruled_ys');
        $this->assertDatabaseMissing('document_templates', ['name' => 'Broken ledger']);
    }

    public function test_a_column_cannot_share_a_name_with_a_field(): void
    {
        $this->actingAs(User::factory()->create())->post(route('templates.store'), [
            'name' => 'Clashing names',
            'doc_type' => DocumentType::Birth->value,
            'page_ratio' => 8.5 / 11,
            'fields_json' => json_encode([[
                'name' => "child's name", 'x' => 0.1, 'y' => 0.05, 'width' => 0.2, 'height' => 0.05,
            ]], JSON_THROW_ON_ERROR),
            'columns_json' => json_encode(self::COLUMNS, JSON_THROW_ON_ERROR),
            'ruled_ys_json' => '[0.2, 0.5, 0.8]',
        ])->assertSessionHasErrors('columns.0.name');
    }

    public function test_an_existing_rectangle_template_keeps_working_and_reopens_without_a_grid(): void
    {
        $this->makeStarterLayouts();
        $template = DocumentTemplate::activeFor(DocumentType::Birth);

        $this->assertFalse($template->isLedger());
        $this->assertSame([], $template->columnBoxes());
        $this->assertCount($template->fields->count(), $template->markerBoxes());

        $this->actingAs(User::factory()->create())
            ->get(route('templates.edit', $template))
            ->assertOk()
            // The grid controls are offered (the Rows control of the layout card).
            ->assertSee('id="ledgerRowsLabel"', escape: false)
            ->assertSee('"initialColumns":[]', escape: false);
    }

    public function test_grid_detection_returns_the_suggestion_and_discards_the_image(): void
    {
        Storage::fake('local');
        $this->app->instance(LineMarkers::class, new class extends LineMarkers
        {
            public function grid(string $imagePath, bool $flex = false): array
            {
                return ['suggestion' => [
                    'ruled_ys' => [0.2, 0.3, 0.4],
                    'columns' => [['box' => [0.1, 0.2, 0.3, 0.2]]],
                    'estimated_ys' => 1,
                ]];
            }
        });

        $this->actingAs(User::factory()->create())
            ->post(route('templates.detect-grid'), ['image' => UploadedFile::fake()->image('sample.png', 400, 300)])
            ->assertOk()
            ->assertJson(['ruled_ys' => [0.2, 0.3, 0.4], 'estimated_ys' => 1])
            // No table bent onto the sample: the straight suggestion alone.
            ->assertJsonPath('flex', null);

        $this->assertSame([], Storage::disk('local')->allFiles('template-grid'));
    }

    public function test_grid_detection_returns_the_table_bent_onto_the_sample(): void
    {
        Storage::fake('local');
        $this->app->instance(LineMarkers::class, new class extends LineMarkers
        {
            public function grid(string $imagePath, bool $flex = false): array
            {
                return [
                    'suggestion' => ['ruled_ys' => [0.2, 0.3, 0.4], 'columns' => [['box' => [0.1, 0.2, 0.3, 0.2]]]],
                    // As Snap to table bends a staff page's grid: only when Detect asks for it.
                    'flex' => ! $flex ? null : [
                        'columns' => [['box' => [0.1, 0.2, 0.3, 0.2], 'angle' => 0.4]],
                        'ruled_ys' => [0.2, 0.31, 0.4],
                        'tilts' => [0.0, 0.2, 0.0],
                        'bends' => [null, [[0.0, 0.006]], null],
                        'estimated' => [2],
                        'score' => 0.8,
                    ],
                ];
            }
        });

        // The printed lines alone (as a sample opens): no bent grid asked for.
        $this->actingAs(User::factory()->create())
            ->post(route('templates.detect-grid'), ['image' => UploadedFile::fake()->image('sample.png', 400, 300)])
            ->assertOk()
            ->assertJsonPath('flex', null);

        $this->actingAs(User::factory()->create())
            ->post(route('templates.detect-grid'), ['image' => UploadedFile::fake()->image('sample.png', 400, 300), 'flex' => '1'])
            ->assertOk()
            ->assertExactJson([
                'ruled_ys' => [0.2, 0.3, 0.4],
                'columns' => [['box' => [0.1, 0.2, 0.3, 0.2]]],
                'estimated_ys' => 0,
                'bridged_ys' => [],
                'frame_bottom' => null,
                'tilt' => 0,
                'lines' => ['horizontal' => [], 'vertical' => []],
                'flex' => [
                    'columns' => [['box' => [0.1, 0.2, 0.3, 0.2], 'angle' => 0.4]],
                    'ruled_ys' => [0.2, 0.31, 0.4],
                    'tilts' => [0, 0.2, 0],
                    'bends' => [null, [[0, 0.006]], null],
                    'estimated' => [2],
                ],
            ]);
    }

    public function test_a_grid_from_four_corners_is_bent_onto_the_sample_and_the_image_discarded(): void
    {
        Storage::fake('local');
        $markers = new class extends LineMarkers
        {
            /** @var array<string, mixed> */
            public array $asked = [];

            public function corners(string $imagePath, array $corners, ?int $rows, int $columns, ?array $layout = null, array $edgePoints = []): array
            {
                $this->asked = compact('corners', 'rows', 'columns', 'layout');
                if ($edgePoints !== []) {
                    $this->asked['edge_points'] = $edgePoints;
                }
                if ($rows === 99) {
                    throw new \App\Services\Lines\LineMarkersException('Line detection failed: ValueError: The four corners are too close together: click the corners of the whole table.');
                }

                return [
                    'counted' => $rows === null,
                    'columns' => [['box' => [0.1, 0.2, 0.3, 0.6], 'angle' => 1.2], ['box' => [0.4, 0.2, 0.4, 0.6]]],
                    'ruled_ys' => [0.2, 0.5, 0.8],
                    'tilts' => [0.0, 0.3, 0.0],
                    'bends' => [null, [[0.0, 0.01], [0.01, 0.0]], null],
                    'estimated' => [1],
                ];
            }
        };
        $this->app->instance(LineMarkers::class, $markers);
        $corners = [[0.1, 0.2], [0.8, 0.21], [0.8, 0.8], [0.1, 0.79]];

        $this->actingAs(User::factory()->create())
            ->post(route('templates.grid-from-corners'), [
                'image' => UploadedFile::fake()->image('sample.png', 400, 300),
                'corners' => $corners,
                'rows' => 2,
                'columns' => 2,
            ])
            ->assertOk()
            ->assertJson([
                'ruled_ys' => [0.2, 0.5, 0.8],
                'tilts' => [0, 0.3, 0],
                'bends' => [null, [[0, 0.01], [0.01, 0]], null],
                'estimated' => [1],
            ])
            ->assertJsonPath('columns.0.angle', 1.2);

        $this->assertSame(['corners' => $corners, 'rows' => 2, 'columns' => 2, 'layout' => null], $markers->asked);
        $this->assertSame([], Storage::disk('local')->allFiles('template-grid'));

        // The layout's own columns go along when there are as many as asked for (kept, not found afresh).
        $this->actingAs(User::factory()->create())
            ->post(route('templates.grid-from-corners'), [
                'image' => UploadedFile::fake()->image('sample.png', 400, 300),
                'corners' => $corners,
                'rows' => 2,
                'columns' => 2,
                'layout' => [[0, 0.4], [0.55, 1]],
            ])
            ->assertOk();
        $this->assertSame([[0.0, 0.4], [0.55, 1.0]], $markers->asked['layout']);

        // As in the Align step: no rows typed (counted on the sample), and dots on a curled outline.
        $edgePoints = [[0.45, 0.23], [0.45, 0.82]];
        $this->actingAs(User::factory()->create())
            ->post(route('templates.grid-from-corners'), [
                'image' => UploadedFile::fake()->image('sample.png', 400, 300),
                'corners' => $corners,
                'columns' => 2,
                'edge_points' => $edgePoints,
            ])
            ->assertOk()
            ->assertJson(['counted' => true]);
        $this->assertSame(['corners' => $corners, 'rows' => null, 'columns' => 2, 'layout' => null,
            'edge_points' => $edgePoints], $markers->asked);

        // The script's reason is shown without its "ValueError:" prefix.
        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('templates.grid-from-corners'), [
                'image' => UploadedFile::fake()->image('sample.png', 400, 300),
                'corners' => $corners,
                'rows' => 99,
                'columns' => 2,
            ])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'The four corners are too close together: click the corners of the whole table.']);

        // Three corners, or a corner off the page, are refused.
        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('templates.grid-from-corners'), [
                'image' => UploadedFile::fake()->image('sample.png', 400, 300),
                'corners' => array_slice($corners, 0, 3),
                'rows' => 2,
                'columns' => 2,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('corners');
        $this->actingAs(User::factory()->create())
            ->withHeader('Accept', 'application/json')
            ->post(route('templates.grid-from-corners'), [
                'image' => UploadedFile::fake()->image('sample.png', 400, 300),
                'corners' => [[0.1, 0.2], [1.3, 0.2], [0.8, 0.8], [0.1, 0.8]],
                'rows' => 0,
                'columns' => 2,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['corners.1.0', 'rows']);
    }

    public function test_training_export_writes_the_exact_crops_with_their_corrected_text(): void
    {
        Storage::fake('local');
        $this->makeStarterLayouts();
        $user = User::factory()->create();
        $record = CivilRecord::create([
            'doc_type' => DocumentType::Birth->value,
            'status' => RecordStatus::Submitted,
            'created_by' => $user->getKey(),
            'submitted_by' => $user->getKey(),
            'submitted_at' => now(),
        ]);
        Storage::disk('local')->put('records/'.$record->getKey().'/crops/001.png', 'exact-crop-bytes');

        $record->fields()->create([
            'name' => "Child's Name · row 3", 'ocr_text' => 'Juan Dela Crux', 'verified_value' => 'Juan Dela Cruz',
            'crop_path' => 'records/'.$record->getKey().'/crops/001.png',
            'line_column' => "Child's Name", 'line_row' => 3, 'polygon' => [[0.1, 0.2], [0.3, 0.2], [0.3, 0.25]],
            'x' => 0.1, 'y' => 0.2, 'width' => 0.2, 'height' => 0.05, 'sort_order' => 0,
        ]);
        // Captured before outlines existed: no crop was kept, so it is not exported.
        $record->fields()->create([
            'name' => 'Registry number', 'verified_value' => '1978-083',
            'x' => 0.1, 'y' => 0.1, 'width' => 0.2, 'height' => 0.05, 'sort_order' => 1,
        ]);

        $out = Storage::disk('local')->path('export-test');
        $this->artisan('crms:export-training', ['--out' => $out])
            ->expectsOutputToContain('Exported 1 line(s)')
            ->expectsOutputToContain('1 verified field(s) predate line outlines')
            ->assertSuccessful();

        $rows = array_map('str_getcsv', file($out.'/labels.csv', FILE_IGNORE_NEW_LINES));
        $this->assertSame(['file_name', 'text', 'doc_id', 'column', 'row'], $rows[0]);
        $this->assertCount(2, $rows);
        [$fileName, $text, $docId, $column, $row] = $rows[1];
        $this->assertSame('Juan Dela Cruz', $text);
        $this->assertSame((string) $record->getKey(), $docId);
        $this->assertSame("Child's Name", $column);
        $this->assertSame('3', $row);
        $this->assertSame('exact-crop-bytes', File::get($out.'/'.$fileName));
        $this->assertTrue(AuditLog::where('action', 'training.exported')->exists());
    }

    public function test_training_export_can_write_a_local_test_set_for_the_evaluation_script(): void
    {
        Storage::fake('local');
        $this->makeStarterLayouts();
        $user = User::factory()->create();
        $record = CivilRecord::create([
            'doc_type' => DocumentType::Birth->value,
            'status' => RecordStatus::Submitted,
            'created_by' => $user->getKey(),
            'submitted_by' => $user->getKey(),
            'submitted_at' => now(),
        ]);
        foreach ([['Juan Dela Crux', 'Juan Dela Cruz'], ['Cebu', 'Cebu']] as $i => [$read, $verified]) {
            Storage::disk('local')->put("records/{$record->getKey()}/crops/{$i}.png", "crop-{$i}");
            $record->fields()->create([
                'name' => "Line {$i}", 'ocr_text' => $read, 'verified_value' => $verified,
                'crop_path' => "records/{$record->getKey()}/crops/{$i}.png",
                'x' => 0.1, 'y' => 0.2, 'width' => 0.2, 'height' => 0.05, 'sort_order' => $i,
            ]);
        }

        $name = 'phpunit-real-lines-'.uniqid();
        $root = base_path('ml/datasets/'.$name);
        try {
            $this->artisan('crms:export-training', ['--test-set' => $name])
                ->expectsOutputToContain('Wrote 2 real line(s) from 1 record(s)')
                ->expectsOutputToContain('The reading was changed for 1 of them')
                ->assertSuccessful();

            $rows = array_map('str_getcsv', file($root.'/manifest.csv', FILE_IGNORE_NEW_LINES));
            $this->assertSame(['filename', 'label', 'split', 'source', 'record_id', 'hand_corrected'], $rows[0]);
            $this->assertCount(3, $rows);
            $this->assertSame(['Juan Dela Cruz', 'test', 'crms', (string) $record->getKey(), '1'], array_slice($rows[1], 1));
            $this->assertSame(['Cebu', 'test', 'crms', (string) $record->getKey(), '0'], array_slice($rows[2], 1));
            $this->assertSame('crop-0', File::get($root.'/test/'.$rows[1][0]));

            // Never overwrites an existing test set, and refuses names that are not one folder.
            $this->artisan('crms:export-training', ['--test-set' => $name])->assertFailed();
            $this->artisan('crms:export-training', ['--test-set' => '../escape'])->assertFailed();
            $this->assertDirectoryDoesNotExist(base_path('ml/escape'));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_unsubmitted_pages_are_pruned_with_their_files(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $make = function (string $age) use ($user) {
            $page = DocumentPage::create([
                'created_by' => $user->getKey(), 'status' => 'ready', 'image_path' => 'x',
                'width' => 10, 'height' => 10, 'geometry' => ['columns' => [], 'ruled_ys' => [], 'fields' => []],
            ]);
            Storage::disk('local')->put($page->directory().'/page.png', 'png');
            $page->forceFill(['updated_at' => now()->sub($age)])->saveQuietly();

            return $page;
        };
        $stale = $make('2 days');
        $fresh = $make('1 hour');

        $this->artisan('documents:prune-pages')->assertSuccessful();

        $this->assertModelMissing($stale);
        $this->assertModelExists($fresh);
        Storage::disk('local')->assertMissing($stale->directory().'/page.png');
        Storage::disk('local')->assertExists($fresh->directory().'/page.png');
    }

    /**
     * A batch keeps each queued page's original scan in documents/workspace,
     * outside the page's folder: it is pruned with its page, and one whose page
     * is gone already is swept once it is old.
     */
    public function test_a_batch_pages_queued_scan_is_pruned_with_it(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $user = User::factory()->create();
        $make = function (string $age) use ($user, $disk) {
            $page = DocumentPage::create([
                'created_by' => $user->getKey(), 'status' => 'queued', 'image_path' => 'x',
                'width' => 10, 'height' => 10, 'geometry' => ['columns' => [], 'ruled_ys' => [], 'fields' => []],
            ]);
            $scan = "documents/workspace/batch_1/{$page->getKey()}-BIRTHS.pdf";
            $disk->put($scan, 'pdf');
            $disk->put($page->directory().'/workspace_scan.json', json_encode(['path' => $scan]));
            $page->forceFill(['updated_at' => now()->sub($age)])->saveQuietly();

            return [$page, $scan];
        };
        [$stale, $staleScan] = $make('2 days');
        [$fresh, $freshScan] = $make('1 hour');
        // A scan left by a page already gone (old), and one still in use by no page but new.
        $disk->put('documents/workspace/batch_2/999999-OLD.pdf', 'pdf');
        touch($disk->path('documents/workspace/batch_2/999999-OLD.pdf'), now()->subDays(2)->getTimestamp());
        $disk->put('documents/workspace/batch_3/999998-NEW.pdf', 'pdf');

        $this->artisan('documents:prune-pages')->assertSuccessful();

        $this->assertModelMissing($stale);
        $disk->assertMissing($staleScan);
        $this->assertModelExists($fresh);
        $disk->assertExists($freshScan);
        $disk->assertMissing('documents/workspace/batch_2/999999-OLD.pdf');
        $disk->assertMissing('documents/workspace/batch_2');
        $disk->assertExists('documents/workspace/batch_3/999998-NEW.pdf');
    }
}

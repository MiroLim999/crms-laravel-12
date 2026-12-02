@extends('layouts.app')

@section('title', 'Dashboard')
@section('body-class', 'dashboard-page')

@section('content')
    @php
        $headline = $analytics['headline'];
        $quality = $analytics['ocr_quality'];
        $trend = $analytics['trend'];

        // What the archive holds, all time: the total card's breakdown. The
        // trend chart beside it shows the chosen period, over time.
        $archiveTypes = collect($analytics['archive_types']);
        $archiveTotal = (int) $archiveTypes->sum('total');
        $archiveShare = fn (int $total): float => $archiveTotal > 0 ? round($total / $archiveTotal * 100, 1) : 0.0;

        // Each panel keeps its own reporting period.
        $trendScope = $scopes['trend'];
        $requestsScope = $scopes['requests'];
        $percent = fn (int|float|null $value): string => $value === null ? '—' : number_format($value, 1).'%';
        $comparisonNote = number_format($headline['period_records']).' in '.$trendScope['label']
            .' · '.number_format($headline['previous_records']).' in '.$trendScope['previous_label'];
        $belowNoun = $quality['below_threshold'] === 1 ? 'field' : 'fields';

        // OCR Performance sets the model in use against TrOCR Base, on the
        // scores each earned on the locked test set. A model with no scores
        // is named but never drawn, so the chart shows only measured numbers.
        $perfModels = collect($modelPerformance['models'] ?? []);
        $perfInUse = $perfModels->firstWhere('is_active', true);
        $perfBase = ($perfInUse['key'] ?? null) === 'base' ? null : $perfModels->firstWhere('key', 'base');
        $perfSeries = collect([
            $perfInUse && $perfInUse['has_data']
                ? ['role' => 'model', 'name' => $perfInUse['display_label'], 'scores' => $perfInUse['scores'],
                    'color_slot' => $perfInUse['color_slot'] ?? null]
                : null,
            $perfBase && $perfBase['has_data']
                ? ['role' => 'base', 'name' => 'TrOCR Base', 'scores' => $perfBase['scores'],
                    'color_slot' => $perfBase['color_slot'] ?? null]
                : null,
        ])->filter()->values();
        // One decimal, as the OCR Workspace writes them; two near the top, so 99.97% is not read as 100.0%.
        $score = fn (?float $value): string => $value === null ? '—'
            : number_format($value, $value > 99 && $value < 100 ? 2 : 1).'%';
        $perfSummary = $perfSeries
            ->map(fn (array $series): string => $series['name']
                .': characters '.$score($series['scores']['character_accuracy'])
                .', words '.$score($series['scores']['word_accuracy'])
                .', exact match '.$score($series['scores']['exact_match']))
            ->implode('; ');

        $chartData = [
            'volume' => [
                'labels' => $trend['labels'],
                'titles' => $trend['titles'],
                'series' => $trend['series'],
            ],
            'quality' => [
                'averageConfidence' => $quality['average_confidence'],
                'correctionRate' => $quality['correction_rate'],
            ],
            'ocrPerformance' => ['series' => $perfSeries->all()],
        ];

        // Saved records edited in Review & Export in the period, and the newest few.
        $corrections = $analytics['corrections'];
        $latestEdits = $analytics['latest_edits'];

        // Recent changes: an icon for the kind of thing that was changed.
        $recentChanges = $analytics['recent_changes'];
        $changeIcon = fn (string $action): string => match (str($action)->before('.')->toString()) {
            'user', 'users' => 'bx-user',
            'template', 'document-type' => 'bx-layout',
            'ocr_model', 'ocr_settings' => 'bx-chip',
            'record' => 'bx-edit',
            'report' => 'bx-file',
            default => 'bx-history',
        };

        // The New document card.
        $scanTypeCount = count($scanTypes);
        $unreadyTypes = collect($scanTypes)->reject(fn (array $type) => $type['ready'])->pluck('label');
        $readyTypeCount = $scanTypeCount - $unreadyTypes->count();
        $lastAdded = $headline['last_submitted_at'];
    @endphp

    {{--
        New document, OCR Quality and OCR Performance on top; the trend
        beside the record totals; processing, then corrections and recent
        changes below.
    --}}

    <section class="row g-4 mb-4" aria-label="CRMS performance summary">
        {{-- Card 1: the whole card opens the New Document page. --}}
            <div class="col-12 col-md-6 col-lg-4 dashboard-reveal" style="--dashboard-reveal: 0">
                <a href="{{ route('documents.create') }}" id="dashboard-new-document"
                   class="card dashboard-panel dashboard-scan h-100 text-reset"
                   aria-labelledby="dashboard-scan-title"
                   aria-describedby="{{ $unreadyTypes->isNotEmpty() ? 'dashboard-scan-note' : 'dashboard-scan-status' }}">
                    <div class="card-header">
                        <span class="dashboard-kpi__mini-icon bg-label-primary">
                            <i class="icon-base bx bx-scan" aria-hidden="true"></i>
                        </span>
                        <h5 id="dashboard-scan-title" class="card-title mb-0">New document</h5>
                        @if ($scanTypeCount === 0)
                            <span id="dashboard-scan-status" class="badge bg-label-warning">No document types</span>
                        @elseif ($readyTypeCount === $scanTypeCount)
                            <span id="dashboard-scan-status" class="badge bg-label-success">
                                {{ $readyTypeCount }} {{ $readyTypeCount === 1 ? 'type' : 'types' }} ready
                            </span>
                        @endif
                        {{-- Some types not ready: the note in the body names them, so no badge repeats it. --}}
                    </div>

                    <div class="card-body">
                        {{-- Paper in, fields marked and checked, record archived. --}}
                        <div class="dashboard-scan__stage" aria-hidden="true">
                            <svg class="dashboard-scan__art" viewBox="0 0 240 120" focusable="false">
                                <defs>
                                    <linearGradient id="dashboard-scan-glow" x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0" class="dashboard-scan__glow-edge" />
                                        <stop offset=".5" class="dashboard-scan__glow-core" />
                                        <stop offset="1" class="dashboard-scan__glow-edge" />
                                    </linearGradient>
                                </defs>

                                <g class="dashboard-scan__step">
                                    <circle cx="34" cy="60" r="15" />
                                    <path d="M34 64V52.5m-4.5 4.5 4.5-4.5 4.5 4.5M27 61.5v3a1.5 1.5 0 0 0 1.5 1.5h11a1.5 1.5 0 0 0 1.5-1.5v-3" />
                                </g>
                                <path class="dashboard-scan__link dashboard-scan__flow-in" d="M53 60h17" />
                                <path class="dashboard-scan__arrow dashboard-scan__flow-in" d="m69 57 3 3-3 3" />

                                <rect class="dashboard-scan__sheet dashboard-scan__sheet--back"
                                      x="94" y="13" width="62" height="96" rx="5" transform="rotate(7 125 61)" />
                                <g class="dashboard-scan__page">
                                    <rect class="dashboard-scan__sheet" x="88" y="10" width="64" height="100" rx="5" />
                                    <rect class="dashboard-scan__ink dashboard-scan__ink--strong" x="96" y="18" width="30" height="4" rx="2" />
                                    <circle class="dashboard-scan__seal" cx="142" cy="20.5" r="5" />
                                    <rect class="dashboard-scan__field" x="94" y="30" width="52" height="15" rx="2.5" />
                                    <path class="dashboard-scan__hand" d="M98 39.5q2.5-5 5 0t5 0 5 0 5 0 5 0 5 0 5 0 5 0" />
                                    <rect class="dashboard-scan__ink" x="96" y="51" width="44" height="2.5" rx="1.25" />
                                    <rect class="dashboard-scan__ink" x="96" y="58" width="32" height="2.5" rx="1.25" />
                                    <rect class="dashboard-scan__field" x="94" y="66" width="52" height="15" rx="2.5" />
                                    <path class="dashboard-scan__hand" d="M98 75.5q2-4.5 4 0t4 0 4 0 4 0 4 0 4 0 4 0 4 0 4 0" />
                                    <rect class="dashboard-scan__ink" x="96" y="88" width="40" height="2.5" rx="1.25" />
                                    <rect class="dashboard-scan__ink" x="96" y="95" width="26" height="2.5" rx="1.25" />
                                </g>
                                <path class="dashboard-scan__corner" d="M80 17V4h13M147 4h13v13M160 103v13h-13M93 116H80v-13" />
                                <g class="dashboard-scan__beam">
                                    <rect x="82" y="-10" width="76" height="20" fill="url(#dashboard-scan-glow)" />
                                    <rect class="dashboard-scan__line" x="82" y="-1" width="76" height="2" rx="1" />
                                </g>
                                <g class="dashboard-scan__check">
                                    <circle cx="152" cy="94" r="8.5" />
                                    <path d="m148.2 94.2 2.6 2.6 5-5.3" />
                                </g>

                                <path class="dashboard-scan__link dashboard-scan__flow-out" d="M168 60h17" />
                                <path class="dashboard-scan__arrow dashboard-scan__flow-out" d="m184 57 3 3-3 3" />
                                <g class="dashboard-scan__step dashboard-scan__step--done">
                                    <circle cx="206" cy="60" r="15" />
                                    <path d="M197 52h18v4.5h-18zm1.5 4.5h15V66a1.5 1.5 0 0 1-1.5 1.5h-12a1.5 1.5 0 0 1-1.5-1.5zm5 4h5" />
                                </g>
                            </svg>
                        </div>

                        {{-- What came in lately: this month's records and the newest one. --}}
                        <dl class="dashboard-scan__stats">
                            <div>
                                <dt>added this month</dt>
                                <dd data-dashboard-count>{{ number_format($headline['month_records']) }}</dd>
                            </div>
                            <div>
                                <dt>last added</dt>
                                <dd>
                                    @if ($lastAdded)
                                        <time datetime="{{ $lastAdded->toIso8601String() }}" title="{{ $lastAdded->format('j M Y, g:i A') }}">{{ $lastAdded->diffForHumans() }}</time>
                                    @else
                                        None yet
                                    @endif
                                </dd>
                            </div>
                        </dl>

                        {{-- The New Document page lists every type; here a type is
                             named only when it cannot be scanned yet. --}}
                        @if ($unreadyTypes->isNotEmpty())
                            <p id="dashboard-scan-note" class="dashboard-scan__note">
                                <i class="icon-base bx bx-error-circle" aria-hidden="true"></i>
                                <span>{{ $unreadyTypes->join(', ', ' and ') }} {{ $unreadyTypes->count() === 1 ? 'has' : 'have' }} no template yet.</span>
                            </p>
                        @endif

                        <span class="btn btn-primary dashboard-scan__action">
                            Start scanning
                            <i class="icon-base bx bx-right-arrow-alt" aria-hidden="true"></i>
                        </span>
                    </div>
                </a>
            </div>

        {{-- Card 2: OCR Quality / Accuracy (Radial Gauge) --}}
        <div class="col-12 col-md-6 col-lg-4 dashboard-reveal" style="--dashboard-reveal: 1">
            <x-dashboard.panel panel="ocr" title="OCR Quality" class="dashboard-panel--quality h-100">
                <x-slot:tools>
                    <x-dashboard.period-filter panel="ocr" label="OCR confidence and corrections"
                                               :scopes="$scopes" :forms="$periodForms" :options="$periodOptions" />
                </x-slot:tools>

                {{-- The gauge carries the headline; two chips hold the rest. --}}
                <div class="dashboard-quality">
                    <div class="dashboard-quality__visual"
                         title="Average OCR confidence across {{ number_format($quality['confidence_fields']) }} scored fields">
                        <div id="dashboard-quality-chart" class="dashboard-chart dashboard-chart--radial" role="img"
                             aria-label="Average OCR confidence {{ $percent($quality['average_confidence']) }}, human correction rate {{ $percent($quality['correction_rate']) }}, {{ number_format($quality['below_threshold']) }} {{ $belowNoun }} below {{ $quality['threshold'] }}%"></div>
                        <div class="dashboard-quality__center" aria-hidden="true">
                            <span>Average confidence</span>
                            <strong data-dashboard-count>{{ $percent($quality['average_confidence']) }}</strong>
                        </div>
                    </div>

                    <div class="dashboard-quality__chips" aria-hidden="true">
                        <span class="dashboard-quality__chip"
                              title="Human correction rate: {{ number_format($quality['corrected_fields']) }} of {{ number_format($quality['comparable_fields']) }} fields edited">
                            <span class="dashboard-quality__dot bg-warning"></span>
                            Corrected <strong>{{ $percent($quality['correction_rate']) }}</strong>
                        </span>
                        <span class="dashboard-quality__chip"
                              title="{{ number_format($quality['below_threshold']) }} {{ $belowNoun }} below the {{ $quality['threshold'] }}% confidence floor">
                            <i class="icon-base bx bx-target-lock text-info"></i>
                            <strong>{{ number_format($quality['below_threshold']) }}</strong> {{ $belowNoun }} below {{ $quality['threshold'] }}%
                        </span>
                    </div>
                    {{-- Confidence is the OCR's own guess, not accuracy: say what was measured. --}}
                    @if ($quality['correction_rate'] !== null)
                        <p class="dashboard-perf__note">
                            Confidence is how sure the OCR was, not its accuracy.
                            {{ $percent(100 - $quality['correction_rate']) }} of fields needed no correction.
                        </p>
                    @endif
                </div>
            </x-dashboard.panel>
        </div>

        {{-- Card 3: OCR Performance Mini Radar (Direct from OCR Workspace - Sneat Radar Template) --}}
        <div class="col-12 col-lg-4 dashboard-reveal" style="--dashboard-reveal: 2">
            <div class="card h-100 dashboard-panel dashboard-panel--performance" id="panel-ocr-performance">
                <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-1 pb-1">
                    <div class="d-flex align-items-center gap-1.5">
                        <span class="dashboard-kpi__mini-icon bg-label-info">
                            <i class="icon-base bx bx-radar" aria-hidden="true"></i>
                        </span>
                        <h5 class="card-title mb-0">OCR Performance</h5>
                    </div>

                    <div class="d-flex align-items-center gap-1">
                        <a href="{{ route('ocr.index') }}" class="btn btn-xs btn-label-primary px-2" title="Manage models in OCR Workspace">
                            <span>Workspace</span>
                            <i class="icon-base bx bx-right-arrow-alt ms-1" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>

                <div class="card-body d-flex flex-column pt-0 pb-2 px-3">
                    @if ($perfSeries->isEmpty())
                        {{-- Nothing measured, so nothing is drawn. --}}
                        <div class="my-auto">
                            <x-empty-state icon="bx-radar" title="No test scores yet"
                                           :message="$perfInUse ? $perfInUse['display_label'].' has no test results yet.' : 'No OCR model is in use yet.'" />
                        </div>
                    @else
                        {{-- ApexCharts radar; the first model's scores sit on the axis labels. --}}
                        <div id="dashboard-ocr-radar-chart" class="dashboard-chart dashboard-chart--radar" role="img"
                             aria-label="OCR test scores. {{ $perfSummary }}."></div>

                        {{-- Legend chips: same style and baseline as the OCR Quality chips.
                             A model in use without scores is named, without a dot. --}}
                        <div class="dashboard-quality__chips">
                            @if ($perfInUse)
                                <span class="dashboard-quality__chip" title="The model in use">
                                    @if ($perfInUse['has_data'])
                                        {{-- The model's own colour, as in the OCR Workspace. --}}
                                        <span class="dashboard-quality__dot" style="background-color: var(--ocr-series-{{ (int) ($perfInUse['color_slot'] ?? 1) }});" aria-hidden="true"></span>
                                    @endif
                                    <strong class="text-truncate">{{ $perfInUse['display_label'] }}</strong>
                                    @unless ($perfInUse['has_data'])
                                        no test scores
                                    @endunless
                                </span>
                            @else
                                <span class="dashboard-quality__chip">No model in use</span>
                            @endif
                            @if ($perfSeries->contains('role', 'base'))
                                <span class="dashboard-quality__chip" title="TrOCR Base">
                                    <span class="dashboard-quality__dot" style="background-color: var(--ocr-series-{{ (int) ($perfBase['color_slot'] ?? 1) }});" aria-hidden="true"></span>
                                    Base
                                </span>
                            @endif
                        </div>
                        @if ($perfInUse && $perfInUse['has_data'])
                            {{-- Where the scores come from, so they are not read as accuracy on real scans (OCR Quality is that). --}}
                            <p class="dashboard-perf__note">
                                Scored on {{ number_format($perfInUse['sample_count']) }} test images ({{ $perfInUse['dataset'] }}), not on your scans.
                            </p>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    </section>

    <div class="row g-4 mb-4">
        <div class="col-12 col-lg-8 dashboard-reveal" style="--dashboard-reveal: 3">
            <x-dashboard.panel panel="trend" title="Digitization Volume & Trend">
                <x-slot:badge>
                    {{-- Compare periods of equal length, and only once the archive
                         covers all of the earlier one; before that any period would
                         look like growth. --}}
                    @if ($headline['comparable'] && $headline['change'] !== null)
                        <span class="dashboard-delta dashboard-delta--{{ $headline['change'] >= 0 ? 'up' : 'down' }}"
                              title="{{ $comparisonNote }}">
                            @if ($headline['change'] >= 0)
                                <i class="icon-base bx bx-trending-up" aria-hidden="true"></i>
                            @else
                                <i class="icon-base bx bx-trending-down" aria-hidden="true"></i>
                            @endif
                            {{ $headline['change'] >= 0 ? '+' : '' }}{{ $percent($headline['change']) }} vs {{ $trendScope['comparison'] }}
                        </span>
                    @elseif ($headline['comparable'] && $headline['period_records'] > 0)
                        <span class="dashboard-delta" title="{{ $comparisonNote }}">
                            None in {{ $trendScope['comparison'] }}
                        </span>
                    @endif
                </x-slot:badge>
                <x-slot:meta>
                    <span class="dashboard-trend-total"><strong data-dashboard-count>{{ number_format($headline['period_records']) }}</strong> {{ $headline['period_records'] === 1 ? 'record' : 'records' }} submitted</span>
                    <span aria-hidden="true">·</span>
                    <span>{{ $trend['range_label'] }}</span>
                </x-slot:meta>
                {{-- The colours are explained by the Total digitized records card
                     beside it, whose types also focus this chart. --}}
                <x-slot:tools>
                    <x-dashboard.period-filter panel="trend" label="digitization volume and trend"
                                               :scopes="$scopes" :forms="$periodForms" :options="$periodOptions" />
                </x-slot:tools>

                <div id="dashboard-volume-chart" class="dashboard-chart dashboard-chart--volume"
                     aria-label="{{ $trend['mode'] === 'day' ? 'Daily' : 'Monthly' }} digitization volume by document type"></div>

                {{-- The table drops down below the bar and floats over what is
                     under the card, so this card and its neighbours keep their size. --}}
                @if ($trend['series'] !== [])
                    <details class="dashboard-chart-data">
                        <summary aria-controls="dashboard-trend-table">
                            <span class="dashboard-chart-data__identity">
                                <i class="icon-base bx bx-data" aria-hidden="true"></i>
                                <span>Chart data</span>
                                <span class="dashboard-chart-data__count">
                                    {{ number_format(count($trend['labels'])) }} {{ str($trend['mode'])->plural(count($trend['labels'])) }}
                                </span>
                            </span>
                            <span class="dashboard-chart-data__action" aria-hidden="true">
                                <span class="dashboard-chart-data__view">View</span>
                                <span class="dashboard-chart-data__hide">Hide</span>
                                <i class="icon-base bx bx-chevron-down dashboard-chart-data__chevron"></i>
                            </span>
                        </summary>
                        <div id="dashboard-trend-table" class="dashboard-chart-data__surface"
                             role="region" tabindex="0"
                             aria-label="{{ $trend['mode'] === 'day' ? 'Daily' : 'Monthly' }} digitization volume table">
                            <table class="table table-sm table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ $trend['mode'] === 'day' ? 'Day' : 'Month' }}</th>
                                        @foreach ($trend['series'] as $series)
                                            <th scope="col" class="text-end">{{ $series['name'] }}</th>
                                        @endforeach
                                        <th scope="col" class="text-end">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($trend['labels'] as $index => $label)
                                        <tr>
                                            <th scope="row">{{ $label }}</th>
                                            @foreach ($trend['series'] as $series)
                                                <td class="text-end">{{ number_format($series['data'][$index]) }}</td>
                                            @endforeach
                                            <td class="text-end fw-medium">{{ number_format($trend['totals'][$index]) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                @if (count($trend['labels']) > 1)
                                    <tfoot>
                                        <tr>
                                            <th scope="row">Total</th>
                                            @foreach ($trend['series'] as $series)
                                                <td class="text-end">{{ number_format(array_sum($series['data'])) }}</td>
                                            @endforeach
                                            <td class="text-end">{{ number_format(array_sum($trend['totals'])) }}</td>
                                        </tr>
                                    </tfoot>
                                @endif
                            </table>
                        </div>
                    </details>
                @endif
            </x-dashboard.panel>
        </div>

        {{-- What CRMS holds now: the archive by document type. Nothing here
             follows a period; the trend beside it shows change over time. --}}
        <div class="col-12 col-lg-4 dashboard-reveal" style="--dashboard-reveal: 4">
            <div id="summary-total" class="dashboard-kpi dashboard-kpi--combined card h-100">
                <div class="card-body">
                    <div class="dashboard-kpi-subcard">
                        <div class="dashboard-kpi__head">
                            <span class="dashboard-kpi__mini-icon bg-label-primary">
                                <i class="icon-base bx bx-folder-open" aria-hidden="true"></i>
                            </span>
                            <span class="dashboard-kpi__label">Total digitized records</span>
                            <a href="{{ route('records.index') }}" class="btn btn-xs btn-label-primary px-2" title="Open the saved records">
                                <span>View records</span>
                                <i class="icon-base bx bx-right-arrow-alt ms-1" aria-hidden="true"></i>
                            </a>
                        </div>

                        <div class="dashboard-kpi__group">
                            <span class="dashboard-kpi__number">
                                <strong class="dashboard-kpi__value" data-dashboard-count>{{ number_format($headline['records']) }}</strong>
                                <span>all time</span>
                            </span>

                            @if ($archiveTypes->isNotEmpty())
                                {{-- One bar split by document type, then each type with its count and share. --}}
                                <div class="dashboard-archive__bar" aria-hidden="true">
                                    @foreach ($archiveTypes as $type)
                                        <span style="flex-grow: {{ $type['total'] }}; --dashboard-type-color: {{ $type['color'] }}"
                                              title="{{ $type['name'] }}: {{ number_format($type['total']) }}"></span>
                                    @endforeach
                                </div>
                                {{-- Also the trend chart's key: selecting a type shows only its
                                     line there; selecting it again shows them all. --}}
                                <ul class="dashboard-archive__types" aria-label="Records by document type. Select a type to show only it on the trend chart.">
                                    @foreach ($archiveTypes as $type)
                                        <li>
                                            <button type="button" class="dashboard-archive__type" data-custom-control
                                                    aria-pressed="false"
                                                    data-dashboard-series-name="{{ $type['name'] }}"
                                                    title="Show only {{ $type['name'] }} on the trend chart">
                                                <span class="dashboard-legend__dot" style="--dashboard-type-color: {{ $type['color'] }}" aria-hidden="true"></span>
                                                <span class="dashboard-archive__name">{{ $type['name'] }}</span>
                                                <strong>{{ number_format($type['total']) }}</strong>
                                                <span class="dashboard-archive__share">{{ $percent($archiveShare($type['total'])) }}</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                                <p class="dashboard-archive__hint">Select a type to show only it on the trend chart.</p>
                            @else
                                <p class="dashboard-kpi__meta">Nothing has been archived yet.</p>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{--
        Processing: how the page job ended and how long it took. It follows
        its own period.
    --}}
    @php
        $processing = $analytics['processing'];
        $processingScope = $scopes['processing'];
        $processingTotal = $processing['completed'] + $processing['failed'] + $processing['cancelled'];
        // 24 s, or 1 min 05 s: a scan takes seconds to minutes.
        $duration = fn (?int $ms): string => $ms === null
            ? '—'
            : ($ms < 60_000 ? number_format($ms / 1000, $ms < 10_000 ? 1 : 0).' s'
                : intdiv($ms, 60_000).' min '.str_pad((string) intdiv($ms % 60_000, 1000), 2, '0', STR_PAD_LEFT).' s');
    @endphp
    <div class="row g-4 mb-4">
        <div class="col-12 dashboard-reveal" style="--dashboard-reveal: 4">
            <x-dashboard.panel panel="processing" title="Processing">
                <x-slot:meta>Detect and Scan runs · {{ $processingScope['short_label'] }}</x-slot:meta>
                <x-slot:tools>
                    <x-dashboard.period-filter panel="processing" label="processing"
                                               :scopes="$scopes" :forms="$periodForms" :options="$periodOptions" />
                </x-slot:tools>

                <dl class="dashboard-processing__stats" aria-label="Processing in {{ $processingScope['short_label'] }}">
                    <div title="Detect or Scan runs that finished">
                        <dt>Finished</dt>
                        <dd>{{ number_format($processing['completed']) }}</dd>
                    </div>
                    <div title="Runs that stopped with an error">
                        <dt>Failed</dt>
                        <dd @class(['text-danger' => $processing['failed'] > 0])>{{ number_format($processing['failed']) }}</dd>
                    </div>
                    <div title="Runs cancelled">
                        <dt>Cancelled</dt>
                        <dd>{{ number_format($processing['cancelled']) }}</dd>
                    </div>
                    <div title="Average time of a finished Detect, over {{ number_format($processing['detect']['runs']) }} runs">
                        <dt>Average Detect</dt>
                        <dd>{{ $duration($processing['detect']['average_ms']) }}</dd>
                    </div>
                    <div title="Average time of a finished Scan with OCR, over {{ number_format($processing['scan']['runs']) }} runs. A Scan after Detect only reads, so it is quicker.">
                        <dt>Average Scan</dt>
                        <dd>{{ $duration($processing['scan']['average_ms']) }}</dd>
                    </div>
                    <div title="Time TrOCR takes to read one line, measured on {{ number_format($processing['reading']['lines']) }} lines from real scans, with every model used in the period. The OCR Workspace gives each model's own.">
                        <dt>Reading speed, all models</dt>
                        <dd>{{ $processing['reading']['ms_per_line'] === null ? '—' : number_format($processing['reading']['ms_per_line']).' ms / line' }}</dd>
                    </div>
                </dl>
                @if ($processingTotal === 0)
                    <p class="text-muted small mt-2 mb-0">No Detect or Scan has run in this period.</p>
                @else
                    <p class="dashboard-processing__note">
                        A Scan after Detect only reads the lines Detect already found, so the average Scan can be shorter than Detect.
                    </p>
                @endif
            </x-dashboard.panel>
        </div>
    </div>

    {{--
        The bottom row: edits to saved records, and what changed lately. The first
        follows a period; the second is simply the newest entries.
    --}}
    <div class="row g-4">
        <div class="col-12 col-lg-6 dashboard-reveal" style="--dashboard-reveal: 5">
            <x-dashboard.panel panel="requests" title="Edits after saving">
                <x-slot:meta>Review &amp; Export · {{ $requestsScope['short_label'] }}</x-slot:meta>
                <x-slot:tools>
                    <a href="{{ route('audit.index', ['action' => 'record.edited']) }}" class="btn btn-xs btn-label-primary px-2"
                       title="Every edit, with its old and new values, in the audit log">
                        <span>All edits</span>
                        <i class="icon-base bx bx-right-arrow-alt ms-1" aria-hidden="true"></i>
                    </a>
                    <x-dashboard.period-filter panel="requests" label="edits after saving"
                                               :scopes="$scopes" :forms="$periodForms" :options="$periodOptions" />
                </x-slot:tools>

                {{-- The counts in one sentence, then the newest edits. --}}
                <p class="dashboard-edits__summary">
                    <strong data-dashboard-count>{{ number_format($corrections['corrections']) }}</strong>
                    {{ $corrections['corrections'] === 1 ? 'edit' : 'edits' }} saved
                    @if ($corrections['corrections'] > 0)
                        <span>
                            · {{ number_format($corrections['fields']) }} {{ $corrections['fields'] === 1 ? 'field' : 'fields' }}
                            on {{ number_format($corrections['records']) }} {{ $corrections['records'] === 1 ? 'record' : 'records' }}
                        </span>
                    @endif
                </p>

                @if ($latestEdits->isNotEmpty())
                    <ol class="dashboard-changes dashboard-edits__list" aria-label="Newest edits after saving">
                        @foreach ($latestEdits as $edit)
                            <li class="dashboard-changes__item">
                                <span class="dashboard-changes__icon" aria-hidden="true">
                                    <i class="icon-base bx bx-edit"></i>
                                </span>
                                <span class="dashboard-changes__text">
                                    @if ($edit->auditable_id)
                                        <a href="{{ route('records.show', $edit->auditable_id) }}" class="dashboard-changes__what">{{ $edit->description }}</a>
                                    @else
                                        <span class="dashboard-changes__what">{{ $edit->description }}</span>
                                    @endif
                                    <small>
                                        <time datetime="{{ $edit->created_at->toIso8601String() }}"
                                              title="{{ \App\Support\LocalTime::format($edit->created_at, 'j M Y, g:i A') }}">{{ $edit->created_at->diffForHumans() }}</time>
                                    </small>
                                </span>
                            </li>
                        @endforeach
                    </ol>
                @else
                    <x-empty-state icon="bx-check-circle" title="No edits in this period"
                                   message="Saved records changed in Review & Export will appear here." />
                @endif
            </x-dashboard.panel>
        </div>

        <div class="col-12 col-lg-6 dashboard-reveal" style="--dashboard-reveal: 6">
            <x-dashboard.panel panel="changes" title="Recent changes">
                <x-slot:meta>Templates, OCR models and records</x-slot:meta>
                <x-slot:tools>
                    <a href="{{ route('audit.index') }}" class="btn btn-xs btn-label-primary px-2" title="Open the full audit log">
                        <span>Audit log</span>
                        <i class="icon-base bx bx-right-arrow-alt ms-1" aria-hidden="true"></i>
                    </a>
                </x-slot:tools>

                @if ($recentChanges->isNotEmpty())
                    <ol class="dashboard-changes">
                        @foreach ($recentChanges as $entry)
                            <li class="dashboard-changes__item">
                                <span class="dashboard-changes__icon" aria-hidden="true">
                                    <i class="icon-base bx {{ $changeIcon($entry->action) }}"></i>
                                </span>
                                <span class="dashboard-changes__text">
                                    <span class="dashboard-changes__what">{{ $entry->description ?? str($entry->action)->replace(['.', '_', '-'], ' ')->ucfirst() }}</span>
                                    {{-- No account name: CRMS has one account, so it would be the same on every row. --}}
                                    <small>
                                        <time datetime="{{ $entry->created_at->toIso8601String() }}"
                                              title="{{ \App\Support\LocalTime::format($entry->created_at, 'j M Y, g:i A') }}">{{ $entry->created_at->diffForHumans() }}</time>
                                    </small>
                                </span>
                            </li>
                        @endforeach
                    </ol>
                @else
                    <x-empty-state icon="bx-history" title="No changes yet"
                                   message="Changes to templates, models and records will appear here." />
                @endif
            </x-dashboard.panel>
        </div>
    </div>

    <p class="visually-hidden" aria-live="polite" data-dashboard-status></p>

    <script id="dashboard-chart-data" type="application/json">@json($chartData)</script>
@endsection

@push('scripts')
    @vite('resources/js/dashboard-analytics.js')
@endpush

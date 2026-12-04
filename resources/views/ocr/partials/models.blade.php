{{--
    Model inventory: fleet management panel.

    Everything done with models lives here: activate one (the model scans
    use, always through the confirmation dialog in ocr.partials.modals),
    add one, rescan ml/models/, and click any model row to inspect its benchmark.
--}}
@php
    $models = $overview['models'];
    $selectable = $models->filter(
        fn (array $model) => $model['on_disk'] && $model['disk_deleted_at'] === null
    );
    // A fresh install has models on disk but none activated, so nothing can be scanned.
    $needsActivation = $activeModel === null && $selectable->isNotEmpty();
    $selectedKey = $modelPerformance['selected'] ?? ($activeModel?->key ?? null);
    // Each model's scores, and its colour slot, the same one the charts use (OcrModelPerformance).
    $profiles = collect($modelPerformance['models'] ?? [])->keyBy('key');
    $colorSlots = $profiles->pluck('color_slot', 'key');
@endphp

<section class="card ocr-models-card h-100" aria-labelledby="installed-models-title">
    <div class="card-header border-bottom">
        <div class="d-flex align-items-center justify-content-between gap-3">
            <div class="d-flex align-items-center gap-3 min-w-0">
                <span class="ocr-section-icon bg-label-primary" aria-hidden="true">
                    <i class="icon-base bx bx-brain"></i>
                </span>
                <div class="min-w-0">
                    <h3 class="h5 card-title mb-0" id="installed-models-title">Models</h3>
                </div>
            </div>

            <div class="flex-shrink-0">
                @include('ocr.partials.engine')
            </div>
        </div>

        <div class="ocr-models-toolbar">
            <button type="button"
                    class="btn btn-sm btn-primary"
                    data-bs-toggle="modal"
                    data-bs-target="#addModelModal"
                    {{ ! $engine['reachable'] ? 'disabled' : '' }}
                    title="{{ $engine['reachable'] ? 'Install a model' : 'The OCR service must be online.' }}">
                <i class="icon-base bx bx-plus icon-sm me-1" aria-hidden="true"></i>Add model
            </button>

            <form method="POST" action="{{ route('ocr.rescan') }}" id="ocr-rescan-form" class="d-inline">
                @csrf
                <button type="submit"
                        class="btn btn-sm btn-outline-secondary"
                        id="ocr-rescan-btn"
                        {{ ! $engine['reachable'] ? 'disabled' : '' }}
                        title="{{ $engine['reachable'] ? 'Re-read ml/models/ and reconcile the registry.' : 'The OCR service must be online before models can be rescanned.' }}">
                    <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>
                    <i class="icon-base bx bx-refresh icon-sm me-1" aria-hidden="true"></i>
                    <span>Rescan models</span>
                </button>
            </form>
        </div>

        <p class="ocr-models-hint">
            <i class="icon-base bx bx-info-circle icon-xs me-1" aria-hidden="true"></i>
            Click a model to see its scores on the left.
        </p>

        @if ($needsActivation)
            <div class="alert alert-warning d-flex align-items-start gap-2 py-2 px-3 small mb-0 mt-3" role="status">
                <i class="icon-base bx bx-error icon-sm flex-shrink-0 mt-1" aria-hidden="true"></i>
                <span>No model is active yet. Activate one to scan handwriting.</span>
            </div>
        @endif
    </div>

    <div class="ocr-models-scroll flex-grow-1">
        @if ($models->isEmpty())
            <div class="card-body">
                <div class="ocr-empty-state">
                    <span class="ocr-empty-icon" aria-hidden="true">
                        <i class="icon-base bx bx-brain"></i>
                    </span>
                    <h4 class="h6 mb-1">No models available</h4>
                    <p class="text-muted small mb-0">
                        Add a model, or copy its folder into <span class="font-monospace">ml/models/</span>
                        and rescan.
                    </p>
                </div>
            </div>
        @else
            <div class="ocr-model-list" role="list">
                @foreach ($models as $model)
                    @php
                        $showKey = strcasecmp((string) $model['label'], (string) $model['key']) !== 0;
                        $canManage = $engine['reachable']
                            && $model['on_disk']
                            && $model['has_files']
                            && ! $model['is_active']
                            && $model['disk_deleted_at'] === null;

                        if (! $engine['reachable']) {
                            $blockedReason = 'The OCR service is offline.';
                        } elseif ($model['disk_deleted_at']) {
                            $blockedReason = 'This model was deleted from disk.';
                        } elseif (! $model['on_disk']) {
                            $blockedReason = 'The model folder is missing from disk.';
                        } elseif (! $model['has_files']) {
                            $blockedReason = 'No local copy: this model is read online, so there is nothing to delete.';
                        } else {
                            $blockedReason = '';
                        }

                        // A badge for every state that cannot be activated. A model
                        // that is usable and not active gets the Activate button
                        // instead. Missing is checked before Active on purpose: an
                        // active model whose folder is gone must not look healthy.
                        $stateLabel = null;
                        if ($model['disk_deleted_at']) {
                            $stateLabel = 'Deleted';
                            $stateColor = 'danger';
                            $stateIcon = 'bx-trash';
                        } elseif (! $model['on_disk']) {
                            $stateLabel = $engine['reachable'] ? 'Missing' : 'Unknown';
                            $stateColor = 'warning';
                            $stateIcon = 'bx-error';
                        } elseif ($model['is_active']) {
                            $stateLabel = 'Active';
                            $stateColor = 'success';
                            $stateIcon = 'bx-check-circle';
                        }

                        $profile = $profiles->get($model['key']);
                        $score = ($profile['has_data'] ?? false) ? $profile['scores']['character_accuracy'] : null;
                        // As the cards write it: two decimals near either end, so 99.97% is not "100.0%".
                        $scoreDecimals = ($score > 99 && $score < 100) || ($score > 0 && $score < 1) ? 2 : 1;
                    @endphp

                    <article class="ocr-model-row {{ $model['is_active'] ? 'is-active' : '' }} {{ $model['key'] === $selectedKey ? 'is-inspected' : '' }}"
                             role="button"
                             tabindex="0"
                             data-model-key="{{ $model['key'] }}"
                             title="Click to inspect this model's benchmark performance">
                        <div class="ocr-model-main">
                            @if ($model['registered'] && $model['disk_deleted_at'] === null)
                                {{-- The model's colour; click it to choose another (any model, active ones too). --}}
                                <button type="button"
                                        class="btn btn-link p-0 ocr-model-icon"
                                        @if ($colorSlots->get($model['key']))
                                            style="--ocr-model-color: var(--ocr-series-{{ (int) $colorSlots->get($model['key']) }})"
                                        @endif
                                        data-bs-toggle="modal"
                                        data-bs-target="#colorModal"
                                        data-key="{{ $model['key'] }}"
                                        data-label="{{ $model['label'] }}"
                                        aria-label="Change the colour of {{ $model['label'] }}"
                                        title="Change colour">
                                    <i class="icon-base bx bx-brain" aria-hidden="true"></i>
                                </button>
                            @else
                                <span class="ocr-model-icon"
                                      @if ($colorSlots->get($model['key']))
                                          style="--ocr-model-color: var(--ocr-series-{{ (int) $colorSlots->get($model['key']) }})"
                                      @endif
                                      aria-hidden="true">
                                    <i class="icon-base bx bx-brain"></i>
                                </span>
                            @endif

                            <div class="min-w-0">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <h4 class="ocr-model-name mb-0">{{ $model['label'] }}</h4>
                                    @if ($model['is_base'])
                                        <span class="badge bg-label-secondary">Base</span>
                                    @endif
                                </div>

                                @if ($showKey)
                                    <div class="ocr-model-key">{{ $model['key'] }}</div>
                                @endif

                                <div class="ocr-model-meta">
                                    @if ($model['is_base'])
                                        <span>Built-in model</span>
                                    @elseif ($model['registered_at'])
                                        {{-- One text run, so it wraps by words and never strands a separator. --}}
                                        <span>Added {{ $model['registered_at']->diffForHumans() }}</span>
                                    @else
                                        <span>Discovered on disk</span>
                                    @endif
                                </div>

                                {{-- Score and test set together: a score alone invites an unfair comparison. --}}
                                <div class="ocr-model-score">
                                    @if ($score !== null)
                                        <strong>{{ number_format($score, $scoreDecimals) }}% characters</strong>
                                        · {{ $profile['dataset'] }} ({{ number_format($profile['sample_count']) }})
                                    @else
                                        No test scores
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="ocr-model-controls d-flex align-items-center gap-2">
                            @if ($stateLabel)
                                <span class="badge bg-label-{{ $stateColor }} ocr-model-state">
                                    <i class="icon-base bx {{ $stateIcon }} icon-xs me-1" aria-hidden="true"></i>{{ $stateLabel }}
                                </span>
                            @else
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary ocr-model-state"
                                        data-bs-toggle="modal"
                                        data-bs-target="#activateModal"
                                        data-key="{{ $model['key'] }}"
                                        data-label="{{ $model['label'] }}"
                                        aria-label="Activate {{ $model['label'] }}"
                                        {{ ! $engine['reachable'] ? 'disabled' : '' }}
                                        title="{{ $engine['reachable'] ? 'Use this model for scanning' : 'The OCR service must be online.' }}">
                                    Activate
                                </button>
                            @endif

                            @if ($canManage)
                                {{-- Fixed positioning lets the menu overflow the short, scrolling list. --}}
                                <div class="dropdown">
                                    <button type="button"
                                            class="btn p-0 dropdown-toggle hide-arrow"
                                            data-bs-toggle="dropdown"
                                            data-bs-popper-config='{"strategy":"fixed"}'
                                            aria-expanded="false"
                                            aria-label="Manage {{ $model['label'] }}">
                                        <i class="icon-base bx bx-dots-vertical-rounded"></i>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-end ocr-model-menu">
                                        <div class="px-3 py-2 border-bottom">
                                            <div class="fw-medium text-truncate">{{ $model['label'] }}</div>
                                            @if ($showKey)
                                                <div class="text-muted small font-monospace text-truncate">{{ $model['key'] }}</div>
                                            @endif
                                        </div>

                                        @if ($model['registered'])
                                            <button type="button"
                                                    class="dropdown-item"
                                                    data-key="{{ $model['key'] }}"
                                                    data-label="{{ $model['label'] }}"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#colorModal">
                                                <i class="icon-base bx bx-palette icon-sm me-2"></i>Change colour
                                            </button>
                                        @endif
                                        @unless ($model['is_base'])
                                            {{-- The base model's key is how CRMS recognises it, so it cannot be renamed. --}}
                                            <button type="button"
                                                    class="dropdown-item model-rename-trigger"
                                                    data-key="{{ $model['key'] }}"
                                                    data-label="{{ $model['label'] }}"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#renameModal">
                                                <i class="icon-base bx bx-rename icon-sm me-2"></i>Rename
                                            </button>
                                            <div class="dropdown-divider"></div>
                                        @endunless
                                        <button type="button"
                                                class="dropdown-item text-danger model-delete-trigger"
                                                data-key="{{ $model['key'] }}"
                                                data-label="{{ $model['label'] }}"
                                                data-bs-toggle="modal"
                                                data-bs-target="#deleteModal">
                                            <i class="icon-base bx bx-trash icon-sm me-2"></i>Delete
                                        </button>
                                    </div>
                                </div>
                            @elseif ($model['is_active'])
                                {{-- No lock: the Active badge says enough. Keeps the badge in line with the buttons. --}}
                                <span class="ocr-model-spacer" aria-hidden="true"></span>
                            @else
                                <span class="ocr-model-lock text-muted"
                                      tabindex="0"
                                      role="img"
                                      aria-label="Locked: {{ $blockedReason }}"
                                      data-bs-toggle="tooltip"
                                      data-bs-placement="top"
                                      title="{{ $blockedReason }}">
                                    <i class="icon-base bx bx-lock-alt icon-xs"></i>
                                </span>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </div>
</section>

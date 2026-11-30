@extends('layouts.app')

@section('title', $recordHeading)
@section('body-class', 'record-detail-focused')

@section('workspace-navbar')
<nav class="layout-navbar container-xxl navbar-detached navbar document-workspace-topbar record-detail-topbar"
    id="layout-navbar" aria-label="Completed document workflow">
    <div class="document-workspace-topbar__context">
        <strong>{{ $recordHeading }}</strong>
        {{-- Where the scan came from: "Page 3 of 12 · BIRTHS-1995.pdf". --}}
        @php($recordContext = implode(' · ', array_filter([$record->typeLabel(), 'Record #' . $record->getKey(), filled($record->book_no) ? 'Book ' . $record->book_no : null, filled($record->page_no) ? 'Page ' . $record->page_no : null, $record->sourceLabel()])))
        <small title="{{ $recordContext }}">{{ $recordContext }}</small>
    </div>

    <div class="record-detail-topbar__actions">
        <a href="{{ route('records.review', $record) }}" class="btn btn-sm btn-primary"
            title="Edit this record's values as a table, then save">
            <i class="icon-base bx bx-edit icon-sm me-1" aria-hidden="true"></i> Edit in Check &amp; Save
        </a>
        <a href="{{ route('records.index') }}" class="btn btn-sm btn-outline-secondary">Back to saved records</a>
    </div>
</nav>
@endsection

@section('content')
<main class="record-detail" data-record-detail>
    <section class="record-summary-strip" aria-label="Record summary">
        @if ($personCount > 0)
            <div class="record-summary-item">
                <span>People</span>
                <strong>{{ $personCount }}</strong>
                <small>Grouped registry entries</small>
            </div>
        @endif
        <div class="record-summary-item">
            <span>Verified fields</span>
            <strong>{{ $record->fields->count() }}</strong>
            <small>Human-confirmed values</small>
        </div>
        <div class="record-summary-item">
            <span>OCR adjustments</span>
            <strong>{{ $ocrAdjustedCount }}</strong>
            <small>Changed during verification</small>
        </div>
        <div class="record-summary-item">
            <span>Edited after saving</span>
            <strong>{{ $postSubmissionChangeCount }}</strong>
            <small>Fields changed in Check &amp; Save</small>
        </div>
    </section>

        <section>
            <x-card class="record-values-card" bodyClass="p-0" title="Verified data">
                <x-slot:actions>
                    {{-- Find a person (name, entry number or any value), and open or close them all. --}}
                    @if ($personCount > 1)
                        <div class="record-group-tools">
                            <input type="search" class="form-control form-control-sm record-group-filter" data-group-filter
                                placeholder="Find a person or value" aria-label="Find a person or value in this record">
                            <button type="button" class="btn btn-sm btn-text-secondary" data-groups-toggle
                                aria-pressed="false" title="Open or close every person">
                                <i class="icon-base bx bx-chevron-down icon-sm me-1" aria-hidden="true"></i><span>Open
                                    all</span>
                            </button>
                        </div>
                    @endif
                </x-slot:actions>

                <div class="record-group-list">
                    @forelse ($fieldGroups as $group)
                    <details class="record-field-group" data-group-id="{{ $group['id'] }}" @if (($firstPersonGroupId && $group['id'] === $firstPersonGroupId) || (!$firstPersonGroupId && $loop->first)) open @endif>
                        <summary class="record-field-group__summary">
                            <span class="record-field-group__number">
                                {{ $group['kind'] === 'person' ? str($group['label'])->after('Person ') : 'i' }}
                            </span>
                            <span class="record-field-group__copy">
                                <strong>{{ $group['label'] }}</strong>
                                {{-- The number of values is on the right of the header: not said twice. --}}
                                @php($who = $group['kind'] === 'person'
                                    ? implode(' · ', array_filter([$group['entry'] ?? null, ($group['identity'] ?? null) !== ($group['entry'] ?? null) ? ($group['identity'] ?? null) : null]))
                                    : '')
                                @if ($who !== '')
                                    <small>{{ $who }}</small>
                                @endif
                            </span>
                            {{-- Every saved value is verified, so that is not repeated; what differs is. --}}
                            @php($editedHere = $group['fields']->filter(fn($field) => $fieldChanges->has($field->getKey()))->count())
                            <span class="record-field-group__meta">
                                @if ($group['corrected_count'] > 0)
                                    <span class="badge bg-label-info"
                                        title="Values changed from what the OCR read, during Verify">{{ $group['corrected_count'] }}
                                        corrected</span>
                                @endif
                                @if ($editedHere > 0)
                                    <span class="badge bg-label-warning"
                                        title="Values changed in Check &amp; Save after saving">{{ $editedHere }}
                                        edited</span>
                                @endif
                                <span class="record-field-group__count">{{ $group['field_count'] }}
                                    {{ $group['field_count'] === 1 ? 'value' : 'values' }}</span>
                            </span>
                            <i class="icon-base bx bx-chevron-down" aria-hidden="true"></i>
                        </summary>

                        <div class="record-field-group__body">
                            {{-- Dates read as YYYY-MM-DD, as in the register table; the saved transcription is unchanged. --}}
                            @php($shownDates = \App\Support\RegistryFields::shownDates($group['fields']))
                            @foreach ($group['fields'] as $field)
                            @php($lastEdit = $fieldChanges->get($field->getKey()))
                            <div class="record-field-row">
                                {{-- The person's row is in its header: "Column 2 · row 1" shows as "Column 2".
                                "Required" is a layout setting; every value here was saved, so it is left out. --}}
                                <div class="record-field-row__label">
                                    <span
                                        title="{{ $field->name }}">{{ preg_replace('/ · row \d+/u', '', (string) $field->name) }}</span>
                                </div>

                                <div class="record-field-row__verified">
                                    <strong>{{ $shownDates[$field->getKey()] ?? (filled($field->verified_value) ? $field->verified_value : 'Not recorded') }}</strong>
                                    @if ($lastEdit)
                                        <span class="record-field-row__change-note">
                                            Edited {{ $lastEdit->created_at->diffForHumans() }}
                                        </span>
                                    @endif
                                </div>

                            </div>
                            @endforeach
                        </div>
                    </details>
                    @empty
                    <div class="p-4 text-muted">No verified fields were stored for this record.</div>
                    @endforelse
                    <div class="p-4 text-muted d-none" data-group-filter-empty>No person or value matches.</div>
                </div>

                {{-- "Confirmed during verification" is the Verified data title and card above: not said again. --}}
                @if ($record->isLocked())
                <div class="record-values-card__footnote">
                    <i class="icon-base bx bx-lock-alt icon-xs me-1" aria-hidden="true"></i>Values change only in
                    Check &amp; Save, which keeps each old and new value in the audit log.
                </div>
                @endif
            </x-card>

            @if ($edits->isNotEmpty())
            <details class="card record-history-card mt-4">
                <summary class="card-header record-disclosure-summary">
                    <span>
                        <strong>Edit history</strong>
                        <small>{{ $edits->count() }} {{ $edits->count() === 1 ? 'save' : 'saves' }} in Check &amp;
                            Save</small>
                    </span>
                    <i class="icon-base bx bx-chevron-down" aria-hidden="true"></i>
                </summary>
                <div class="card-body">
                    @foreach ($edits as $edit)
                    @php($changed = $edit->new_values['fields'] ?? [])
                    <div class="record-history-entry {{ !$loop->last ? 'border-bottom' : '' }}">
                        <div>
                            <span class="fw-medium">{{ count($changed) }}
                                {{ count($changed) === 1 ? 'value' : 'values' }} changed</span>
                            <small>{{ $edit->actor_name }} · {{ $edit->created_at->diffForHumans() }}</small>
                            <p>
                                @foreach (array_slice($changed, 0, 4, true) as $change)
                                    {{ $change['name'] ?? 'Field' }}:
                                    <strong>{{ $change['value'] ?? '' }}</strong>@if (!$loop->last) · @endif
                                @endforeach
                                @if (count($changed) > 4) · and {{ count($changed) - 4 }} more @endif
                            </p>
                        </div>
                            <a href="{{ route('audit.index', ['action' => 'record.edited', 'q' => '#' . $record->getKey()]) }}"
                                class="small">Audit log</a>
                    </div>
                    @endforeach
                </div>
            </details>
            @endif
        </section>
</main>
@endsection

@push('scripts')
    @vite('resources/js/record-detail.js')
@endpush
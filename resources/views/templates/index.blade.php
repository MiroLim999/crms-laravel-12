@extends('layouts.app')

@section('title', 'Template Builder')

@section('content')
    <x-page-header title="Template Builder"
                   subtitle="Design and publish the field layouts used when you scan a document.">
        <div class="dropdown">
            <button class="btn btn-primary dropdown-toggle" type="button"
                    data-bs-toggle="dropdown" aria-expanded="false">
                <i class="icon-base bx bx-plus icon-sm me-1" aria-hidden="true"></i>
                New layout
            </button>
            <div class="dropdown-menu dropdown-menu-end">
                @foreach ($documentTypes->reject->isArchived() as $type)
                    <a class="dropdown-item" href="{{ route('templates.create', ['type' => $type->value]) }}">
                        <i class="icon-base bx {{ $type->icon() }} icon-sm me-2" aria-hidden="true"></i>
                        {{ $type->label() }}
                    </a>
                @endforeach
                <div class="dropdown-divider"></div>
                <button class="dropdown-item" type="button" data-bs-toggle="modal"
                        data-bs-target="#newDocumentTypeModal">
                    <i class="icon-base bx bx-folder icon-sm me-2" aria-hidden="true"></i>
                    New document type&hellip;
                </button>
            </div>
        </div>
    </x-page-header>

    <div class="row g-4">
        {{-- Archived document types stay out of sight; the toggle under the list opens them. --}}
        @foreach ($documentTypes as $type)
            @php
                $group = $templates[$type->getKey()] ?? collect();
                $published = $group->firstWhere('is_active', true);
                $draftCount = $group->where('is_active', false)->count();
                $deleted = $archivedTemplates[$type->getKey()] ?? collect();
                $expanded = request('open') === $type->key || (! request()->filled('open') && $loop->first);
                $collapseId = 'template-layouts-' . $type->getKey();
            @endphp

            <div class="col-12 {{ $type->isArchived() ? 'template-archived-type' : '' }}"
                 @if ($type->isArchived()) data-archived-type hidden @endif>
                <section class="card template-library-card" aria-labelledby="template-type-{{ $type->getKey() }}">
                    <header class="template-library-card__header">
                        <div class="template-library-card__identity">
                            <span class="template-library-card__icon" aria-hidden="true">
                                <i class="icon-base bx {{ $type->icon() }} icon-md"></i>
                            </span>
                            <div>
                                <h2 class="h5 mb-1" id="template-type-{{ $type->getKey() }}">
                                    {{ $type->label() }}
                                    @if ($type->isArchived())
                                        <span class="badge bg-label-secondary ms-1 align-middle">Archived</span>
                                    @endif
                                </h2>
                                @if ($type->isArchived())
                                    <p class="mb-0 text-muted small">Hidden. Records and layouts are kept.</p>
                                @elseif ($published)
                                    <p class="mb-0 text-muted small">
                                        Used for scanning: <strong class="text-body">{{ $published->name }}</strong>.
                                    </p>
                                @else
                                    <p class="mb-0 text-danger small">No layout is published. This type cannot be scanned yet.</p>
                                @endif
                            </div>
                        </div>

                        <div class="template-library-card__summary">
                            <span><strong>{{ $group->count() }}</strong> {{ Str::plural('layout', $group->count()) }}</span>
                            <span><strong>{{ $draftCount }}</strong> {{ Str::plural('draft', $draftCount) }}</span>
                            @unless ($type->isArchived())
                                <a href="{{ route('templates.create', ['type' => $type->value]) }}"
                                   class="btn btn-sm btn-primary">
                                    <i class="icon-base bx bx-plus icon-sm me-1" aria-hidden="true"></i>
                                    Add layout
                                </a>
                            @endunless
                            <div class="dropdown template-library-manage">
                                <button type="button" class="btn btn-sm btn-secondary"
                                        data-bs-toggle="dropdown" aria-expanded="false"
                                        aria-label="Manage {{ $type->label() }}">
                                    <i class="icon-base bx bx-dots-vertical-rounded icon-sm" aria-hidden="true"></i>
                                    Manage
                                </button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <button type="button" class="dropdown-item"
                                            data-bs-toggle="modal"
                                            data-bs-target="#renameDocumentType{{ $type->getKey() }}">
                                        <i class="icon-base bx bx-edit-alt icon-sm me-2" aria-hidden="true"></i>
                                        Rename
                                    </button>
                                    {{-- Layouts deleted while records were read with them: kept, and restorable here. --}}
                                    <button type="button" class="dropdown-item d-flex align-items-center"
                                            data-bs-toggle="modal"
                                            data-bs-target="#deletedLayouts{{ $type->getKey() }}"
                                            @disabled($deleted->isEmpty())>
                                        <i class="icon-base bx bx-history icon-sm me-2" aria-hidden="true"></i>
                                        Deleted layouts
                                        <span class="badge bg-label-secondary ms-4">{{ $deleted->count() }}</span>
                                    </button>
                                    <form method="POST"
                                          action="{{ route($type->isArchived() ? 'templates.document-types.restore' : 'templates.document-types.archive', $type) }}">
                                        @csrf
                                        <button type="submit" class="dropdown-item">
                                            <i class="icon-base bx {{ $type->isArchived() ? 'bx-undo' : 'bx-archive' }} icon-sm me-2" aria-hidden="true"></i>
                                            {{ $type->isArchived() ? 'Restore' : 'Archive (hide it)' }}
                                        </button>
                                    </form>
                                    @unless ($type->is_system)
                                        <div class="dropdown-divider"></div>
                                        <button type="button" class="dropdown-item text-danger"
                                                data-bs-toggle="modal"
                                                data-bs-target="#deleteDocumentType{{ $type->getKey() }}">
                                            <i class="icon-base bx bx-trash icon-sm me-2" aria-hidden="true"></i>
                                            Delete document type
                                        </button>
                                    @endunless
                                </div>
                            </div>
                            <button type="button"
                                    class="btn btn-sm btn-outline-secondary template-library-toggle {{ $expanded ? 'active' : '' }}"
                                    data-template-layout-toggle data-target="{{ $collapseId }}"
                                    data-storage-key="template-layouts:{{ $type->key }}"
                                    aria-expanded="{{ $expanded ? 'true' : 'false' }}"
                                    aria-controls="{{ $collapseId }}"
                                    title="{{ $expanded ? 'Hide' : 'Show' }} {{ $group->count() }} {{ Str::plural('layout', $group->count()) }}">
                                <i class="icon-base bx bx-layout icon-sm me-1" aria-hidden="true"></i>
                                <span>{{ $expanded ? 'Hide' : 'Show' }} layouts</span>
                            </button>
                        </div>
                    </header>

                    <div class="template-library-layouts" id="{{ $collapseId }}"
                         style="max-height: {{ $expanded ? 'none' : '0px' }}; overflow: hidden;"
                         aria-hidden="{{ $expanded ? 'false' : 'true' }}">
                        @if ($group->isEmpty())
                            <div class="template-library-empty">
                                <span>No layouts have been created for this document type.</span>
                                <a href="{{ route('templates.create', ['type' => $type->value]) }}">
                                    Create the first layout
                                    <i class="icon-base bx bx-chevron-right" aria-hidden="true"></i>
                                </a>
                            </div>
                        @else
                            <div class="audit-diff-inner rounded-2 rounded-top-0 border border-top-0" style="margin:0 28px 24px">
                            <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0" style="border-collapse:separate">
                                <thead>
                                    <tr style="background:rgba(var(--crms-ink-rgb),.03)">
                                        <th class="ps-3 text-uppercase fw-semibold small text-muted border-0" style="letter-spacing:.04em">Layout</th>
                                        <th class="text-uppercase fw-semibold small text-muted border-0" style="letter-spacing:.04em">Fields</th>
                                        <th class="text-uppercase fw-semibold small text-muted border-0" style="letter-spacing:.04em">Records</th>
                                        <th class="text-uppercase fw-semibold small text-muted border-0" style="letter-spacing:.04em">Status</th>
                                        <th class="pe-3 text-end text-uppercase fw-semibold small text-muted border-0" style="letter-spacing:.04em">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($group as $layout)
                                        <tr class="template-layout-row"
                                            style="{{ $loop->last ? '' : 'border-bottom:1px solid rgba(var(--crms-ink-rgb),.1)' }}">
                                            <td class="ps-3 py-2">
                                                <div class="d-flex align-items-center flex-wrap gap-2">
                                                    <span class="fw-medium text-heading">{{ $layout->name }}</span>
                                                    {{-- One page, or a register's left and right pages (a page 2 of its own). --}}
                                                    <span class="badge rounded-pill template-pages-badge {{ $layout->pageTwoTemplate ? 'template-pages-badge--two' : '' }}">
                                                        <i class="icon-base bx {{ $layout->pageTwoTemplate ? 'bx-book-open' : 'bx-file' }} icon-xs me-1" aria-hidden="true"></i>
                                                        {{ $layout->pageTwoTemplate ? '2 pages' : '1 page' }}
                                                    </span>
                                                </div>
                                                <small class="text-muted" title="Created by {{ $layout->creator?->name ?? 'System' }}">
                                                    Updated {{ $layout->updated_at->diffForHumans() }}
                                                </small>
                                                @if ($layout->parent)
                                                    <small class="d-block text-muted mt-1">
                                                        Based on “{{ $layout->parent->name }}”
                                                    </small>
                                                @endif
                                            </td>
                                            <td class="text-nowrap py-2">
                                                @if ($layout->isLedger())
                                                    {{ count($layout->columns) }} {{ Str::plural('column', count($layout->columns)) }}
                                                    @if ($layout->fields_count > 0)
                                                        <small class="d-block text-muted">+ {{ $layout->fields_count }} {{ Str::plural('field', $layout->fields_count) }}</small>
                                                    @endif
                                                @else
                                                    {{ $layout->fields_count }}
                                                @endif
                                            </td>
                                            <td class="py-2">{{ $layout->records_count }}</td>
                                            <td class="py-2">
                                                @if ($layout->is_active)
                                                    <span class="badge bg-label-success template-status-badge--published">
                                                        <i class="icon-base bx bx-check icon-sm me-1" aria-hidden="true"></i>
                                                        Published
                                                    </span>
                                                @else
                                                    <span class="badge bg-label-secondary">Draft</span>
                                                @endif
                                            </td>
                                            <td class="pe-3 py-2 text-end text-nowrap">
                                                @unless ($layout->is_active)
                                                    {{-- Asks first, and lists what still stops it (see the modal below). --}}
                                                    <button class="btn btn-sm btn-success" type="button"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#publishLayout{{ $layout->getKey() }}">
                                                        Publish
                                                    </button>
                                                @endunless

                                                <a href="{{ route('templates.edit', $layout) }}"
                                                   class="btn btn-sm btn-label-primary template-library-edit-btn">
                                                    Edit layout
                                                </a>

                                                <div class="dropdown d-inline-block">
                                                    <button type="button" class="btn btn-sm btn-icon btn-text-secondary"
                                                            data-bs-toggle="dropdown"
                                                            data-bs-popper-config='{"strategy":"fixed"}'
                                                            aria-expanded="false"
                                                            aria-label="More actions for {{ $layout->name }}">
                                                        <i class="icon-base bx bx-dots-vertical-rounded" aria-hidden="true"></i>
                                                    </button>
                                                    <div class="dropdown-menu dropdown-menu-end">
                                                        <form method="POST" action="{{ route('templates.duplicate', $layout) }}">
                                                            @csrf
                                                            <button class="dropdown-item" type="submit">
                                                                <i class="icon-base bx bx-copy icon-sm me-2" aria-hidden="true"></i>
                                                                Duplicate as draft
                                                            </button>
                                                        </form>
                                                        <div class="dropdown-divider"></div>
                                                        <button type="button" class="dropdown-item text-danger"
                                                                data-bs-toggle="modal"
                                                                data-bs-target="#deleteLayout{{ $layout->getKey() }}">
                                                            <i class="icon-base bx bx-trash icon-sm me-2" aria-hidden="true"></i>
                                                            Delete
                                                        </button>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            </div>
                            </div>
                        @endif
                    </div>
                </section>

                @foreach ($group->where('is_active', false) as $layout)
                    @php $problems = $layout->publish_problems ?? []; @endphp
                    <div class="modal fade" id="publishLayout{{ $layout->getKey() }}" tabindex="-1"
                         aria-labelledby="publishLayoutLabel{{ $layout->getKey() }}" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div>
                                        <div class="text-uppercase text-success small fw-semibold mb-1">Publish</div>
                                        <h2 class="modal-title h5" id="publishLayoutLabel{{ $layout->getKey() }}">
                                            @if ($problems === [])
                                                Publish {{ $layout->name }}?
                                            @else
                                                {{ $layout->name }} is not ready yet
                                            @endif
                                        </h2>
                                    </div>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    @if ($problems === [])
                                        <p class="mb-2">
                                            {{ $type->label() }} will be scanned with this layout from now on.
                                        </p>
                                        @if ($published)
                                            <p class="mb-2">
                                                It replaces <strong>{{ $published->name }}</strong>, the layout used now.
                                                Records already read with it keep it.
                                            </p>
                                        @endif
                                        <p class="mb-0 text-muted small">Only one layout per document type is published.</p>
                                    @else
                                        <p class="mb-2">Fix these in the builder first:</p>
                                        <ul class="mb-0 ps-3">
                                            @foreach ($problems as $problem)
                                                <li class="mb-1">{{ $problem }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Cancel</button>
                                    @if ($problems === [])
                                        <form method="POST" action="{{ route('templates.activate', $layout) }}">
                                            @csrf
                                            <button type="submit" class="btn btn-success">Publish</button>
                                        </form>
                                    @else
                                        <a href="{{ route('templates.edit', $layout) }}" class="btn btn-primary">Open in builder</a>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach

                @foreach ($group as $layout)
                    <div class="modal fade" id="deleteLayout{{ $layout->getKey() }}" tabindex="-1"
                         aria-labelledby="deleteLayoutLabel{{ $layout->getKey() }}" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-sm">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div>
                                        <div class="text-uppercase text-danger small fw-semibold mb-1">Template Builder</div>
                                        <h2 class="modal-title h5" id="deleteLayoutLabel{{ $layout->getKey() }}">
                                            @if ($layout->is_active)
                                                {{ $layout->name }} can't be deleted
                                            @else
                                                Delete {{ $layout->name }}?
                                            @endif
                                        </h2>
                                    </div>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                {{-- The published layout is never deleted: a scan may be using it right now. --}}
                                @if ($layout->is_active)
                                    <div class="modal-body">
                                        <p class="mb-2">This is the published layout, so a scan may be using it right now.</p>
                                        <p class="mb-0 text-muted small">
                                            Publish another layout first, then delete this one.
                                        </p>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Close</button>
                                    </div>
                                @else
                                    <div class="modal-body">
                                        @if ($layout->pages_count > 0)
                                            <div class="alert alert-warning py-2 px-3 small mb-3">
                                                {{ $layout->pages_count }} unsaved {{ Str::plural('page', $layout->pages_count) }} {{ $layout->pages_count === 1 ? 'is' : 'are' }}
                                                in progress with this layout. If you delete it, those pages can't be saved.
                                            </div>
                                        @endif

                                        @if ($layout->records_count > 0)
                                            {{-- A record keeps the layout it was read with: the layout is hidden, not erased. --}}
                                            <p class="mb-2">
                                                This layout was used by {{ $layout->records_count }} saved {{ Str::plural('record', $layout->records_count) }}.
                                                It is removed from this list and can no longer be used for new scans.
                                            </p>
                                            <p class="mb-0 text-muted small">
                                                {{ $layout->records_count === 1 ? 'That record keeps' : 'Those records keep' }} the layout it was read with, so nothing is lost.
                                            </p>
                                        @else
                                            <p class="mb-2">This layout has not been used by any saved records.</p>
                                            @if ($layout->pageTwoTemplate)
                                                <p class="mb-2">Its page 2 layout is deleted with it.</p>
                                            @endif

                                            @if ($layout->sample_path)
                                                <p class="mb-2">Its stored sample document will also be deleted.</p>
                                            @endif
                                            <p class="mb-0 text-muted small">This action cannot be undone.</p>
                                        @endif
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <form method="POST" action="{{ route('templates.destroy', $layout) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-danger">
                                                <i class="icon-base bx bx-trash icon-sm me-1" aria-hidden="true"></i>
                                                Delete layout
                                            </button>
                                        </form>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach

                <div class="modal fade" id="renameDocumentType{{ $type->getKey() }}" tabindex="-1"
                     aria-labelledby="renameDocumentTypeLabel{{ $type->getKey() }}" aria-hidden="true"
                     data-document-type-rename-modal>
                    <div class="modal-dialog modal-dialog-centered modal-sm">
                        <div class="modal-content">
                            <form method="POST" action="{{ route('templates.document-types.update', $type) }}"
                                  data-document-type-rename-form>
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="document_type_form" value="rename-{{ $type->getKey() }}">
                                <div class="modal-header">
                                    <div>
                                        <div class="text-uppercase text-primary small fw-semibold mb-1">Document type</div>
                                        <h2 class="modal-title h5" id="renameDocumentTypeLabel{{ $type->getKey() }}">
                                            Rename {{ $type->label() }}
                                        </h2>
                                    </div>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <label for="renameDocumentTypeName{{ $type->getKey() }}" class="form-label">Display name</label>
                                    <input type="text" maxlength="120" required
                                           class="form-control {{ old('document_type_form') === 'rename-'.$type->getKey() && $errors->has('document_type_name') ? 'is-invalid' : '' }}"
                                           id="renameDocumentTypeName{{ $type->getKey() }}"
                                           name="document_type_name"
                                           value="{{ old('document_type_form') === 'rename-'.$type->getKey() ? old('document_type_name') : $type->name }}"
                                           data-original-name="{{ $type->name }}"
                                           data-document-type-rename-input>
                                    @if (old('document_type_form') === 'rename-'.$type->getKey())
                                        @error('document_type_name')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    @endif
                                    <div class="template-document-type-rename-note">
                                        <i class="icon-base bx bx-info-circle icon-xs" aria-hidden="true"></i>
                                        <span>This changes the label shown on this card, its layouts, and the editor. Existing records and layouts stay connected.</span>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary" data-document-type-rename-submit>Save name</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="modal fade" id="deletedLayouts{{ $type->getKey() }}" tabindex="-1"
                     aria-labelledby="deletedLayoutsLabel{{ $type->getKey() }}" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <div>
                                    <div class="text-uppercase text-primary small fw-semibold mb-1">{{ $type->label() }}</div>
                                    <h2 class="modal-title h5" id="deletedLayoutsLabel{{ $type->getKey() }}">Deleted layouts</h2>
                                </div>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <p class="text-muted small mb-3">
                                    These layouts were deleted but are kept, because saved records were read with them.
                                    Restoring one puts it back in the library as a draft.
                                </p>
                                <ul class="list-unstyled mb-0 template-deleted-list">
                                    @foreach ($deleted as $layout)
                                        <li class="d-flex align-items-center justify-content-between gap-3 py-2">
                                            <div class="min-w-0">
                                                <div class="fw-medium text-heading text-truncate">
                                                    {{ $layout->name }}
                                                    <span class="badge rounded-pill template-pages-badge {{ $layout->pageTwoTemplate ? 'template-pages-badge--two' : '' }} ms-1">
                                                        {{ $layout->pageTwoTemplate ? '2 pages' : '1 page' }}
                                                    </span>
                                                </div>
                                                <small class="text-muted">
                                                    Deleted {{ $layout->archived_at->diffForHumans() }}
                                                    &middot; {{ $layout->records_count }} {{ Str::plural('record', $layout->records_count) }}
                                                </small>
                                            </div>
                                            <form method="POST" action="{{ route('templates.restore', $layout) }}">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-label-primary text-nowrap">
                                                    <i class="icon-base bx bx-undo icon-sm me-1" aria-hidden="true"></i>
                                                    Restore
                                                </button>
                                            </form>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Close</button>
                            </div>
                        </div>
                    </div>
                </div>

                @unless ($type->is_system)
                    <div class="modal fade" id="deleteDocumentType{{ $type->getKey() }}" tabindex="-1"
                         aria-labelledby="deleteDocumentTypeLabel{{ $type->getKey() }}" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-sm">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div>
                                        <div class="text-uppercase text-danger small fw-semibold mb-1">Document type</div>
                                        <h2 class="modal-title h5" id="deleteDocumentTypeLabel{{ $type->getKey() }}">
                                            Delete {{ $type->label() }}?
                                        </h2>
                                    </div>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    @if ($type->records_count > 0)
                                        <p class="mb-2">This document type is used by {{ $type->records_count }} saved {{ Str::plural('record', $type->records_count) }}.</p>
                                        <p class="mb-0 text-muted small">It cannot be deleted because its identity is needed for record history.</p>
                                    @else
                                        <p class="mb-2">This removes the document type and its {{ $type->templates_count }} {{ Str::plural('layout', $type->templates_count) }}.</p>
                                        <p class="mb-0 text-muted small">This action cannot be undone.</p>
                                    @endif
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">
                                        {{ $type->records_count > 0 ? 'Close' : 'Cancel' }}
                                    </button>
                                    @if ($type->records_count === 0)
                                        <form method="POST" action="{{ route('templates.document-types.destroy', $type) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-danger">
                                                <i class="icon-base bx bx-trash icon-sm me-1" aria-hidden="true"></i>
                                                Delete document type
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endunless
            </div>
        @endforeach

        @php
            $archivedTypeCount = $documentTypes->filter->isArchived()->count();
        @endphp
        @if ($archivedTypeCount > 0)
            <div class="col-12 template-archived-toggle-row">
                <button type="button" class="btn btn-link template-archived-toggle" id="archivedTypesToggle"
                        aria-expanded="false" data-label="{{ $archivedTypeCount }} archived document {{ Str::plural('type', $archivedTypeCount) }}">
                    <i class="icon-base bx bx-archive icon-sm" aria-hidden="true"></i>
                    <span>Show {{ $archivedTypeCount }} archived document {{ Str::plural('type', $archivedTypeCount) }}</span>
                    <i class="icon-base bx bx-chevron-down icon-sm template-archived-toggle__chevron" aria-hidden="true"></i>
                </button>
            </div>
        @endif
    </div>

    <div class="modal fade" id="newDocumentTypeModal" tabindex="-1"
         aria-labelledby="newDocumentTypeModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content">
                <form method="POST" action="{{ route('templates.document-types.store') }}">
                    @csrf
                    <input type="hidden" name="document_type_form" value="create">
                    <div class="modal-header">
                        <div>
                            <div class="text-uppercase text-primary small fw-semibold mb-1">Template Builder</div>
                            <h2 class="modal-title h5" id="newDocumentTypeModalLabel">New document type</h2>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <label for="newDocumentTypeName" class="form-label">Document type name</label>
                        <input type="text" id="newDocumentTypeName" name="document_type_name"
                               value="{{ old('document_type_name') }}" maxlength="120" required
                               class="form-control {{ old('document_type_form', 'create') === 'create' && $errors->has('document_type_name') ? 'is-invalid' : '' }}"
                               placeholder="Example: Residency Certificate">
                        @if (old('document_type_form', 'create') === 'create')
                            @error('document_type_name')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        @endif
                        <div class="form-text">Document type display names can be changed later.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create and build layout</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script @nonce>
        // Archived document types: opened and closed with a short slide.
        (() => {
            const toggle = document.getElementById('archivedTypesToggle');
            if (!toggle) return;
            const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            const easing = 'cubic-bezier(.2, .72, .2, 1)';

            const slide = (card, open) => {
                card.getAnimations().forEach((animation) => animation.cancel());
                const margin = window.getComputedStyle(card).marginTop;
                if (open) card.hidden = false;
                if (reduced || typeof card.animate !== 'function') {
                    card.hidden = !open;
                    return;
                }

                const full = card.scrollHeight;
                const from = open ? { height: '0px', marginTop: '0px', opacity: 0 } : { height: `${card.getBoundingClientRect().height}px`, marginTop: margin, opacity: 1 };
                const to = open ? { height: `${full}px`, marginTop: margin, opacity: 1 } : { height: '0px', marginTop: '0px', opacity: 0 };
                card.style.overflow = 'hidden';
                const animation = card.animate([from, to], { duration: open ? 260 : 200, easing, fill: 'forwards' });
                animation.onfinish = () => {
                    card.style.removeProperty('overflow');
                    animation.cancel();
                    card.hidden = !open;
                };
            };

            toggle.addEventListener('click', () => {
                const open = toggle.getAttribute('aria-expanded') !== 'true';
                toggle.setAttribute('aria-expanded', String(open));
                toggle.querySelector('span').textContent = `${open ? 'Hide' : 'Show'} ${toggle.dataset.label}`;
                document.querySelectorAll('[data-archived-type]').forEach((card) => slide(card, open));
            });
        })();

        document.querySelectorAll('[data-template-layout-toggle]').forEach((toggle) => {
            const label = toggle.querySelector('span');
            const target = document.getElementById(toggle.dataset.target);
            if (!label || !target) return;

            const updateState = (expanded, remember = true) => {
                toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                target.setAttribute('aria-hidden', expanded ? 'false' : 'true');
                label.textContent = expanded ? 'Hide layouts' : 'Show layouts';
                toggle.classList.toggle('active', expanded);
                toggle.title = `${expanded ? 'Hide' : 'Show'} layouts`;

                if (remember) {
                    try {
                        window.localStorage.setItem(toggle.dataset.storageKey, expanded ? 'open' : 'closed');
                    } catch (_) {
                        // Storage can be unavailable in strict privacy modes; toggling still works.
                    }
                }
            };

            let expanded = toggle.getAttribute('aria-expanded') === 'true';

            try {
                const saved = window.localStorage.getItem(toggle.dataset.storageKey);
                if (saved !== null) expanded = saved === 'open';
            } catch (_) {
                // Use the server-rendered state when storage is unavailable.
            }

            target.style.maxHeight = expanded ? 'none' : '0px';
            updateState(expanded, false);

            window.requestAnimationFrame(() => {
                target.style.transition = 'max-height 0.28s cubic-bezier(0.4, 0, 0.2, 1)';
            });

            toggle.addEventListener('click', () => {
                const isExpanded = toggle.getAttribute('aria-expanded') === 'true';

                if (isExpanded) {
                    target.style.maxHeight = `${target.scrollHeight}px`;
                    target.getBoundingClientRect();
                    target.style.maxHeight = '0px';
                    updateState(false);
                    return;
                }

                target.style.maxHeight = `${target.scrollHeight}px`;
                updateState(true);
                target.addEventListener('transitionend', function onTransitionEnd(event) {
                    if (event.propertyName !== 'max-height') return;
                    target.removeEventListener('transitionend', onTransitionEnd);
                    if (toggle.getAttribute('aria-expanded') === 'true') {
                        target.style.maxHeight = 'none';
                    }
                });
            });
        });

        document.querySelectorAll('[data-document-type-rename-modal]').forEach((modal) => {
            const form = modal.querySelector('[data-document-type-rename-form]');
            const input = modal.querySelector('[data-document-type-rename-input]');
            const submit = modal.querySelector('[data-document-type-rename-submit]');
            if (!(form instanceof HTMLFormElement)
                || !(input instanceof HTMLInputElement)
                || !(submit instanceof HTMLButtonElement)) return;

            const originalName = input.dataset.originalName?.trim() ?? '';
            const refreshSubmit = () => {
                const name = input.value.trim();
                submit.disabled = name === '' || name === originalName;
            };

            input.addEventListener('input', () => {
                input.classList.remove('is-invalid');
                refreshSubmit();
            });
            modal.addEventListener('shown.bs.modal', () => {
                refreshSubmit();
                input.focus();
                input.select();
            });
            form.addEventListener('submit', (event) => {
                input.value = input.value.trim();
                if (input.value === '' || input.value === originalName) {
                    event.preventDefault();
                    refreshSubmit();
                    input.focus();
                    return;
                }
                submit.disabled = true;
                submit.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Saving&hellip;';
            });

            refreshSubmit();
        });

        @if ($errors->has('document_type_name'))
            window.addEventListener('load', () => {
                const intent = @json(old('document_type_form', 'create'));
                const modalId = intent.startsWith('rename-')
                    ? `renameDocumentType${intent.replace('rename-', '')}`
                    : 'newDocumentTypeModal';
                const modal = document.getElementById(modalId);
                if (modal) window.bootstrap?.Modal.getOrCreateInstance(modal).show();
            });
        @endif
    </script>
@endpush

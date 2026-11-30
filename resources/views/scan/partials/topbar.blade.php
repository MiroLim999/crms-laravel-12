{{--
    The scan flow's top bar, shared by New Document (no type yet) and the
    workspace, so choosing a type does not change the frame around the page.

    $cancelable: the workspace passes true. Cancel and the type-and-file line
    stay hidden until a scan is open (resources/views/scan/workspace.blade.php,
    showStep), because on the Document step there is nothing to cancel yet.
--}}
<nav class="layout-navbar container-xxl navbar-detached navbar document-workspace-topbar"
     id="layout-navbar" aria-label="Document workspace">
    <div class="document-workspace-topbar__context">
        <small id="workspaceContextDetail" class="d-none"></small>
    </div>

    @include('scan.partials.flow-steps', ['current' => 'upload'])

    @if ($cancelable ?? false)
        <a href="{{ route('documents.create') }}" id="workspaceCancel"
           class="btn btn-sm btn-outline-secondary document-workspace-topbar__cancel d-none">Cancel</a>
    @endif
</nav>

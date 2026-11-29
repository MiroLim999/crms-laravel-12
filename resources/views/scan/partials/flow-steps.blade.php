{{--
    The three steps of a document: Document, Align, Check & Save. One bar for the
    scan workspace (the page's script moves the highlight as the steps change)
    and for a saved record's edit page, so both say the same thing.

    $current: the step shown now ('upload', 'mark' or 'review'): the steps before
    it show done.
--}}
@php
    $steps = [
        'upload' => ['Document', 'Type and scan'],
        'mark' => ['Align', 'Check the markers'],
        // Checking each value against the handwriting and saving are one step: the table.
        'review' => ['Check & Save', 'Each cell, then save'],
    ];
    $at = array_search($current ?? 'upload', array_keys($steps), true);
@endphp
<nav class="document-flow-steps" id="documentFlowSteps" aria-label="Document processing progress">
    @foreach ($steps as $key => [$label, $hint])
        @php($position = $loop->index)
        <div class="document-flow-step {{ $position < $at ? 'is-complete' : ($position === $at ? 'is-active' : '') }}"
             data-flow-step="{{ $key }}" @if ($position === $at) aria-current="step" @endif>
            <span class="document-flow-step__number">{{ $loop->iteration }}</span>
            <span class="document-flow-step__copy"><strong>{{ $label }}</strong><small>{{ $hint }}</small></span>
        </div>
    @endforeach
</nav>

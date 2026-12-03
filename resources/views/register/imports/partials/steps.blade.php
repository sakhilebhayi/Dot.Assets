@php
    $at = ['uploaded' => 1, 'mapped' => 2, 'validating' => 3, 'validated' => 3, 'awaiting_approval' => 4, 'approved' => 5, 'applying' => 5, 'applied' => 6, 'rolled_back' => 6][$batch->status->value] ?? null;
    $steps = [1 => 'Uploaded', 2 => 'Columns matched', 3 => 'Checked', 4 => 'Approved', 5 => 'Imported'];
@endphp
@if ($at !== null)
    <ol class="im-steps" aria-label="Where this import is">
        @foreach ($steps as $n => $label)
            @php($state = $n < $at ? 'done' : ($n === $at ? 'now' : 'todo'))
            <li class="im-steps__item is-{{ $state }}" @if ($state === 'now') aria-current="step" @endif>
                <span class="im-steps__mark" aria-hidden="true">{{ $state === 'done' ? '✓' : $n }}</span>
                <span>{{ $label }}</span>
                <span class="ds-visually-hidden">{{ $state === 'done' ? ', done' : ($state === 'now' ? ', now' : ', not yet') }}</span>
            </li>
        @endforeach
    </ol>
@endif

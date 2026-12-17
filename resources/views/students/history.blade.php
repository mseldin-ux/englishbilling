<div id="student-history">
    @once
        <script src="{{ asset('js/student-history.js') }}?v={{ hash_file('sha256', public_path('js/student-history.js')) }}" defer></script>
    @endonce
    <p>
        <button type="button" data-history-open="status-history">Status history ({{ $history['statuses']->count() }})</button>
        <button type="button" data-history-open="cohort-history">Cohort history ({{ $history['cohorts']->count() }})</button>
    </p>
    <dialog id="status-history">
        <h2>Status history</h2>
        <p>These are saved status events. Correcting history does not change the current status.</p>
        @forelse($history['statuses'] as $event)
            <div class="history-event">
                @if(auth()->user()->canManageStatusHistory())
                    <form method="post" action="{{ route('workspace.status-history.update', [$student, $event->id]) }}">
                        @csrf @method('PATCH')
                        <input type="hidden" name="_edit_lock" value="{{ $editLock['token'] }}">
                        <input type="hidden" name="revision" value="{{ $event->revision }}">
                        <label>Status
                            <select name="status_code">
                                <option value="">Not specified</option>
                                @foreach($accessStatuses as $status)
                                    <option value="{{ $status->id }}" @selected($event->status_code == $status->id)>{{ $status->status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Event date <input type="date" name="event_date" value="{{ $event->event_date }}"></label>
                        <button>Save correction</button>
                    </form>
                    <form method="post" action="{{ route('workspace.status-history.destroy', [$student, $event->id]) }}" data-history-delete>
                        @csrf @method('DELETE')
                        <input type="hidden" name="_edit_lock" value="{{ $editLock['token'] }}">
                        <input type="hidden" name="revision" value="{{ $event->revision }}">
                        <button>Delete event</button>
                    </form>
                @else
                    <p>{{ $event->status ?? 'Not specified' }} — {{ $event->event_date ?? 'Date not specified' }}</p>
                @endif
            </div>
        @empty
            <p>No status history.</p>
        @endforelse
        <button type="button" data-history-close>Close</button>
    </dialog>
    <dialog id="cohort-history">
        <h2>Cohort history</h2>
        @forelse($history['cohorts'] as $event)
            <p>{{ $event->cohort ?? 'Not specified' }} — {{ $event->changed_on ?? ($student->start_date ? $student->start_date->format('Y-m-d').' (start date)' : 'Date unknown (before history tracking)') }}</p>
        @empty
            <p>No cohort history.</p>
        @endforelse
        <button type="button" data-history-close>Close</button>
    </dialog>
</div>

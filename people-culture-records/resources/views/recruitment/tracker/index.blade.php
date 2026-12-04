@extends('layouts.app')

@section('title', 'Recruitment Tracker')
@section('page-title', 'Recruitment Tracker')

@section('page-actions')
    @can('create', App\Models\JobOpening::class)
        <div class="d-flex gap-2">
            <a href="{{ route('recruitment.tracker.import') }}" class="btn btn-outline-primary">Import Tracker</a>
            <a href="{{ route('recruitment.tracker.create') }}" class="btn btn-primary">New Request to Hire</a>
        </div>
    @endcan
@endsection

@section('content')
    <form action="{{ route('recruitment.tracker.index') }}" method="GET" class="row g-3 bg-white border rounded-2 p-3 mb-3 mx-0">
        <div class="col-md-4">
            <label for="search" class="form-label">Role or Reference</label>
            <input id="search" name="search" class="form-control" value="{{ request('search') }}">
        </div>
        <div class="col-md-4">
            <label for="project_id" class="form-label">Project</label>
            <select id="project_id" name="project_id" class="form-select">
                <option value="">All projects</option>
                @foreach ($projects as $project)
                    <option value="{{ $project->id }}" @selected((string) request('project_id') === (string) $project->id)>{{ $project->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-4">
            <label for="status" class="form-label">Status</label>
            <select id="status" name="status" class="form-select">
                <option value="">All statuses</option>
                @foreach ($statuses as $status)
                    <option @selected(request('status') === $status)>{{ $status }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label for="from" class="form-label">Reporting Start</label>
            <input id="from" name="from" type="date" class="form-control" value="{{ old('from', request('from')) }}">
        </div>
        <div class="col-md-3">
            <label for="to" class="form-label">Reporting End</label>
            <input id="to" name="to" type="date" class="form-control" value="{{ old('to', request('to')) }}">
        </div>
        <div class="col-md-6 align-self-end">
            <div class="form-check">
                <input id="carryover" name="carryover" value="1" type="checkbox" class="form-check-input" @checked(request()->boolean('carryover'))>
                <label for="carryover" class="form-check-label">Include requests already in progress at the start</label>
            </div>
            <div class="form-text">Uses the approval documents received date, or the advertised date when approval is undated.</div>
        </div>
        <div class="col-12">
            <button class="btn btn-primary" type="submit">Apply Filters</button>
            <a href="{{ route('recruitment.tracker.index') }}" class="btn btn-outline-secondary">Clear</a>
        </div>
    </form>

    <div class="d-flex flex-wrap gap-2 mb-3" aria-label="Filtered request totals">
        @foreach ($statuses as $status)
            <span class="badge text-bg-light border fs-6">{{ $status }} {{ $counts[$status] ?? 0 }}</span>
        @endforeach
    </div>

    @if (request()->filled('from') && ($undated || $undatedClosures))
        <p class="small text-muted">
            @if ($undated) {{ $undated }} requests have no approval or advert date. @endif
            @if ($undatedClosures) {{ $undatedClosures }} closed or cancelled requests have no completion date to establish carryover. @endif
            Clear the date range to review these records.
        </p>
    @endif

    <div class="table-responsive data-table-wrap">
        <table class="table table-hover align-middle data-table">
            <thead><tr><th>Request to Hire</th><th>Role</th><th>Project / Province</th><th>Status / Stage</th><th>Positions / Starts</th><th>Reporting Date</th></tr></thead>
            <tbody>
                @forelse ($requests as $item)
                    <tr>
                        <td><a href="{{ route('recruitment.tracker.show', $item) }}">{{ $item->reference_no }}</a></td>
                        <td>{{ $item->title }}<div class="small text-muted">{{ $item->assignedHrUser?->name ?? $item->legacy_hr_name ?? 'Unassigned' }}</div></td>
                        <td>{{ $item->project->name }} / {{ $item->province?->name ?? 'Unspecified' }}</td>
                        <td>{{ $item->status }}<div class="small text-muted">{{ $item->stage }}</div></td>
                        <td>{{ $item->positions_requested }} / {{ $item->starts_count }}</td>
                        <td>{{ ($item->approved_documents_received_on ?? $item->advertised_on)?->format('d M Y') ?? 'Undated' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">No requests match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-3">{{ $requests->links() }}</div>
@endsection

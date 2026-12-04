@extends('layouts.app')

@section('title', $item->title)
@section('page-title', $item->title)

@section('page-actions')
    <div class="d-flex gap-2">
        @can('create', App\Models\JobOpening::class)
            <a href="{{ route('recruitment.tracker.edit', $item) }}" class="btn btn-primary">Edit Request</a>
        @endcan
        <a href="{{ route('recruitment.tracker.index') }}" class="btn btn-outline-secondary">Back to Tracker</a>
    </div>
@endsection

@section('content')
    <div class="bg-white border rounded-2 p-4 mb-3">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <strong>{{ $item->reference_no }}</strong>
            <span class="badge text-bg-light border">{{ $item->status }}</span>
            @if ($item->stage)<span>{{ $item->stage }}</span>@endif
        </div>
        <dl class="row mb-0">
            <dt class="col-sm-4">Project / Province</dt><dd class="col-sm-8">{{ $item->project->name }} / {{ $item->province?->name ?? 'Unspecified' }}</dd>
            <dt class="col-sm-4">HR Representative</dt><dd class="col-sm-8">{{ $item->assignedHrUser?->name ?? $item->legacy_hr_name ?? 'Unassigned' }}</dd>
            <dt class="col-sm-4">Line Manager</dt><dd class="col-sm-8">{{ $item->line_manager ?? 'Unspecified' }}</dd>
            <dt class="col-sm-4">Contract Type</dt><dd class="col-sm-8">{{ $item->contract_type ?? 'Unspecified' }}</dd>
            @if ($item->occupational_category)<dt class="col-sm-4">Occupational Category</dt><dd class="col-sm-8">{{ $item->occupational_category }}</dd>@endif
            <dt class="col-sm-4">Positions Requested</dt><dd class="col-sm-8">{{ $item->positions_requested }}</dd>
            @foreach (['approved_documents_received_on' => 'Approval Documents Received', 'advertised_on' => 'Advertised On', 'completed_on' => 'Closed or Cancelled On'] as $name => $label)
                <dt class="col-sm-4">{{ $label }}</dt><dd class="col-sm-8">{{ $item->{$name}?->format('d M Y') ?? '—' }}</dd>
            @endforeach
            <dt class="col-sm-4">Job Opening</dt>
            <dd class="col-sm-8">
                @if ($item->jobOpening && auth()->user()->can('view', $item->jobOpening))
                    <a href="{{ route('recruitment.job-openings.show', $item->jobOpening) }}">{{ $item->jobOpening->reference_no }} — {{ $item->jobOpening->title }}</a>
                @else
                    —
                @endif
            </dd>
            <dt class="col-sm-4">Establishment Line</dt><dd class="col-sm-8">{{ $item->establishmentLine?->plan?->reference_no ?? 'Not linked' }}</dd>
            @if ($item->source_file)
                <dt class="col-sm-4">Workbook Source</dt><dd class="col-sm-8">{{ $item->source_file }}, Tracker row {{ $item->source_row }} · {{ $item->source_grant }} @if ($item->source_stage) · {{ $item->source_stage }} @endif</dd>
            @endif
        </dl>
    </div>

    <section class="bg-white border rounded-2 p-4 mb-3">
        <h2 class="h5">Recruitment Milestones</h2>
        <dl class="row mb-0">
            @forelse (array_filter($item->milestones ?? []) as $name => $value)
                <dt class="col-sm-4">{{ (App\Models\RecruitmentRequest::MILESTONE_DATES + App\Models\RecruitmentRequest::MILESTONE_TEXT)[$name] ?? $name }}</dt>
                <dd class="col-sm-8">{{ $value }}</dd>
            @empty
                <dd class="col-12 text-muted">No milestones recorded.</dd>
            @endforelse
            @if ($item->notes)<dt class="col-sm-4">Notes</dt><dd class="col-sm-8 text-break">{{ $item->notes }}</dd>@endif
        </dl>
    </section>

    <section class="bg-white border rounded-2 p-4">
        <h2 class="h5">Confirmed Starts</h2>
        <p>{{ $item->starts->count() }} of {{ $item->positions_requested }} positions recorded as started.</p>
        @if ($item->starts->isNotEmpty())
            <ul>
                @foreach ($item->starts as $start)
                    <li>{{ $start->employee->display_name }} · {{ $start->started_on->format('d M Y') }}</li>
                @endforeach
            </ul>
        @endif
        @can('create', App\Models\JobOpening::class)
            @if (in_array($item->status, ['Open', 'Closed'], true) && $item->starts->count() < $item->positions_requested)
                <form method="POST" action="{{ route('recruitment.tracker.starts.store', $item) }}" class="row g-3 align-items-end">
                    @csrf
                    <div class="col-md-4">
                        <label for="employee_no" class="form-label">Employee Number</label>
                        <input id="employee_no" name="employee_no" class="form-control" value="{{ old('employee_no') }}" required>
                    </div>
                    <div class="col-md-4">
                        <label for="started_on" class="form-label">Actual Start Date</label>
                        <input id="started_on" name="started_on" type="date" class="form-control" max="{{ today()->toDateString() }}" value="{{ old('started_on') }}" required>
                    </div>
                    <div class="col-md-4"><button type="submit" class="btn btn-primary">Record Start</button></div>
                </form>
            @endif
        @endcan
    </section>
@endsection

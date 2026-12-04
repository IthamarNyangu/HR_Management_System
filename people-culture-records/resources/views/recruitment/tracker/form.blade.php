@extends('layouts.app')

@section('title', $item->exists ? 'Edit Request to Hire' : 'New Request to Hire')
@section('page-title', $item->exists ? 'Edit Request to Hire' : 'New Request to Hire')

@section('content')
    <form method="POST" action="{{ $item->exists ? route('recruitment.tracker.update', $item) : route('recruitment.tracker.store') }}" class="bg-white border rounded-2 p-4">
        @csrf
        @if ($item->exists) @method('PUT') @endif

        <div class="row g-3">
            @foreach (['reference_no' => 'Request to Hire Reference', 'title' => 'Role', 'line_manager' => 'Line Manager', 'occupational_category' => 'Occupational Category', 'contract_type' => 'Contract Type', 'stage' => 'Recruitment Stage'] as $name => $label)
                <div class="col-md-4">
                    <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                    <input id="{{ $name }}" name="{{ $name }}" class="form-control" maxlength="255"
                        value="{{ old($name, $item->{$name}) }}" @required(in_array($name, ['reference_no', 'title'], true))>
                </div>
            @endforeach
            @foreach (['project_id' => ['Project', $projects], 'province_id' => ['Province', $provinces], 'job_title_id' => ['HRMS Job Title', $jobTitles], 'assigned_hr_user_id' => ['Assigned HR Officer', $hrUsers]] as $name => [$label, $options])
                <div class="col-md-4">
                    <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                    <select id="{{ $name }}" name="{{ $name }}" class="form-select" @required($name === 'project_id') data-searchable-select>
                        <option value="">Select {{ strtolower($label) }}</option>
                        @foreach ($options as $option)
                            <option value="{{ $option->id }}" @selected((string) old($name, $item->{$name}) === (string) $option->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endforeach
            <div class="col-md-4">
                <label for="positions_requested" class="form-label">Positions Requested</label>
                <input id="positions_requested" name="positions_requested" type="number" min="1" max="65535" class="form-control" value="{{ old('positions_requested', $item->positions_requested) }}" required>
            </div>
            <div class="col-md-4">
                <label for="status" class="form-label">Status</label>
                <select id="status" name="status" class="form-select" required>
                    @foreach ($statuses as $status)
                        <option @selected(old('status', $item->status) === $status)>{{ $status }}</option>
                    @endforeach
                </select>
            </div>
            @foreach (['approved_documents_received_on' => 'Approval Documents Received', 'advertised_on' => 'Advertised On', 'completed_on' => 'Closed or Cancelled On'] as $name => $label)
                <div class="col-md-4">
                    <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                    <input id="{{ $name }}" name="{{ $name }}" type="date" class="form-control" value="{{ old($name, $item->{$name}?->format('Y-m-d')) }}">
                </div>
            @endforeach
            <div class="col-md-6">
                <label for="job_opening_id" class="form-label">Linked Job Opening</label>
                <select id="job_opening_id" name="job_opening_id" class="form-select" data-searchable-select>
                    <option value="">No opening linked</option>
                    @foreach ($openings as $opening)
                        <option value="{{ $opening->id }}" @selected((string) old('job_opening_id', $item->job_opening_id) === (string) $opening->id)>{{ $opening->reference_no }} — {{ $opening->title }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label for="staff_establishment_line_id" class="form-label">Approved Establishment Line</label>
                <select id="staff_establishment_line_id" name="staff_establishment_line_id" class="form-select" data-searchable-select>
                    <option value="">No establishment line linked</option>
                    @foreach ($lines as $line)
                        <option value="{{ $line->id }}" @selected((string) old('staff_establishment_line_id', $item->staff_establishment_line_id) === (string) $line->id)>{{ $line->plan->reference_no }} — {{ $line->plan->project?->name ?? 'All projects' }} — {{ $line->jobTitle->name }} — {{ $line->location_label }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <h2 class="h5 mt-4">Recruitment Milestones</h2>
        <div class="row g-3">
            @foreach (App\Models\RecruitmentRequest::MILESTONE_DATES + App\Models\RecruitmentRequest::MILESTONE_TEXT as $name => $label)
                <div class="col-md-4">
                    <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                    <input id="{{ $name }}" name="milestones[{{ $name }}]" type="{{ isset(App\Models\RecruitmentRequest::MILESTONE_DATES[$name]) ? 'date' : 'text' }}" maxlength="255" class="form-control" value="{{ old('milestones.'.$name, $item->milestones[$name] ?? null) }}">
                </div>
            @endforeach
            <div class="col-12">
                <label for="notes" class="form-label">Notes</label>
                <textarea id="notes" name="notes" rows="3" maxlength="5000" class="form-control">{{ old('notes', $item->notes) }}</textarea>
            </div>
        </div>
        <div class="d-flex gap-2 mt-4">
            <button type="submit" class="btn btn-primary">Save Request</button>
            <a href="{{ $item->exists ? route('recruitment.tracker.show', $item) : route('recruitment.tracker.index') }}" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
@endsection

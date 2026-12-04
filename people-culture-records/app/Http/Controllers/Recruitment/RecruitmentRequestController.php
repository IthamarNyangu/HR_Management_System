<?php

namespace App\Http\Controllers\Recruitment;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Models\JobTitle;
use App\Models\Project;
use App\Models\Province;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentRequestStart;
use App\Models\StaffEstablishmentLine;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\EmployeeNumber;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RecruitmentRequestController extends Controller
{
    public const STATUSES = ['Draft', 'Open', 'On Hold', 'Closed', 'Cancelled'];

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', JobOpening::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'carryover' => ['nullable', 'boolean'],
        ]);

        $query = RecruitmentRequest::query()->visibleTo($request->user());
        $query->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(
            fn (Builder $query) => $query->where('title', 'like', "%{$search}%")->orWhere('reference_no', 'like', "%{$search}%")
        ));
        $query->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status));
        $query->when($filters['project_id'] ?? null, fn (Builder $query, int $id) => $query->where('project_id', $id));

        $undated = (clone $query)->whereNull('approved_documents_received_on')->whereNull('advertised_on')->count();
        $undatedClosures = 0;
        if (! empty($filters['from'])) {
            $from = $filters['from'];
            $to = $filters['to'];
            $includeCarryover = $request->boolean('carryover');
            if ($includeCarryover) {
                $undatedClosures = (clone $query)->whereIn('status', ['Closed', 'Cancelled'])
                    ->whereNull('completed_on')
                    ->whereRaw('COALESCE(approved_documents_received_on, advertised_on) < ?', [$from])
                    ->count();
            }
            $query->where(function (Builder $query) use ($from, $to, $includeCarryover) {
                $query->whereRaw('COALESCE(approved_documents_received_on, advertised_on) BETWEEN ? AND ?', [$from, $to]);
                if ($includeCarryover) {
                    $query->orWhere(function (Builder $query) use ($from) {
                        $query->whereRaw('COALESCE(approved_documents_received_on, advertised_on) < ?', [$from])
                            ->where(fn (Builder $query) => $query->where('completed_on', '>=', $from)
                                ->orWhere(fn (Builder $query) => $query->whereNull('completed_on')->whereIn('status', ['Open', 'On Hold'])));
                    });
                }
            });
        }

        $counts = (clone $query)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $requests = $query->with(['project', 'province', 'assignedHrUser'])->withCount('starts')
            ->orderByRaw('COALESCE(approved_documents_received_on, advertised_on) DESC')->latest('id')
            ->paginate(25)->withQueryString();
        $projects = Project::where('is_active', true)->orderBy('name')->get();

        return view('recruitment.tracker.index', compact('requests', 'counts', 'projects', 'undated', 'undatedClosures')
            + ['statuses' => self::STATUSES]);
    }

    public function create(): View
    {
        Gate::authorize('create', JobOpening::class);

        return $this->form(new RecruitmentRequest(['status' => 'Draft', 'positions_requested' => 1]));
    }

    public function store(Request $request, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('create', JobOpening::class);
        $item = new RecruitmentRequest;

        return $this->save($request, $item, $activity);
    }

    public function show(Request $request, RecruitmentRequest $tracker): View
    {
        Gate::authorize('viewAny', JobOpening::class);
        abort_unless(RecruitmentRequest::query()->visibleTo($request->user())->whereKey($tracker->id)->exists(), 403);

        return view('recruitment.tracker.show', [
            'item' => $tracker->load(['project', 'province', 'assignedHrUser', 'jobOpening', 'establishmentLine.plan', 'starts.employee']),
        ]);
    }

    public function edit(RecruitmentRequest $tracker): View
    {
        Gate::authorize('create', JobOpening::class);

        return $this->form($tracker);
    }

    public function update(Request $request, RecruitmentRequest $tracker, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('create', JobOpening::class);

        return $this->save($request, $tracker, $activity);
    }

    public function recordStart(Request $request, RecruitmentRequest $tracker, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('create', JobOpening::class);
        $data = $request->validate([
            'employee_no' => ['required', 'string', 'max:255'],
            'started_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        DB::transaction(function () use ($data, $tracker, $request, $activity) {
            $item = RecruitmentRequest::query()->lockForUpdate()->findOrFail($tracker->id);
            $employee = Employee::query()->where('employee_no', EmployeeNumber::normalize($data['employee_no']))
                ->lockForUpdate()->first();
            if (! $employee || $employee->project_id !== $item->project_id
                || ($item->province_id && $employee->province_id !== $item->province_id)
                || ($item->job_title_id && $employee->job_title_id !== $item->job_title_id)
                || $employee->employmentStatus?->code !== 'ACTIVE') {
                throw ValidationException::withMessages(['employee_no' => 'Choose an active employee matching the request’s project and any specified province or job title.']);
            }
            if ($item->starts()->where('employee_id', $employee->id)->exists()
                || RecruitmentRequestStart::where('employee_id', $employee->id)->where('started_on', $data['started_on'])->exists()) {
                throw ValidationException::withMessages(['employee_no' => 'This employee’s start has already been recorded.']);
            }
            $filled = $item->starts()->count();
            if (! in_array($item->status, ['Open', 'Closed'], true) || $filled >= $item->positions_requested) {
                throw ValidationException::withMessages(['employee_no' => 'This request cannot take any more starts in its current status.']);
            }

            $item->starts()->create([
                'employee_id' => $employee->id,
                'started_on' => $data['started_on'],
                'recorded_by' => $request->user()->id,
            ]);

            if ($filled + 1 === $item->positions_requested) {
                $item->update([
                    'status' => 'Closed',
                    'stage' => 'Filled',
                    'completed_on' => $item->completed_on ?? $item->starts()->max('started_on'),
                    'updated_by' => $request->user()->id,
                ]);
            }

            $activity->log('recruitment_start_recorded', 'Recorded a confirmed start against '.$item->reference_no.'.', $item, [
                'employee_id' => $employee->id,
                'started_on' => $data['started_on'],
            ], $request->user());
        });

        return back()->with('success', 'Employee start recorded.');
    }

    private function form(RecruitmentRequest $item): View
    {
        return view('recruitment.tracker.form', [
            'item' => $item,
            'statuses' => self::STATUSES,
            'projects' => Project::where('is_active', true)->orderBy('name')->get(),
            'provinces' => Province::where('is_active', true)->orderBy('name')->get(),
            'jobTitles' => JobTitle::where('is_active', true)->orderBy('name')->get(),
            'hrUsers' => User::where('is_active', true)
                ->whereHas('role', fn (Builder $query) => $query->whereIn('name', ['HR Manager', 'HR Officer']))->orderBy('name')->get(),
            'openings' => JobOpening::query()->orderByDesc('id')->get(['id', 'reference_no', 'title']),
            'lines' => StaffEstablishmentLine::query()->with(['plan.project', 'jobTitle', 'province', 'district'])
                ->whereHas('plan', fn (Builder $query) => $query->where('status', 'approved'))->get(),
        ]);
    }

    private function save(Request $request, RecruitmentRequest $item, ActivityLogger $activity): RedirectResponse
    {
        $rules = [
            'reference_no' => ['required', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'project_id' => ['required', Rule::exists('projects', 'id')->where('is_active', true)],
            'province_id' => ['nullable', 'exists:provinces,id'],
            'job_title_id' => ['nullable', 'exists:job_titles,id'],
            'staff_establishment_line_id' => ['nullable', 'exists:staff_establishment_lines,id'],
            'job_opening_id' => ['nullable', Rule::exists('job_openings', 'id')->whereNull('deleted_at'), Rule::unique('recruitment_requests')->ignore($item->id)],
            'assigned_hr_user_id' => ['nullable', 'exists:users,id'],
            'line_manager' => ['nullable', 'string', 'max:255'],
            'occupational_category' => ['nullable', 'string', 'max:255'],
            'contract_type' => ['nullable', 'string', 'max:255'],
            'positions_requested' => ['required', 'integer', 'min:1', 'max:65535'],
            'status' => ['required', Rule::in(self::STATUSES)],
            'stage' => ['nullable', 'string', 'max:255'],
            'approved_documents_received_on' => ['nullable', 'date_format:Y-m-d'],
            'advertised_on' => ['nullable', 'date_format:Y-m-d'],
            'completed_on' => ['nullable', 'date_format:Y-m-d'],
            'milestones' => ['nullable', 'array:'.implode(',', array_keys(RecruitmentRequest::MILESTONE_DATES + RecruitmentRequest::MILESTONE_TEXT))],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
        if ($request->filled('approved_documents_received_on')) {
            $rules['advertised_on'][] = 'after_or_equal:approved_documents_received_on';
            $rules['completed_on'][] = 'after_or_equal:approved_documents_received_on';
        }
        if ($request->filled('advertised_on')) {
            $rules['completed_on'][] = 'after_or_equal:advertised_on';
        }
        foreach (RecruitmentRequest::MILESTONE_DATES as $key => $label) {
            $rules['milestones.'.$key] = ['nullable', 'date_format:Y-m-d'];
        }
        foreach (RecruitmentRequest::MILESTONE_TEXT as $key => $label) {
            $rules['milestones.'.$key] = ['nullable', 'string', 'max:255'];
        }
        $data = $request->validate($rules);
        if ($request->filled('assigned_hr_user_id')
            && ! User::whereKey($data['assigned_hr_user_id'])->where('is_active', true)
                ->whereHas('role', fn (Builder $query) => $query->whereIn('name', ['HR Manager', 'HR Officer']))->exists()) {
            throw ValidationException::withMessages(['assigned_hr_user_id' => 'Select an active HR Manager or HR Officer.']);
        }
        if ($request->filled('staff_establishment_line_id')) {
            $line = StaffEstablishmentLine::with('plan')->findOrFail($data['staff_establishment_line_id']);
            if ($line->plan?->status !== 'approved' || $line->plan->project_id !== $request->integer('project_id')
                || $line->job_title_id !== $request->integer('job_title_id')
                || ($line->province_id && $line->province_id !== $request->integer('province_id'))) {
                throw ValidationException::withMessages(['staff_establishment_line_id' => 'Select an approved establishment line matching this project, job title and province.']);
            }
        }
        if ($request->filled('job_opening_id')) {
            $opening = JobOpening::findOrFail($data['job_opening_id']);
            if ($opening->project_id !== $request->integer('project_id')
                || ($request->filled('job_title_id') && $opening->job_title_id !== $request->integer('job_title_id'))) {
                throw ValidationException::withMessages(['job_opening_id' => 'Select an opening matching this project and job title.']);
            }
        }
        if (! in_array($data['status'], ['Closed', 'Cancelled'], true)) {
            $data['completed_on'] = null;
        }

        DB::transaction(function () use ($request, $item, $data, $activity) {
            $isNew = ! $item->exists;
            $record = $isNew ? $item : RecruitmentRequest::query()->lockForUpdate()->findOrFail($item->id);
            if ($record->exists && $record->starts()->count() > $data['positions_requested']) {
                throw ValidationException::withMessages(['positions_requested' => 'Positions requested cannot be fewer than recorded starts.']);
            }
            if ($isNew) {
                $record->created_by = $request->user()->id;
            }
            $record->fill($data + ['updated_by' => $request->user()->id]);
            $changes = $record->getDirty();
            $tracked = array_intersect_key($changes, array_flip([
                'status', 'stage', 'project_id', 'positions_requested', 'assigned_hr_user_id',
                'job_opening_id', 'staff_establishment_line_id',
            ]));
            $transitions = [];
            foreach ($tracked as $field => $value) {
                $transitions[$field] = ['from' => $record->getOriginal($field), 'to' => $value];
            }
            $record->save();
            $activity->log($isNew ? 'recruitment_request_created' : 'recruitment_request_updated',
                'Saved recruitment request '.$record->reference_no.'.', $record, [
                    'changed_fields' => array_keys($changes),
                    'transitions' => $transitions,
                ], $request->user());
        });

        return redirect()->route('recruitment.tracker.show', $item)->with('success', 'Recruitment request saved.');
    }
}

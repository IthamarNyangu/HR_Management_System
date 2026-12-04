<?php

namespace App\Http\Controllers\Recruitment;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreJobOpeningRequest;
use App\Http\Requests\UpdateJobOpeningRequest;
use App\Mail\JobOpeningReadvertisedMail;
use App\Models\Department;
use App\Models\District;
use App\Models\EmploymentType;
use App\Models\Facility;
use App\Models\JobOpening;
use App\Models\JobOpeningReadvertisementNotification;
use App\Models\JobTitle;
use App\Models\Project;
use App\Models\Province;
use App\Models\RecruitmentInbox;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Recruitment\ExpiredJobOpeningCloser;
use App\Services\ReferenceNumberService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class JobOpeningController extends Controller
{
    public function dashboard(Request $request, ExpiredJobOpeningCloser $expiredJobCloser): View
    {
        Gate::authorize('viewAny', JobOpening::class);
        $expiredJobCloser->closeExpired();

        $jobs = JobOpening::query()->visibleTo($request->user());

        $cards = [
            ['label' => 'Open Jobs', 'value' => $this->openJobsQuery(clone $jobs)->count()],
            ['label' => 'External Jobs', 'value' => $this->openJobsQuery(clone $jobs)->whereIn('visibility', [JobOpening::VISIBILITY_EXTERNAL, JobOpening::VISIBILITY_BOTH])->count()],
            ['label' => 'Internal Jobs', 'value' => $this->openJobsQuery(clone $jobs)->whereIn('visibility', [JobOpening::VISIBILITY_INTERNAL, JobOpening::VISIBILITY_BOTH])->count()],
            ['label' => 'Closing Soon', 'value' => (clone $jobs)->where('status', JobOpening::STATUS_PUBLISHED)->whereBetween('closing_date', [today(), today()->addDays(14)])->count()],
            ['label' => 'Closed Recently', 'value' => (clone $jobs)->where('status', JobOpening::STATUS_CLOSED)->where('closed_at', '>=', now()->subMonths(3))->count()],
        ];

        $latestJobs = JobOpening::query()
            ->visibleTo($request->user())
            ->with(['department', 'province', 'provinces'])
            ->latest()
            ->take(5)
            ->get();

        return view('recruitment.index', compact('cards', 'latestJobs'));
    }

    public function index(Request $request, ExpiredJobOpeningCloser $expiredJobCloser): View
    {
        Gate::authorize('viewAny', JobOpening::class);
        $expiredJobCloser->closeExpired();

        $perPage = (int) $request->input('per_page', 10);
        $perPage = in_array($perPage, [5, 10, 25, 50], true) ? $perPage : 10;

        $jobOpenings = JobOpening::query()
            ->with(['department', 'project', 'province', 'provinces', 'district', 'facility', 'jobTitle', 'employmentType'])
            ->visibleTo($request->user())
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search');

                $query->where(function ($query) use ($search) {
                    $query->where('reference_no', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhere('summary', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('visibility'), fn ($query) => $query->where('visibility', $request->string('visibility')))
            ->when($request->filled('province_id'), function ($query) use ($request) {
                $provinceId = $request->integer('province_id');

                $query->where(function ($query) use ($provinceId) {
                    $query->whereHas('provinces', fn ($query) => $query->whereKey($provinceId))
                        ->orWhere('province_id', $provinceId);
                });
            })
            ->when($request->filled('department_id'), fn ($query) => $query->where('department_id', $request->integer('department_id')))
            ->when($request->filled('project_id'), fn ($query) => $query->where('project_id', $request->integer('project_id')))
            ->when($request->filled('closing_from'), fn ($query) => $query->whereDate('closing_date', '>=', $request->date('closing_from')))
            ->when($request->filled('closing_to'), fn ($query) => $query->whereDate('closing_date', '<=', $request->date('closing_to')))
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        return view('recruitment.job-openings.index', $this->formData($request) + compact('jobOpenings', 'perPage'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', JobOpening::class);

        $jobOpening = new JobOpening([
            'status' => JobOpening::STATUS_DRAFT,
            'visibility' => JobOpening::VISIBILITY_INTERNAL,
            'province_id' => $request->user()->hasRole('HR Officer') ? $request->user()->province_id : null,
            'opening_date' => now()->toDateString(),
            'closing_date' => now()->addWeeks(2)->toDateString(),
            'number_of_positions' => 1,
            'show_number_of_positions' => true,
        ]);

        $prefillJobTitleId = $request->integer('job_title_id') ?: null;
        $prefillProjectId = $request->integer('project_id') ?: null;
        $prefillProvinceId = $request->integer('province_id') ?: null;

        if ($prefillJobTitleId && JobTitle::whereKey($prefillJobTitleId)->exists()) {
            $jobOpening->job_title_id = $prefillJobTitleId;
        }

        if ($prefillProjectId && Project::whereKey($prefillProjectId)->exists()) {
            $jobOpening->project_id = $prefillProjectId;
        }

        if (! $request->user()->hasRole('HR Officer') && $prefillProvinceId && Province::whereKey($prefillProvinceId)->exists()) {
            $jobOpening->province_id = $prefillProvinceId;
        }

        if ($request->integer('number_of_positions') > 0) {
            $jobOpening->number_of_positions = $request->integer('number_of_positions');
        }

        return view('recruitment.job-openings.create', $this->formData($request) + compact('jobOpening'));
    }

    public function store(
        StoreJobOpeningRequest $request,
        ReferenceNumberService $referenceNumbers,
        ActivityLogger $activity,
    ): RedirectResponse {
        $jobOpening = DB::transaction(function () use ($request, $referenceNumbers) {
            $data = $this->jobOpeningData($request->validated());
            $data['reference_no'] = $referenceNumbers->generateRtczVacancyNumber();
            $data['slug'] = $this->uniqueSlug($data['title'], $data['reference_no']);
            $data['created_by'] = $request->user()->id;
            $data['updated_by'] = $request->user()->id;

            if ($request->user()->hasRole('HR Officer')) {
                $data['province_id'] = $request->user()->province_id;
            }

            $jobOpening = JobOpening::create($data);
            $jobOpening->provinces()->sync($request->input('province_ids', []));

            return $jobOpening;
        });

        $activity->log(
            'job_opening_created',
            "{$request->user()->name} created job opening {$jobOpening->reference_no}.",
            $jobOpening,
            user: $request->user(),
            request: $request,
        );

        return redirect()->route('recruitment.job-openings.show', $jobOpening)->with('success', 'Job opening created successfully.');
    }

    public function show(JobOpening $jobOpening, ExpiredJobOpeningCloser $expiredJobCloser): View
    {
        Gate::authorize('view', $jobOpening);
        $expiredJobCloser->closeExpired();
        $jobOpening->refresh();

        $jobOpening->load($this->relations());

        $previousApplicantNoticeCount = $jobOpening->status === JobOpening::STATUS_PUBLISHED
            && $jobOpening->advertisement_round > 1
            ? $jobOpening->previousApplicantsForCurrentRound()->distinct()->count('email')
            : 0;

        return view('recruitment.job-openings.show', compact('jobOpening', 'previousApplicantNoticeCount'));
    }

    public function downloadAnnouncementPdf(JobOpening $jobOpening): Response
    {
        Gate::authorize('view', $jobOpening);

        $jobOpening->load($this->relations());

        $pdf = Pdf::loadView('recruitment.job-openings.pdf', [
            'jobOpening' => $jobOpening,
            'generatedAt' => now(),
        ])->setPaper('a4');

        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $font = $dompdf->getFontMetrics()->get_font('Helvetica', 'normal');

        $dompdf->getCanvas()->page_text(38, 804, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 9, [0.42, 0.45, 0.50]);

        return $pdf->download(str($jobOpening->vacancy_announcement_title)->slug()->append('-')->append(now()->format('Ymd-His'))->append('.pdf')->toString());
    }

    public function edit(Request $request, JobOpening $jobOpening): View
    {
        Gate::authorize('update', $jobOpening);

        return view('recruitment.job-openings.edit', $this->formData($request) + compact('jobOpening'));
    }

    public function update(UpdateJobOpeningRequest $request, JobOpening $jobOpening, ActivityLogger $activity): RedirectResponse
    {
        $data = $this->jobOpeningData($request->validated());
        $data['updated_by'] = $request->user()->id;

        if ($request->user()->hasRole('HR Officer')) {
            $data['province_id'] = $request->user()->province_id;
        }

        DB::transaction(function () use ($jobOpening, $data, $request): void {
            $jobOpening->update($data);
            $jobOpening->provinces()->sync($request->input('province_ids', []));
        });

        $activity->log(
            'job_opening_updated',
            "{$request->user()->name} updated job opening {$jobOpening->reference_no}.",
            $jobOpening,
            user: $request->user(),
            request: $request,
        );

        return redirect()->route('recruitment.job-openings.show', $jobOpening)->with('success', 'Job opening updated successfully.');
    }

    public function publish(Request $request, JobOpening $jobOpening, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('publish', $jobOpening);

        if ($jobOpening->status === JobOpening::STATUS_CANCELLED) {
            return back()->with('error', 'Prepare this cancelled recruitment for re-advertising, update its dates, then publish it.');
        }

        if ($jobOpening->closing_date?->isBefore(today())) {
            return back()->with('error', 'Update the closing date to today or a future date before publishing this recruitment.');
        }

        $assignedHr = $jobOpening->assignedHrUser;
        $hasEligibleAssignee = $assignedHr?->is_active
            && in_array($assignedHr->role?->name, ['HR Manager', 'HR Officer'], true);

        if ($jobOpening->is_external && (! $hasEligibleAssignee || ! $jobOpening->recruitmentInbox?->is_active)) {
            return back()->with('error', 'Assign an active HR person and active recruitment inbox before publishing an external vacancy.');
        }

        $jobOpening->update([
            'status' => JobOpening::STATUS_PUBLISHED,
            'published_at' => now(),
            'closed_at' => null,
            'updated_by' => $request->user()->id,
        ]);

        $activity->log('job_opening_published', "{$request->user()->name} published job opening {$jobOpening->reference_no}.", $jobOpening, user: $request->user(), request: $request);

        return back()->with('success', 'Job opening published successfully.');
    }

    public function close(Request $request, JobOpening $jobOpening, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('close', $jobOpening);

        $jobOpening->update([
            'status' => JobOpening::STATUS_CLOSED,
            'closed_at' => now(),
            'updated_by' => $request->user()->id,
        ]);

        $activity->log('job_opening_closed', "{$request->user()->name} closed job opening {$jobOpening->reference_no}.", $jobOpening, user: $request->user(), request: $request);

        return back()->with('success', 'Recruitment closed successfully.');
    }

    public function cancel(Request $request, JobOpening $jobOpening, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('cancel', $jobOpening);

        $jobOpening->update([
            'status' => JobOpening::STATUS_CANCELLED,
            'updated_by' => $request->user()->id,
        ]);

        $activity->log('job_opening_cancelled', "{$request->user()->name} cancelled job opening {$jobOpening->reference_no}.", $jobOpening, user: $request->user(), request: $request);

        return back()->with('success', 'Recruitment cancelled. The vacancy and its applications remain available for review or re-advertising.');
    }

    public function prepareForReadvertising(Request $request, JobOpening $jobOpening, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('update', $jobOpening);

        $isExpiredPublished = $jobOpening->status === JobOpening::STATUS_PUBLISHED
            && $jobOpening->closing_date?->isPast()
            && ! $jobOpening->closing_date?->isToday();

        if (! in_array($jobOpening->status, [JobOpening::STATUS_CANCELLED, JobOpening::STATUS_CLOSED], true) && ! $isExpiredPublished) {
            return back()->with('error', 'Only cancelled, closed, or expired recruitment can be prepared for re-advertising.');
        }

        $jobOpening->update([
            'status' => JobOpening::STATUS_DRAFT,
            'advertisement_round' => $jobOpening->advertisement_round + 1,
            'opening_date' => today(),
            'published_at' => null,
            'closed_at' => null,
            'updated_by' => $request->user()->id,
        ]);

        $activity->log(
            'job_opening_prepared_for_readvertising',
            "{$request->user()->name} prepared job opening {$jobOpening->reference_no} for re-advertising.",
            $jobOpening,
            [
                'advertisement_round' => $jobOpening->advertisement_round,
            ],
            user: $request->user(),
            request: $request,
        );

        return redirect()
            ->route('recruitment.job-openings.edit', $jobOpening)
            ->with('success', 'Recruitment is now a draft. Update the dates and any vacancy details, then publish it when ready.');
    }

    public function notifyPreviousApplicants(Request $request, JobOpening $jobOpening, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('update', $jobOpening);

        if ($jobOpening->status !== JobOpening::STATUS_PUBLISHED || $jobOpening->advertisement_round < 2) {
            return back()->with('error', 'Previous-applicant notices are available only after a re-advertised recruitment is published.');
        }

        $recipientGroups = $jobOpening->previousApplicantsForCurrentRound()
            ->latest('submitted_at')
            ->get()
            ->groupBy(fn ($application) => strtolower($application->email));

        if ($recipientGroups->isEmpty()) {
            return back()->with('info', 'There are no previous applicants waiting for a re-advertisement notice.');
        }

        $sent = 0;
        $failed = 0;

        foreach ($recipientGroups as $applications) {
            $application = $applications->first();

            try {
                Mail::to($application->email)->send(new JobOpeningReadvertisedMail($application, $jobOpening));

                foreach ($applications as $previousApplication) {
                    JobOpeningReadvertisementNotification::create([
                        'job_opening_id' => $jobOpening->id,
                        'job_application_id' => $previousApplication->id,
                        'advertisement_round' => $jobOpening->advertisement_round,
                        'recipient_email' => $application->email,
                        'sent_by' => $request->user()->id,
                        'sent_at' => now(),
                    ]);
                }

                $sent++;
            } catch (\Throwable $exception) {
                $failed++;

                Log::warning('Job re-advertisement notice email failed.', [
                    'job_opening_id' => $jobOpening->id,
                    'advertisement_round' => $jobOpening->advertisement_round,
                    'recipient_email' => $application->email,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($sent > 0) {
            $activity->log(
                'job_opening_readvertisement_notices_sent',
                "{$request->user()->name} sent {$sent} re-advertisement notice(s) for {$jobOpening->reference_no}.",
                $jobOpening,
                [
                    'advertisement_round' => $jobOpening->advertisement_round,
                    'recipient_count' => $sent,
                    'failed_count' => $failed,
                ],
                user: $request->user(),
                request: $request,
            );
        }

        $message = $sent > 0
            ? "Re-advertisement notice sent to {$sent} previous applicant(s)."
            : 'No re-advertisement notices could be sent. Please check the mail configuration and try again.';

        if ($failed > 0 && $sent > 0) {
            $message .= " {$failed} email(s) could not be sent.";
        }

        return back()->with($sent > 0 ? 'success' : 'error', $message);
    }

    public function archive(Request $request, JobOpening $jobOpening, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('archive', $jobOpening);

        $jobOpening->update(['archived_by' => $request->user()->id]);
        $jobOpening->delete();

        $activity->log('job_opening_archived', "{$request->user()->name} archived job opening {$jobOpening->reference_no}.", $jobOpening, user: $request->user(), request: $request);

        return redirect()->route('recruitment.job-openings.index')->with('success', 'Job opening archived successfully.');
    }

    public function archived(Request $request): View
    {
        Gate::authorize('viewAny', JobOpening::class);

        $jobOpenings = JobOpening::onlyTrashed()
            ->with(['department', 'province', 'provinces', 'archivedBy'])
            ->visibleTo($request->user())
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search');

                $query->where('reference_no', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%");
            })
            ->latest('deleted_at')
            ->paginate(10)
            ->withQueryString();

        return view('recruitment.job-openings.archived', compact('jobOpenings'));
    }

    public function restore(Request $request, int $id, ActivityLogger $activity): RedirectResponse
    {
        $jobOpening = JobOpening::withTrashed()->findOrFail($id);

        Gate::authorize('restore', $jobOpening);

        $jobOpening->restore();
        $jobOpening->update([
            'archived_by' => null,
            'updated_by' => $request->user()->id,
        ]);

        $activity->log('job_opening_restored', "{$request->user()->name} restored job opening {$jobOpening->reference_no}.", $jobOpening, user: $request->user(), request: $request);

        return redirect()->route('recruitment.job-openings.show', $jobOpening)->with('success', 'Job opening restored successfully.');
    }

    private function uniqueSlug(string $title, string $referenceNo): string
    {
        $base = Str::slug($title.' '.$referenceNo);
        $slug = $base;
        $suffix = 2;

        while (JobOpening::withTrashed()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }

    /**
     * @return array<string>
     */
    private function relations(): array
    {
        return [
            'jobTitle',
            'project',
            'department',
            'province',
            'provinces',
            'district',
            'facility',
            'employmentType',
            'reportingToJobTitle',
            'createdBy',
            'updatedBy',
            'archivedBy',
            'assignedHrUser',
            'recruitmentInbox',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(Request $request): array
    {
        $user = $request->user();

        return [
            'provinces' => Province::where('is_active', true)
                ->when($user->hasRole('HR Officer'), fn ($query) => $query->whereKey($user->province_id))
                ->orderBy('name')
                ->get(),
            'districts' => District::with('province')->where('is_active', true)->orderBy('name')->get(),
            'facilities' => Facility::with('district')->where('is_active', true)->orderBy('name')->get(),
            'projects' => Project::where('is_active', true)->orderBy('name')->get(),
            'departments' => Department::where('is_active', true)->orderBy('name')->get(),
            'jobTitles' => JobTitle::where('is_active', true)->orderBy('name')->get(),
            'employmentTypes' => EmploymentType::where('is_active', true)->orderBy('name')->get(),
            'statuses' => JobOpening::STATUSES,
            'visibilities' => JobOpening::VISIBILITIES,
            'hrPersonnel' => User::query()
                ->where('is_active', true)
                ->whereHas('role', fn ($query) => $query->whereIn('name', ['HR Manager', 'HR Officer']))
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role_id']),
            'recruitmentInboxes' => RecruitmentInbox::query()
                ->where(function ($query) use ($request) {
                    $query->where('is_active', true);

                    if ($request->route('job_opening') instanceof JobOpening) {
                        $query->orWhereKey($request->route('job_opening')->recruitment_inbox_id);
                    }
                })
                ->orderBy('name')
                ->get(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function jobOpeningData(array $data): array
    {
        foreach ([
            'job_title_id',
            'project_id',
            'department_id',
            'province_id',
            'district_id',
            'facility_id',
            'employment_type_id',
            'number_of_positions',
            'contract_duration',
            'job_grade',
            'reporting_to_job_title_id',
            'summary',
            'location_details',
            'internal_notes',
            'assigned_hr_user_id',
            'recruitment_inbox_id',
        ] as $field) {
            if (array_key_exists($field, $data) && blank($data[$field])) {
                $data[$field] = null;
            }
        }

        $data['show_number_of_positions'] = (bool) ($data['show_number_of_positions'] ?? false);
        $data['reporting_to_tba'] = (bool) ($data['reporting_to_tba'] ?? false);

        return Arr::only($data, [
            'reference_no',
            'slug',
            'title',
            'job_title_id',
            'project_id',
            'department_id',
            'province_id',
            'district_id',
            'facility_id',
            'employment_type_id',
            'visibility',
            'status',
            'number_of_positions',
            'show_number_of_positions',
            'contract_duration',
            'job_grade',
            'reporting_to_job_title_id',
            'reporting_to_tba',
            'opening_date',
            'closing_date',
            'summary',
            'description',
            'responsibilities',
            'requirements',
            'qualifications',
            'experience_required',
            'contract_details',
            'work_level',
            'location_details',
            'application_instructions',
            'assigned_hr_user_id',
            'recruitment_inbox_id',
            'internal_notes',
            'published_at',
            'closed_at',
            'created_by',
            'updated_by',
            'archived_by',
        ]);
    }

    private function openJobsQuery($query)
    {
        return $query
            ->where('status', JobOpening::STATUS_PUBLISHED)
            ->whereDate('closing_date', '>=', today());
    }
}

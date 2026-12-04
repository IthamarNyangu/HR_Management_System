<p>Hello {{ $application->jobOpening?->assignedHrUser?->name ?? 'HR Team' }},</p>

<p>A new application has been submitted for <strong>{{ $application->jobOpening?->title }}</strong>.</p>

<p>
    Application: {{ $application->reference_no }}<br>
    Applicant: {{ $application->full_name }}<br>
    Submitted: {{ $application->submitted_at?->format('d M Y H:i') }}
</p>

<p><a href="{{ route('recruitment.applications.show', $application) }}">Review this application in HRMS</a></p>

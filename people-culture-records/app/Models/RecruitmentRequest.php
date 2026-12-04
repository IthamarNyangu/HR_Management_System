<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecruitmentRequest extends Model
{
    public const STATUSES = ['draft', 'open', 'on_hold', 'closed', 'cancelled'];

    public const STAGES = [
        'Approval', 'Advertising', 'Longlisting', 'Shortlisting', 'Interview',
        'Assessment', 'Selection', 'Reference checks', 'Offer', 'Awaiting start', 'Filled',
    ];

    public const MILESTONE_DATES = [
        'advert_closed_on' => 'Advert Closed',
        'advert_closed_on' => 'Advert closed',
        'shortlist_sent_on' => 'Shortlist sent',
        'shortlist_received_on' => 'Shortlist received',
        'interviewed_on' => 'Interviews held',
        'selected_on' => 'Successful candidate identified',
        'offer_decided_on' => 'Offer accepted or declined on',
    ];

    public const MILESTONE_TEXT = [
        'background_checks' => 'Background checks',
        'offer_decision' => 'Offer decision',
        'assessments_used' => 'Assessments used',
        'recruitment_channels' => 'Recruitment channels',
    ];

    protected $fillable = [
        'reference_no', 'title', 'project_id', 'province_id', 'job_title_id',
        'staff_establishment_line_id', 'job_opening_id', 'assigned_hr_user_id',
        'legacy_hr_name', 'line_manager', 'occupational_category', 'contract_type',
        'positions_requested', 'status', 'stage', 'approved_documents_received_on',
        'advertised_on', 'completed_on', 'milestones', 'notes', 'source_grant',
        'source_file', 'source_row', 'source_key', 'source_stage', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'approved_documents_received_on' => 'date',
            'advertised_on' => 'date',
            'completed_on' => 'date',
            'milestones' => 'array',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    public function assignedHrUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_hr_user_id');
    }

    public function establishmentLine(): BelongsTo
    {
        return $this->belongsTo(StaffEstablishmentLine::class, 'staff_establishment_line_id');
    }

    public function jobOpening(): BelongsTo
    {
        return $this->belongsTo(JobOpening::class);
    }

    public function starts(): HasMany
    {
        return $this->hasMany(RecruitmentRequestStart::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAdmin() || $user->isHrManager()) {
            return $query;
        }

        if (! $user->province_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('province_id', $user->province_id);
    }
}

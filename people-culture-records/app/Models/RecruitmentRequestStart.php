<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecruitmentRequestStart extends Model
{
    protected $fillable = ['employee_id', 'started_on', 'recorded_by'];

    protected function casts(): array
    {
        return ['started_on' => 'date'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }
}

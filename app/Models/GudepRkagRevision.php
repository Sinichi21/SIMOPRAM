<?php

namespace App\Models;

use Database\Factories\GudepRkagRevisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GudepRkagRevision extends Model
{
    /** @use HasFactory<GudepRkagRevisionFactory> */
    use HasFactory;

    protected $fillable = [
        'version', 'status', 'entries', 'planned_income', 'planned_expense', 'notes', 'reason',
        'review_notes', 'created_by', 'submitted_by', 'submitted_at', 'approved_by', 'approved_name', 'approved_at',
        'report_verification_id',
    ];

    protected function casts(): array
    {
        return ['entries' => 'array', 'approved_at' => 'datetime', 'submitted_at' => 'datetime'];
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rkag(): BelongsTo
    {
        return $this->belongsTo(GudepRkag::class, 'gudep_rkag_id');
    }

    public function officialDocument(): BelongsTo
    {
        return $this->belongsTo(ReportVerification::class, 'report_verification_id');
    }
}

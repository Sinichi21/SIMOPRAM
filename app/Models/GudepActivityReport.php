<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Database\Factories\GudepActivityReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GudepActivityReport extends Model
{
    /** @use HasFactory<GudepActivityReportFactory> */
    use BelongsToSchool, HasFactory;

    protected $fillable = [
        'school_id', 'scout_group_id', 'activity_id', 'subactivity_ids', 'financial_report_id', 'supersedes_id', 'version',
        'template', 'template_name', 'role', 'status', 'sections', 'source_data', 'synced_at', 'snapshot', 'finance_exception',
        'revision_reason', 'review_notes', 'created_by', 'submitted_by', 'submitted_at', 'approved_by',
        'approved_at', 'report_verification_id',
    ];

    protected function casts(): array
    {
        return ['sections' => 'array', 'source_data' => 'array', 'snapshot' => 'array', 'subactivity_ids' => 'array', 'synced_at' => 'datetime', 'submitted_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function scoutGroup(): BelongsTo
    {
        return $this->belongsTo(ScoutGroup::class);
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function officialDocument(): BelongsTo
    {
        return $this->belongsTo(ReportVerification::class, 'report_verification_id');
    }
}

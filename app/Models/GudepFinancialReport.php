<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Database\Factories\GudepFinancialReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GudepFinancialReport extends Model
{
    /** @use HasFactory<GudepFinancialReportFactory> */
    use BelongsToSchool, HasFactory;

    public const KINDS = ['activity' => 'Kegiatan', 'month' => 'Bulanan', 'semester' => 'Semester', 'year' => 'Tahun pelajaran', 'custom' => 'Rentang tanggal'];

    protected $fillable = [
        'school_id', 'scout_group_id', 'academic_year_id', 'semester_id', 'activity_id', 'subactivity_ids', 'include_parent_activity', 'root_id', 'supersedes_id',
        'kind', 'starts_on', 'ends_on', 'category', 'funding_source', 'version', 'status', 'notes', 'review_notes', 'revision_reason',
        'snapshot', 'created_by', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'report_verification_id',
    ];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'snapshot' => 'array',
            'subactivity_ids' => 'array', 'include_parent_activity' => 'boolean'];
    }

    public function scoutGroup(): BelongsTo
    {
        return $this->belongsTo(ScoutGroup::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function officialDocument(): BelongsTo
    {
        return $this->belongsTo(ReportVerification::class, 'report_verification_id');
    }

    public function title(): string
    {
        return 'LPJ Keuangan '.($this->snapshot['activity'] ?? $this->activity?->title ?? self::KINDS[$this->kind]);
    }
}

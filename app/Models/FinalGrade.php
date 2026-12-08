<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinalGrade extends Model
{
    use BelongsToSchool;

    protected $fillable = [
        'assessment_config_id',
        'student_id',
        'final_score',
        'letter_grade',
        'description',
        'manual_description',
        'attendance_source_version',
        'assessment_config_signature',
        'calculated_at',
        'calculated_by',
    ];

    protected function casts(): array
    {
        return [
            'final_score' => 'float',
            'attendance_source_version' => 'integer',
            'calculated_at' => 'datetime',
            'finalized_at' => 'datetime',
        ];
    }

    public function getDescriptionAttribute(?string $value): ?string
    {
        return $this->attributes['manual_description'] ?? $value;
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(
            AssessmentConfig::class,
            'assessment_config_id'
        );
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(
            Student::class
        );
    }

    public function calculatedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'calculated_by'
        );
    }
}

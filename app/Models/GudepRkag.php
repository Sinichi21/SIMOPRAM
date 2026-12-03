<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Database\Factories\GudepRkagFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class GudepRkag extends Model
{
    /** @use HasFactory<GudepRkagFactory> */
    use BelongsToSchool, HasFactory;

    protected $fillable = [
        'school_id', 'scout_group_id', 'academic_year_id', 'semester_id',
        'scout_level_id', 'gudep_formation_id', 'budget_year', 'warning_percent', 'title',
    ];

    public function revisions(): HasMany
    {
        return $this->hasMany(GudepRkagRevision::class);
    }

    public function latestRevision(): HasOne
    {
        return $this->hasOne(GudepRkagRevision::class)->ofMany('version', 'max');
    }

    public function approvedRevision(): HasOne
    {
        return $this->hasOne(GudepRkagRevision::class)->ofMany(['version' => 'max'], fn ($query) => $query->where('status', 'approved'));
    }

    public function scoutGroup(): BelongsTo
    {
        return $this->belongsTo(ScoutGroup::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }
}

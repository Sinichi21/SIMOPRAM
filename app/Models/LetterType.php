<?php

namespace App\Models;

use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LetterType extends Model
{
    protected $fillable = ['school_id', 'code', 'name', 'description', 'is_active', 'sort_order'];

    protected static function booted(): void
    {
        static::addGlobalScope('school', function (Builder $query): void {
            $query->where(fn (Builder $scope): Builder => self::visibleScope($scope, app(SchoolContext::class)->id()));
        });

        static::deleting(function (self $type): void {
            abort_if($type->letters()->withoutGlobalScope('school')->exists()
                || $type->templates()->withoutGlobalScope('school')->exists()
                || $type->registeredDocuments()->exists(), 409, 'Jenis dokumen sudah digunakan.');
        });
    }

    public function scopeVisibleTo(Builder $query, ?int $schoolId): Builder
    {
        return $query->withoutGlobalScope('school')
            ->where(fn (Builder $scope): Builder => self::visibleScope($scope, $schoolId));
    }

    private static function visibleScope(Builder $query, ?int $schoolId): Builder
    {
        return $query->whereNull('letter_types.school_id')
            ->when($schoolId !== null, fn (Builder $scope): Builder => $scope->orWhere('letter_types.school_id', $schoolId));
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function letters(): HasMany
    {
        return $this->hasMany(Letter::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(LetterTemplate::class);
    }

    public function registeredDocuments(): HasMany
    {
        return $this->hasMany(ReportVerification::class);
    }
}

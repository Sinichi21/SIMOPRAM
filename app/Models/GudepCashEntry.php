<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class GudepCashEntry extends Model
{
    use BelongsToSchool;

    protected $fillable = [
        'school_id', 'scout_group_id', 'academic_year_id',
        'activity_id', 'inventory_item_id', 'direction', 'category', 'funding_source',
        'occurred_at', 'description', 'amount', 'reference_number',
        'notes', 'status', 'created_by', 'posted_by', 'posted_at',
        'reversal_of_id', 'reversal_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'occurred_at' => 'date',
            'posted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GudepCashEntry, $this> */
    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    /** @return HasMany<GudepCashEntry, $this> */
    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }

    /** @return HasMany<GudepCashEvidence, $this> */
    public function evidences(): HasMany
    {
        return $this->hasMany(GudepCashEvidence::class, 'gudep_cash_entry_id');
    }

    /** @return HasOne<GudepCashInventoryReceipt, $this> */
    public function inventoryReceipt(): HasOne
    {
        return $this->hasOne(GudepCashInventoryReceipt::class, 'gudep_cash_entry_id');
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    /** @return HasMany<GudepCashAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(GudepCashAllocation::class);
    }

    /** @param array<int, int> $activityIds */
    public function scopeForActivities(Builder $query, array $activityIds): Builder
    {
        return $query->where(fn (Builder $scope) => $scope->where(fn (Builder $direct) => $direct->whereIn('activity_id', $activityIds)
            ->whereRaw('gudep_cash_entries.amount > (SELECT COALESCE(SUM(a.amount), 0) FROM gudep_cash_allocations a WHERE a.gudep_cash_entry_id = gudep_cash_entries.id)'))
            ->orWhereHas('allocations', fn (Builder $allocation) => $allocation->whereIn('activity_id', $activityIds)));
    }

    public function amountForActivity(int $activityId): int
    {
        return $this->amountForActivities([$activityId]);
    }

    /** @param list<int> $activityIds */
    public function amountForActivities(array $activityIds): int
    {
        $allocation = $this->allocations->whereIn('activity_id', $activityIds)->sum('amount');
        $remainder = in_array((int) $this->activity_id, $activityIds, true) ? $this->amount - $this->allocations->sum('amount') : 0;

        return $allocation + $remainder;
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}

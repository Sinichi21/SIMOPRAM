<?php

namespace App\Models;

use Database\Factories\GudepCashAllocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GudepCashAllocation extends Model
{
    /** @use HasFactory<GudepCashAllocationFactory> */
    use HasFactory;

    protected $fillable = ['activity_id', 'amount', 'gudep_rkag_id', 'rkag_entry_key'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    public function cashEntry(): BelongsTo
    {
        return $this->belongsTo(GudepCashEntry::class, 'gudep_cash_entry_id');
    }
}

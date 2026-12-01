<?php

namespace App\Models;

use Database\Factories\DocumentBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentBatch extends Model
{
    /** @use HasFactory<DocumentBatchFactory> */
    use HasFactory;

    protected $fillable = ['school_id', 'created_by', 'code', 'title', 'mode', 'status'];

    /** @return HasMany<ReportVerification, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(ReportVerification::class);
    }
}

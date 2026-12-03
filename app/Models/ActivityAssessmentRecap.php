<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityAssessmentRecap extends Model
{
    protected $fillable = ['activity_id', 'school_id', 'name', 'description', 'configuration', 'snapshot', 'history', 'published_at'];

    protected function casts(): array
    {
        return ['configuration' => 'array', 'snapshot' => 'array', 'history' => 'array', 'published_at' => 'datetime',
            'public_visibility' => 'array', 'awards_visibility' => 'array', 'awards_published_at' => 'datetime'];
    }
}

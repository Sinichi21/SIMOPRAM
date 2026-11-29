<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BlogTerm extends Model
{
    use HasFactory;

    protected $guarded = ['id', 'school_id', 'scope_key'];

    protected static function booted(): void
    {
        static::saving(function (self $term): void {
            $term->scope_key = $term->school_id ?? 0;
        });
    }
}

<?php

namespace App\Models;

use App\Services\BlogService;
use App\Services\RichText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class BlogPost extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = ['id', 'school_id', 'scope_key', 'revision', 'status', 'published_at',
        'author_id', 'updated_by', 'published_by', 'featured_local', 'featured_global', 'image_path', 'inline_media', 'deleted_at'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'featured_local' => 'boolean', 'featured_global' => 'boolean', 'inline_media' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $post): void {
            $post->scope_key = $post->school_id ?? 0;
        });
    }

    public function scopeOwnedBy(Builder $query, ?int $schoolId): Builder
    {
        return $query->where('school_id', $schoolId);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereIn('status', ['published', 'scheduled'])->where('published_at', '<=', now());
    }

    public function isPublished(): bool
    {
        return in_array($this->status, ['published', 'scheduled'], true) && $this->published_at?->lte(now());
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BlogTerm::class, 'category_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(BlogTerm::class, 'blog_post_tag');
    }

    public function publications(): HasMany
    {
        return $this->hasMany(BlogPublication::class);
    }

    public function activePublication(): HasOne
    {
        return $this->hasOne(BlogPublication::class)->where('active_slot', 1);
    }

    public function latestPublication(): HasOne
    {
        return $this->hasOne(BlogPublication::class)->latestOfMany();
    }

    public function publicUrl(): string
    {
        return $this->school_id
            ? route('blog.school.show', [$this->school->slug, $this->slug])
            : route('blog.show', $this->slug);
    }

    public function summary(int $limit = 160, bool $seo = false): string
    {
        $content = ($seo ? $this->seo_description : null) ?: $this->excerpt ?: $this->content;

        return RichText::excerpt(preg_replace(BlogService::INLINE_MARKER, '', $content), $limit);
    }
}

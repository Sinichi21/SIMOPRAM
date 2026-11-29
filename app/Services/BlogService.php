<?php

namespace App\Services;

use App\Models\BlogPost;
use App\Models\BlogPublication;
use App\Models\BlogTerm;
use App\Models\School;
use App\Models\User;
use App\Notifications\BlogModeration;
use App\Policies\BlogPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class BlogService
{
    public const INLINE_MARKER = '~<p>\[\[gambar:([a-f0-9-]{36})\]\]</p>~';

    public function __construct(private BlogPolicy $policy, private ActivityLogger $logger) {}

    public function authorize(User $user, ?int $schoolId, string $action): void
    {
        abort_unless($this->policy->allows($user, $schoolId, $action), 403);
    }

    public function settings(?int $schoolId): object
    {
        return DB::table('blog_settings')->where('scope_key', $schoolId ?? 0)->first() ?? (object) [
            'enabled' => true, 'show_landing' => true, 'landing_limit' => 6, 'page_size' => 12,
            'title' => $schoolId ? 'Berita & Kegiatan Gugus Depan' : 'Berita & Artikel',
            'description' => $schoolId ? 'Informasi dan cerita kegiatan dari Gugus Depan kami.' : 'Informasi, inspirasi, dan cerita kepramukaan dari SIMPRAM dan berbagai Gugus Depan.',
        ];
    }

    public function saveSettings(User $user, ?int $schoolId, array $input): void
    {
        $this->authorize($user, $schoolId, 'manage_settings');
        $data = validator($input, [
            'title' => ['required', 'string', 'max:180'], 'description' => ['nullable', 'string', 'max:500'],
            'enabled' => ['required', 'boolean'], 'show_landing' => ['required', 'boolean'],
            'landing_limit' => ['required', 'integer', 'between:1,6'], 'page_size' => ['required', 'integer', 'between:6,24'],
        ])->validate();
        DB::transaction(function () use ($data, $schoolId, $user): void {
            DB::table('blog_settings')->upsert([['scope_key' => $schoolId ?? 0, 'school_id' => $schoolId] + $data], ['scope_key'], array_keys($data));
            $this->logger->record('blog', 'updated', $schoolId ? School::find($schoolId) : null,
                new: ['enabled' => $data['enabled']], actor: $user, description: 'Mengubah pengaturan blog');
        });
    }

    public function publicPosts(?int $schoolId): Builder
    {
        $query = $this->eligible()->with(['school', 'category']);
        if (! $this->settings($schoolId)->enabled) {
            return $query->whereRaw('1 = 0');
        }
        if ($schoolId !== null) {
            return $query->ownedBy($schoolId)->orderByDesc('featured_local')->orderByDesc('published_at')->orderByDesc('id');
        }

        $approvalDate = BlogPublication::query()->select('approved_at')->whereColumn('blog_post_id', 'blog_posts.id')->where('active_slot', 1);

        return $query->where(function (Builder $scope): void {
            $scope->whereNull('school_id')->orWhereHas('activePublication', fn (Builder $approval) => $approval
                ->where('status', 'approved')->whereColumn('blog_publications.revision', 'blog_posts.revision'));
        })->orderByDesc('featured_global')
            ->orderByRaw('CASE WHEN school_id IS NULL THEN published_at ELSE ('.$approvalDate->toSql().') END DESC', $approvalDate->getBindings())
            ->orderByDesc('id');
    }

    public function eligible(): Builder
    {
        return BlogPost::query()->published()->where(function (Builder $query): void {
            $query->whereNull('school_id')->orWhere(function (Builder $tenant): void {
                $tenant->whereHas('school', fn (Builder $school) => $school->where('is_active', true))
                    ->whereNotExists(fn ($settings) => $settings->selectRaw('1')->from('blog_settings')
                        ->whereColumn('blog_settings.school_id', 'blog_posts.school_id')->where('enabled', false));
            });
        });
    }

    public function save(User $user, ?int $schoolId, ?int $id, array $input, ?UploadedFile $image, bool $removeImage): BlogPost
    {
        $this->authorize($user, $schoolId, $id ? 'update' : 'create');
        $scopeKey = $schoolId ?? 0;
        $slugSource = ($input['slug'] ?? '') ?: ($input['title'] ?? '');
        $data = validator(array_replace($input, [
            'slug' => is_string($slugSource) ? Str::slug($slugSource) : $slugSource,
            'category_id' => ($input['category_id'] ?? '') === '' ? null : $input['category_id'],
            'image' => $image,
        ]), [
            'title' => ['required', 'string', 'max:180'],
            'slug' => ['required', 'string', 'max:180', Rule::notIn(['kategori', 'tag', 'media', 'sitemap']),
                Rule::unique('blog_posts')->where('scope_key', $scopeKey)->ignore($id)],
            'excerpt' => ['nullable', 'string', 'max:500'],
            'content' => RichText::rules(20000, required: true),
            'category_id' => ['nullable', 'integer', Rule::exists('blog_terms', 'id')->where('scope_key', $scopeKey)->where('kind', 'category')->where('is_active', true)],
            'tags' => ['array', 'max:12'],
            'tags.*' => ['integer', 'distinct', Rule::exists('blog_terms', 'id')->where('scope_key', $scopeKey)->where('kind', 'tag')->where('is_active', true)],
            'image' => $this->imageRules(),
            'image_alt' => [$image ? 'required' : 'nullable', 'string', 'max:180'],
            'image_caption' => ['nullable', 'string', 'max:300'],
            'seo_title' => ['nullable', 'string', 'max:180'],
            'seo_description' => ['nullable', 'string', 'max:320'],
        ])->validate();
        $data['content'] = RichText::stored($data['content']);
        $tags = $data['tags'] ?? [];
        unset($data['tags'], $data['image']);

        $path = $image?->store('blog/'.$scopeKey, 'local');
        if ($image && ! $path) {
            throw ValidationException::withMessages(['image' => 'Gambar gagal disimpan.']);
        }

        try {
            return DB::transaction(function () use ($id, $schoolId, $user, $data, $tags, $path, $removeImage): BlogPost {
                $post = $id ? BlogPost::ownedBy($schoolId)->lockForUpdate()->findOrFail($id) : new BlogPost;
                $oldImage = $post->image_path;
                $post->fill($data);
                if (in_array($post->status, ['published', 'scheduled'], true)) {
                    $this->authorize($user, $schoolId, 'publish');
                }
                if (! $id) {
                    $post->forceFill(['school_id' => $schoolId, 'author_id' => $user->id, 'status' => 'draft', 'revision' => 1]);
                }
                preg_match_all(self::INLINE_MARKER, $post->content, $markers);
                $keep = array_intersect_key($post->inline_media ?? [], array_flip($markers[1]));
                if (count($keep) !== count(array_unique($markers[1]))) {
                    throw ValidationException::withMessages(['article.content' => 'Isi artikel merujuk gambar yang tidak dimiliki artikel ini.']);
                }
                $discard = array_diff_key($post->inline_media ?? [], $keep);
                if ($discard !== []) {
                    $post->inline_media = $keep;
                    DB::afterCommit(fn () => Storage::disk('local')->delete(array_column($discard, 'path')));
                }
                $post->forceFill(['updated_by' => $user->id, 'image_path' => $path ?: ($removeImage ? null : $oldImage)]);
                if ($id && $post->isDirty(['title', 'slug', 'excerpt', 'content', 'image_path', 'image_alt', 'image_caption', 'seo_title', 'seo_description', 'category_id'])) {
                    $post->revision++;
                    $this->endActive($post, $user, 'Isi artikel berubah. Versi baru memerlukan tinjauan global.');
                }
                $post->save();
                $post->tags()->sync($tags);
                if ($oldImage && $post->image_path !== $oldImage) {
                    DB::afterCommit(fn () => Storage::disk('local')->delete($oldImage));
                }
                $this->logger->record('blog', $id ? 'updated' : 'created', $post, actor: $user);

                return $post;
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
    }

    /** @return list<string> */
    private function imageRules(): array
    {
        return ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'];
    }

    public function attachImage(User $user, ?int $schoolId, int $id, UploadedFile $image, string $alt, string $caption): string
    {
        $this->authorize($user, $schoolId, 'update');
        validator(compact('image', 'alt', 'caption'), [
            'image' => ['required', ...$this->imageRules()], 'alt' => ['required', 'string', 'max:180'],
            'caption' => ['nullable', 'string', 'max:300'],
        ])->validate();
        $path = $image->store('blog/'.($schoolId ?? 0), 'local');
        if (! $path) {
            throw ValidationException::withMessages(['inlineImage' => 'Gambar gagal disimpan.']);
        }

        try {
            return DB::transaction(function () use ($schoolId, $id, $user, $path, $alt, $caption): string {
                $post = BlogPost::ownedBy($schoolId)->lockForUpdate()->findOrFail($id);
                $media = $post->inline_media ?? [];
                if (count($media) >= 12) {
                    throw ValidationException::withMessages(['inlineImage' => 'Satu artikel dapat memiliki maksimal 12 gambar isi.']);
                }
                $key = (string) Str::uuid();
                $media[$key] = ['path' => $path, 'alt' => $alt, 'caption' => $caption];
                $post->inline_media = $media;
                $post->save();
                $this->logger->record('blog', 'uploaded', $post, actor: $user, description: 'Mengunggah gambar isi artikel');

                return $key;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
    }

    public function articleHtml(BlogPost $post, bool $preview): string
    {
        return preg_replace_callback(self::INLINE_MARKER, function (array $match) use ($post, $preview): string {
            $image = $post->inline_media[$match[1]] ?? null;

            return $image ? view('blog.inline-image', [
                'url' => route($preview ? 'blog.admin.inline' : 'blog.media.inline', [$post, $match[1]]), 'image' => $image,
            ])->render() : '';
        }, RichText::html($post->content));
    }

    public function transition(User $user, ?int $schoolId, int $id, string $action, ?string $schedule = null): void
    {
        $permission = match ($action) {
            'publish', 'schedule', 'feature', 'unfeature' => 'publish',
            'unpublish', 'archive', 'delete' => $action,
            default => abort(404),
        };
        $this->authorize($user, $schoolId, $permission);
        $data = $action === 'schedule' ? validator(['schedule' => $schedule], ['schedule' => ['required', 'date', 'after:now']])->validate() : [];

        DB::transaction(function () use ($user, $id, $schoolId, $action, $data): void {
            $post = BlogPost::ownedBy($schoolId)->lockForUpdate()->findOrFail($id);
            $oldStatus = $post->status;
            if (in_array($action, ['feature', 'unfeature'], true)) {
                abort_unless($post->isPublished(), 422);
                $field = $schoolId === null ? 'featured_global' : 'featured_local';
                $post->forceFill([$field => $action === 'feature'])->save();
            } elseif ($action === 'publish' && $post->isPublished()) {
                return;
            } elseif (in_array($action, ['publish', 'schedule'], true)) {
                abort_if($post->status === 'archived', 422);
                if ($action === 'schedule') {
                    $this->endActive($post, $user, 'Publikasi lokal dijadwalkan ulang.');
                }
                $post->forceFill(['status' => $action === 'schedule' ? 'scheduled' : 'published',
                    'published_by' => $user->id, 'published_at' => $data['schedule'] ?? now()])->save();
            } else {
                abort_if($action === 'unpublish' && ! in_array($post->status, ['published', 'scheduled'], true), 422);
                if ($action === 'archive' && $post->status === 'archived') {
                    return;
                }
                $this->endActive($post, $user, 'Artikel ditarik dari publikasi lokal.');
                $post->forceFill(['status' => $action === 'archive' ? 'archived' : 'unpublished',
                    'featured_local' => false, 'featured_global' => false])->save();
                if ($action === 'delete') {
                    $post->delete();
                }
            }
            $this->logger->record('blog', $action === 'delete' ? 'deleted' : 'updated', $post,
                old: ['status' => $oldStatus], new: ['status' => $post->status], actor: $user, description: 'Blog: '.$action);
        });
    }

    public function moderate(User $user, ?int $schoolId, int $id, string $action, ?string $note = null, ?int $reviewId = null, ?int $revision = null): void
    {
        $tenantAction = in_array($action, ['request', 'cancel'], true);
        abort_if($tenantAction && $schoolId === null, 403);
        $this->authorize($user, $tenantAction ? $schoolId : null, $action === 'cancel' ? 'cancel_global' : 'request_global');
        $note = validator(['note' => $note], ['note' => [in_array($action, ['reject', 'revoke'], true) ? 'required' : 'nullable', 'string', 'max:1000']])->validate()['note'] ?? null;

        DB::transaction(function () use ($user, $schoolId, $id, $action, $note, $tenantAction, $reviewId, $revision): void {
            $post = BlogPost::query()->whereNotNull('school_id')->when($tenantAction, fn ($query) => $query->ownedBy($schoolId))
                ->lockForUpdate()->findOrFail($id);
            $active = $post->activePublication()->first();

            if ($action === 'request' || $action === 'curate' || $action === 'approve') {
                abort_unless($this->eligible()->whereKey($post->id)->exists(), 422);
            }
            if (! $tenantAction && ($post->revision !== $revision || $active?->id !== $reviewId)) {
                throw ValidationException::withMessages(['note' => 'Artikel atau status pengajuan berubah. Periksa kembali sebelum meninjau.']);
            }
            if ($action === 'request') {
                if ($active) {
                    return;
                }
                $active = $post->publications()->create(['kind' => 'tenant_request', 'status' => 'pending', 'active_slot' => 1,
                    'revision' => $post->revision, 'requested_by' => $user->id, 'request_note' => $note]);
            } elseif (in_array($action, ['approve', 'curate'], true)) {
                abort_if($action === 'approve' && $active?->status !== 'pending', 422);
                if ($active?->status === 'approved') {
                    return;
                }
                if ($active && $action === 'curate') {
                    $this->end($post, $active, $user, 'cancelled', 'Pengajuan diselesaikan melalui kurasi langsung.');
                    $active = null;
                }
                $active ??= $post->publications()->make(['kind' => 'admin_curated', 'active_slot' => 1, 'revision' => $post->revision]);
                $active->fill(['status' => 'approved', 'reviewed_by' => $user->id, 'review_note' => $note, 'reviewed_at' => now(), 'approved_at' => now()])->save();
            } elseif (in_array($action, ['feature', 'unfeature'], true)) {
                abort_unless($active?->status === 'approved' && $active->revision === $post->revision && $this->eligible()->whereKey($post->id)->exists(), 422);
                $post->forceFill(['featured_global' => $action === 'feature'])->save();
            } else {
                $status = match ($action) {
                    'reject' => 'rejected', 'cancel' => 'cancelled', 'revoke' => 'revoked', default => abort(404),
                };
                abort_unless($active?->status === ($action === 'revoke' ? 'approved' : 'pending'), 422);
                if ($action === 'reject') {
                    $active->fill(['reviewed_by' => $user->id, 'review_note' => $note, 'reviewed_at' => now()]);
                }
                $this->end($post, $active, $user, $status, $note);
                $post->save();
            }

            $this->logger->record('blog', match ($action) {
                'approve', 'curate' => 'approved', 'reject' => 'rejected', default => 'updated',
            }, $post, new: ['status' => $active->status], actor: $user, description: 'Moderasi blog: '.$action);
            if (! in_array($action, ['feature', 'unfeature'], true)) {
                $this->notify($post, $active, $action, $note);
            }
        });
    }

    private function endActive(BlogPost $post, User $user, string $note): void
    {
        $active = $post->activePublication()->first();
        if ($active) {
            $this->end($post, $active, $user, $active->status === 'approved' ? 'revoked' : 'cancelled', $note);
            $this->notify($post, $active, 'review ulang', $note);
        }
    }

    private function end(BlogPost $post, BlogPublication $publication, User $user, string $status, ?string $note): void
    {
        $publication->fill(['status' => $status, 'active_slot' => null, 'ended_by' => $user->id,
            'end_note' => $note, 'ended_at' => now()])->save();
        $post->featured_global = false;
    }

    private function notify(BlogPost $post, BlogPublication $publication, string $action, ?string $note): void
    {
        if (! $post->school_id) {
            return;
        }
        $global = in_array($action, ['request', 'cancel'], true);
        $recipients = User::query()->where('is_active', true);
        if ($global) {
            $recipients->where('system_role', 'super_admin');
        } else {
            $recipients->whereHas('schoolMemberships', fn (Builder $membership) => $membership
                ->where('school_id', $post->school_id)->where('is_active', true)->whereNull('left_at'))
                ->where(fn (Builder $tenant) => $tenant->whereKey($publication->requested_by ?? $post->author_id)
                    ->orWhereExists(fn ($roles) => $roles->selectRaw('1')->from('model_has_roles')
                        ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                        ->whereColumn('model_has_roles.model_id', 'users.id')
                        ->where('model_has_roles.model_type', (new User)->getMorphClass())
                        ->where('model_has_roles.school_id', $post->school_id)->where('roles.name', 'school_admin')));
        }
        $recipients->chunkById(100, function ($users) use ($post, $action, $note, $global): void {
            foreach ($users as $recipient) {
                $recipient->notify(new BlogModeration($post, $action, $note, $global));
            }
        });
    }

    public function saveTerm(User $user, ?int $schoolId, ?int $id, string $kind, string $name, bool $enabled): void
    {
        $this->authorize($user, $schoolId, 'manage_terms');
        $slug = Str::slug($name);
        $data = validator(compact('name', 'slug', 'kind'), [
            'name' => ['required', 'string', 'max:100'], 'kind' => ['required', 'in:category,tag'],
            'slug' => ['required', 'string', 'max:120', Rule::unique('blog_terms')->where('scope_key', $schoolId ?? 0)->where('kind', $kind)->ignore($id)],
        ])->validate();
        $terms = BlogTerm::query()->where('school_id', $schoolId)->where('kind', $kind);
        $term = $id ? $terms->findOrFail($id) : new BlogTerm;
        $term->fill($data + ['is_active' => $enabled])->forceFill(['school_id' => $schoolId])->save();
    }
}

<?php

namespace App\Livewire\Blog;

use App\Models\BlogPost;
use App\Models\BlogTerm;
use App\Models\School;
use App\Notifications\BlogModeration;
use App\Policies\BlogPolicy;
use App\Services\BlogService;
use App\Services\RichText;
use App\Support\AutosaveChanges;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Manage extends Component
{
    use WithFileUploads, WithPagination;

    #[Locked]
    public ?int $schoolId = null;

    #[Locked]
    public ?int $postId = null;

    #[Locked]
    public ?int $reviewPostId = null;

    #[Locked]
    public ?int $reviewId = null;

    #[Locked]
    public ?int $reviewRevision = null;

    public string $tab = 'articles';

    public string $search = '';

    public string $status = '';

    public string $globalStatus = '';

    public ?int $filterSchool = null;

    public ?int $filterCategory = null;

    public string $since = '';

    public string $sort = 'newest';

    public string $schedule = '';

    public string $note = '';

    public bool $editing = false;

    public array $article = [];

    public $image = null;

    public bool $removeImage = false;

    public $inlineImage = null;

    public string $inlineAlt = '';

    public string $inlineCaption = '';

    public array $settings = [];

    public ?int $termId = null;

    public string $termKind = 'category';

    public string $termName = '';

    public bool $termEnabled = true;

    public function mount(BlogService $blog, bool $global = false): void
    {
        $this->schoolId = $global ? null : app(SchoolContext::class)->id();
        abort_unless($global || $this->schoolId, 403);
        $this->authorizeView();
        $this->settings = (array) $blog->settings($this->schoolId);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'status', 'globalStatus', 'filterSchool', 'filterCategory', 'since', 'sort', 'tab'], true)) {
            $this->resetPage();
        }
    }

    public function edit(?int $id = null): void
    {
        app(BlogService::class)->authorize(auth()->user(), $this->schoolId, $id ? 'update' : 'create');
        $post = $id ? BlogPost::ownedBy($this->schoolId)->findOrFail($id) : new BlogPost;
        $this->postId = $id;
        $this->reset('image', 'removeImage', 'schedule', 'inlineImage', 'inlineAlt', 'inlineCaption');
        $this->resetValidation();
        $this->article = array_replace(array_fill_keys(['title', 'slug', 'excerpt', 'content', 'image_alt', 'image_caption', 'seo_title', 'seo_description'], ''),
            $post->only(['title', 'slug', 'excerpt', 'content', 'category_id', 'image_alt', 'image_caption', 'seo_title', 'seo_description']),
            ['tags' => $id ? $post->tags()->pluck('blog_terms.id')->all() : []]);
        $this->editing = true;
    }

    #[Renderless]
    public function autosave(string $scope, int $postId, array $changes, BlogService $blog): array
    {
        $this->authorizeView();
        abort_unless($this->postId === $postId && $scope === AutosaveChanges::scope('blog', $postId), 409);
        $user = auth()->user();
        $blog->authorize($user, $this->schoolId, 'update');

        try {
            return DB::transaction(function () use ($user, $postId, $changes, $blog): array {
                $post = BlogPost::ownedBy($this->schoolId)->lockForUpdate()->findOrFail($postId);
                if ($post->status !== 'draft') {
                    return ['error' => 'Artikel harus berstatus draft agar dapat disimpan otomatis.'];
                }

                $rules = [
                    'title' => 'required|string|max:180',
                    'excerpt' => 'nullable|string|max:500',
                    'content' => RichText::rules(20000, required: true),
                ];
                $current = array_map(fn ($value): string => (string) $value, $post->only(array_keys($rules)));
                ['values' => $values, 'conflicts' => $conflicts] = AutosaveChanges::compare($changes, $current, $rules);
                if ($conflicts !== []) {
                    return ['conflicts' => $conflicts];
                }

                if (isset($values['content'])) {
                    $values['content'] = RichText::stored($values['content']) ?? '';
                }
                if (array_diff_assoc($values, $current) !== []) {
                    $input = $post->only(['title', 'slug', 'excerpt', 'content', 'category_id', 'image_alt', 'image_caption', 'seo_title', 'seo_description']);
                    $input['tags'] = $post->tags()->pluck('blog_terms.id')->all();
                    $post = $blog->save($user, $this->schoolId, $postId, array_replace($input, $values), null, false);
                }
                $canonical = array_map(fn ($value): string => (string) $value, $post->only(array_keys($rules)));
                $this->article = array_replace($this->article, $canonical);

                return ['savedAt' => now()->toIso8601String(), 'values' => array_intersect_key($canonical, $changes)];
            });
        } catch (ValidationException $exception) {
            return ['error' => $exception->validator->errors()->first()];
        }
    }

    public function save(BlogService $blog): void
    {
        $this->authorizeView();
        $this->validate(['image' => ['nullable', 'file']]);
        $post = $blog->save(auth()->user(), $this->schoolId, $this->postId, $this->article, $this->image, $this->removeImage);
        $this->postId = $post->id;
        $this->article['slug'] = $post->slug;
        $this->article['content'] = $post->content;
        $this->reset('image', 'removeImage');
        session()->flash('blog-status', 'Artikel tersimpan.');
    }

    public function closeEditor(): void
    {
        $this->reset('postId', 'article', 'image', 'removeImage', 'editing', 'inlineImage', 'inlineAlt', 'inlineCaption');
        $this->resetValidation();
    }

    public function insertImage(BlogService $blog): void
    {
        $this->authorizeView();
        if (! $this->postId || ! $this->inlineImage instanceof TemporaryUploadedFile) {
            throw ValidationException::withMessages(['inlineImage' => 'Simpan draft dan pilih gambar terlebih dahulu.']);
        }
        $key = $blog->attachImage(auth()->user(), $this->schoolId, $this->postId, $this->inlineImage, $this->inlineAlt, $this->inlineCaption);
        $this->article['content'] = RichText::html($this->article['content'] ?? '').'<p>[[gambar:'.$key.']]</p>';
        $this->reset('inlineImage', 'inlineAlt', 'inlineCaption');
    }

    public function changeStatus(BlogService $blog, int $id, string $action): void
    {
        $this->authorizeView();
        $blog->transition(auth()->user(), $this->schoolId, $id, $action, $this->schedule);
        if ($action === 'delete' && $this->postId === $id) {
            $this->closeEditor();
        }
        session()->flash('blog-status', 'Status artikel diperbarui.');
    }

    public function review(int $id): void
    {
        $this->authorizeView();
        $post = BlogPost::query()->when($this->schoolId !== null, fn (Builder $query) => $query->ownedBy($this->schoolId),
            fn (Builder $query) => $query->whereNotNull('school_id'))->with('activePublication')->findOrFail($id);
        $this->reviewPostId = $post->id;
        $this->reviewId = $post->activePublication?->id;
        $this->reviewRevision = $post->revision;
        $this->reset('note');
        $this->resetValidation();
    }

    public function moderate(BlogService $blog, string $action): void
    {
        $this->authorizeView();
        abort_unless($this->reviewPostId, 404);
        abort_unless($this->schoolId === null ? in_array($action, ['approve', 'reject', 'curate', 'revoke', 'feature', 'unfeature'], true)
            : in_array($action, ['request', 'cancel'], true), 403);
        $blog->moderate(auth()->user(), $this->schoolId, $this->reviewPostId, $action, $this->note, $this->reviewId, $this->reviewRevision);
        $this->review($this->reviewPostId);
        session()->flash('blog-status', 'Status publikasi global diperbarui.');
    }

    public function editTerm(int $id): void
    {
        app(BlogService::class)->authorize(auth()->user(), $this->schoolId, 'manage_terms');
        $term = BlogTerm::query()->where('school_id', $this->schoolId)->findOrFail($id);
        $this->termId = $term->id;
        $this->termName = $term->name;
        $this->termKind = $term->kind;
        $this->termEnabled = $term->is_active;
    }

    public function saveTerm(BlogService $blog): void
    {
        $blog->saveTerm(auth()->user(), $this->schoolId, $this->termId, $this->termKind, $this->termName, $this->termEnabled);
        $this->reset('termId', 'termName', 'termEnabled');
        session()->flash('blog-status', 'Klasifikasi tersimpan.');
    }

    public function saveSettings(BlogService $blog): void
    {
        $blog->saveSettings(auth()->user(), $this->schoolId, $this->settings);
        session()->flash('blog-status', 'Pengaturan tersimpan.');
    }

    private function authorizeView(): void
    {
        app(BlogService::class)->authorize(auth()->user(), $this->schoolId, 'view');
    }

    public function render(BlogService $blog, BlogPolicy $policy): View
    {
        $this->authorizeView();
        $own = BlogPost::ownedBy($this->schoolId);
        $list = $this->schoolId === null ? match ($this->tab) {
            'curation' => $blog->eligible()->whereNotNull('school_id'),
            'requests' => BlogPost::query()->whereNotNull('school_id')->whereHas('activePublication', fn ($query) => $query->where('status', 'pending')),
            'cross' => $blog->publicPosts(null)->reorder()->whereNotNull('school_id'),
            'featured' => $blog->publicPosts(null)->reorder()->where('featured_global', true),
            default => clone $own,
        } : clone $own;

        $posts = $list->with(['category', 'school', 'latestPublication', 'author'])
            ->when($this->search !== '', fn ($query) => $query->whereLike('title', '%'.mb_substr($this->search, 0, 100).'%'))
            ->when($this->status, fn ($query) => $query->where('status', $this->status))
            ->when($this->filterSchool, fn ($query) => $query->where('school_id', $this->filterSchool))
            ->when($this->filterCategory, fn ($query) => $query->where('category_id', $this->filterCategory))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->since), fn ($query) => $query->whereDate('published_at', '>=', $this->since))
            ->when($this->globalStatus === 'none', fn ($query) => $query->doesntHave('latestPublication'))
            ->when($this->globalStatus !== '' && $this->globalStatus !== 'none', fn ($query) => $query->whereHas('latestPublication', fn ($record) => $record->where('status', $this->globalStatus)))
            ->orderBy('id', $this->sort === 'oldest' ? 'asc' : 'desc')->paginate(15);

        $historyPost = $this->reviewPostId ? BlogPost::query()->when($this->schoolId !== null,
            fn ($query) => $query->ownedBy($this->schoolId), fn ($query) => $query->whereNotNull('school_id'))
            ->with(['school', 'activePublication'])->find($this->reviewPostId) : null;
        $stats = $own->toBase()->selectRaw("case when status = 'scheduled' and published_at <= ? then 'published' else status end as display_status, count(*) as total", [now()])
            ->groupBy('display_status')->pluck('total', 'display_status');
        $globalStats = BlogPost::query()->when($this->schoolId !== null, fn ($query) => $query->ownedBy($this->schoolId), fn ($query) => $query->whereNotNull('school_id'))
            ->join('blog_publications', function ($join): void {
                $join->on('blog_publications.blog_post_id', '=', 'blog_posts.id')
                    ->whereRaw('blog_publications.id = (select max(bp.id) from blog_publications bp where bp.blog_post_id = blog_posts.id)');
            })->toBase()->selectRaw('blog_publications.status, count(*) as total')->groupBy('blog_publications.status')->pluck('total', 'status');

        return view('livewire.blog.manage', [
            'posts' => $posts, 'stats' => $stats, 'globalStats' => $globalStats, 'historyPost' => $historyPost,
            'history' => $historyPost?->publications()->latest('id')->limit(30)->get() ?? collect(),
            'terms' => BlogTerm::query()->where('school_id', $this->schoolId)->orderBy('name')->get(),
            'filterTerms' => BlogTerm::query()->where('kind', 'category')->when($this->schoolId !== null,
                fn ($query) => $query->where('school_id', $this->schoolId))->orderBy('name')->get(),
            'schools' => $this->schoolId === null ? School::orderBy('name')->get(['id', 'name']) : collect(),
            'post' => $this->postId ? (clone $own)->find($this->postId) : null,
            'can' => fn (string $action): bool => $policy->allows(auth()->user(), $this->schoolId, $action),
            'alerts' => $this->tab === 'notifications' ? auth()->user()->notifications()->where('type', BlogModeration::class)->latest()->limit(25)->get()
                ->filter(fn ($notice) => ($notice->data['school_id'] ?? null) === $this->schoolId) : collect(),
        ]);
    }
}

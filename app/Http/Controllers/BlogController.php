<?php

namespace App\Http\Controllers;

use App\Models\BlogPost;
use App\Models\BlogTerm;
use App\Models\School;
use App\Policies\BlogPolicy;
use App\Services\BlogService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BlogController extends Controller
{
    public function __construct(private BlogService $blog) {}

    public function index(Request $request, ?string $school = null, ?string $term = null): View
    {
        $tenant = $school === null ? null : $this->school($school);
        $settings = $this->blog->settings($tenant?->id);
        abort_unless($settings->enabled, 404);
        $query = $this->blog->publicPosts($tenant?->id);
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $query->when($search !== '', fn ($posts) => $posts->where(fn ($match) => $match
            ->whereLike('title', '%'.$search.'%')->orWhereLike('excerpt', '%'.$search.'%')));
        if ($tenant === null) {
            $query->when($request->string('source')->is('global'), fn ($posts) => $posts->whereNull('school_id'))
                ->when($request->string('source')->is('tenant'), fn ($posts) => $posts->whereNotNull('school_id'))
                ->when($request->integer('school'), fn ($posts, $id) => $posts->where('school_id', $id));
        }
        if ($term !== null) {
            $kind = str_ends_with($request->route()->getName(), '.tag') ? 'tag' : 'category';
            $taxonomy = BlogTerm::query()->where('school_id', $tenant?->id)->where('kind', $kind)
                ->where('slug', $term)->where('is_active', true)->firstOrFail();
            if ($kind === 'tag') {
                $query->whereHas('tags', fn ($tags) => $tags->whereKey($taxonomy->id));
            } else {
                $query->where('category_id', $taxonomy->id);
            }
        }

        return view('blog.index', ['school' => $tenant, 'settings' => $settings, 'search' => $search,
            'posts' => $query->paginate($settings->page_size)->withQueryString(),
            'schools' => $tenant ? collect() : School::where('is_active', true)->whereIn('id', $this->blog->publicPosts(null)->reorder()->select('school_id'))->orderBy('name')->get(['id', 'name']),
            'terms' => BlogTerm::query()->where('school_id', $tenant?->id)->where('is_active', true)->orderBy('name')->get()]);
    }

    public function show(string $post): View
    {
        return $this->article($post);
    }

    public function schoolShow(string $school, string $post): View
    {
        return $this->article($post, $school);
    }

    private function article(string $post, ?string $school = null): View
    {
        $tenant = $school === null ? null : $this->school($school);
        $article = $this->blog->publicPosts($tenant?->id)->ownedBy($tenant?->id)->where('slug', $post)->with('tags')->firstOrFail();
        $related = $this->blog->publicPosts($tenant?->id)->whereKeyNot($article->id)
            ->when($article->category_id, fn ($query) => $query->orderByRaw('case when category_id = ? then 0 else 1 end', [$article->category_id]))
            ->limit(3)->get();

        return view('blog.show', ['post' => $article, 'school' => $tenant, 'related' => $related, 'preview' => false]);
    }

    public function alias(Request $request, string $school, ?string $post = null): RedirectResponse
    {
        $tenant = $this->school($school);
        abort_unless($this->blog->settings($tenant->id)->enabled, 404);
        if ($post !== null) {
            $this->blog->publicPosts($tenant->id)->where('slug', $post)->firstOrFail();
        }
        $parameters = ['school' => $tenant->slug] + ($post === null ? [] : ['post' => $post]);

        return redirect()->route($post === null ? 'blog.school.index' : 'blog.school.show',
            $parameters + $request->only(['q', 'page']), 301);
    }

    public function preview(Request $request, BlogPolicy $policy, int $post): Response
    {
        $article = $this->previewPost($request, $policy, $post);

        return response()->view('blog.show', ['post' => $article, 'school' => $article->school,
            'related' => collect(), 'preview' => true], headers: ['X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'private, no-store']);
    }

    public function previewMedia(Request $request, BlogPolicy $policy, int $post): StreamedResponse
    {
        return $this->image($this->previewPost($request, $policy, $post));
    }

    public function media(int $post): StreamedResponse
    {
        $article = $this->blog->eligible()->findOrFail($post);
        abort_unless($this->blog->settings($article->school_id)->enabled, 404);

        return $this->image($article);
    }

    public function inline(int $post, string $image): StreamedResponse
    {
        $article = $this->blog->eligible()->findOrFail($post);
        abort_unless($this->blog->settings($article->school_id)->enabled, 404);
        preg_match_all(BlogService::INLINE_MARKER, $article->content, $matches);
        abort_unless(in_array($image, $matches[1], true), 404);

        return $this->image($article, $article->inline_media[$image]['path'] ?? '');
    }

    public function previewInline(Request $request, BlogPolicy $policy, int $post, string $image): StreamedResponse
    {
        $article = $this->previewPost($request, $policy, $post);

        return $this->image($article, $article->inline_media[$image]['path'] ?? '');
    }

    private function image(BlogPost $article, ?string $path = null): StreamedResponse
    {
        $path ??= $article->image_path;
        $disk = Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, headers: ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function previewPost(Request $request, BlogPolicy $policy, int $post): BlogPost
    {
        $article = BlogPost::with(['school', 'category', 'tags'])->findOrFail($post);
        abort_unless($policy->preview($request->user(), $article), 404);

        return $article;
    }

    private function school(string $slug): School
    {
        return School::query()->where('slug', $slug)->where('is_active', true)->firstOrFail();
    }
}

<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head', ['title' => $post->seo_title ?: $post->title])
    @if ($preview)
        <meta name="robots" content="noindex, nofollow">
    @else
        @php
            $summary = $post->summary(seo: true);
            $publisher = $school?->name ?? 'SIMPRAM';
            $metadata = ['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => $post->title,
                'description' => $summary, 'url' => $post->publicUrl(),
                'datePublished' => $post->published_at?->toIso8601String(), 'dateModified' => $post->updated_at->toIso8601String(),
                'publisher' => ['@type' => 'Organization', 'name' => $publisher]];
            if ($post->image_path) {
                $metadata['image'] = route('blog.media', $post);
            }
        @endphp
        <link rel="canonical" href="{{ $post->publicUrl() }}">
        <meta name="description" content="{{ $summary }}">
        <meta property="og:type" content="article">
        <meta property="og:url" content="{{ $post->publicUrl() }}">
        <meta property="og:title" content="{{ $post->seo_title ?: $post->title }}">
        <meta property="og:description" content="{{ $summary }}">
        <meta property="article:published_time" content="{{ $metadata['datePublished'] }}">
        <meta property="article:modified_time" content="{{ $metadata['dateModified'] }}">
        @if ($post->image_path)<meta property="og:image" content="{{ route('blog.media', $post) }}">@endif
        <meta name="twitter:card" content="{{ $post->image_path ? 'summary_large_image' : 'summary' }}">
        <meta name="twitter:title" content="{{ $post->seo_title ?: $post->title }}">
        <meta name="twitter:description" content="{{ $summary }}">
        <script type="application/ld+json">{!! json_encode($metadata, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) !!}</script>
    @endif
</head>
<body class="simpram-app min-h-screen bg-white text-zinc-900 dark:bg-zinc-950 dark:text-zinc-100">
    <x-public-header :school="$school" />
    <main class="mx-auto max-w-5xl px-5 py-8 lg:px-8">
        @if ($preview)<p class="mb-6 rounded-lg bg-amber-100 p-3 font-semibold text-amber-950">Pratinjau artikel · {{ $post->status }} · Revisi {{ $post->revision }}</p>@endif
        <nav aria-label="Breadcrumb" class="flex flex-wrap gap-2 text-sm">
            <a href="{{ $school ? route('schools.landing', $school) : route('home') }}" class="underline">{{ $school?->name ?? 'SIMPRAM' }}</a>
            <span aria-hidden="true">/</span><a href="{{ $school ? route('blog.school.index', $school->slug) : route('blog.index') }}" class="underline">Blog</a>
            <span aria-hidden="true">/</span><span aria-current="page">{{ $post->title }}</span>
        </nav>
        <article class="mt-8 space-y-6">
            <header class="space-y-3">
                <p class="font-semibold text-emerald-800 dark:text-emerald-400">{{ $post->category?->name ?? 'Artikel' }}</p>
                <h1 class="break-words text-4xl font-black tracking-tight sm:text-5xl">{{ $post->title }}</h1>
                @if ($post->excerpt)<p class="text-lg">{{ $post->excerpt }}</p>@endif
                <p class="text-sm text-zinc-600 dark:text-zinc-300">{{ $school?->name ?? 'SIMPRAM' }}@if ($post->published_at) · {{ $post->published_at->translatedFormat('d F Y') }}@endif</p>
            </header>
            @if ($post->image_path)
                <figure><img class="aspect-video w-full rounded-xl object-cover" src="{{ route($preview ? 'blog.admin.media' : 'blog.media', $post) }}" alt="{{ $post->image_alt }}">
                    @if ($post->image_caption)<figcaption class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ $post->image_caption }}</figcaption>@endif
                </figure>
            @endif
            <div class="simpram-rich-content text-lg leading-8">{!! app(\App\Services\BlogService::class)->articleHtml($post, $preview) !!}</div>
            @if ($post->tags->isNotEmpty())
                <ul class="flex flex-wrap gap-2">@foreach ($post->tags->where('is_active', true) as $tag)
                    <li><a class="rounded-full border border-zinc-300 px-3 py-1 text-sm dark:border-zinc-700" href="{{ route($school ? 'blog.school.tag' : 'blog.tag', $school ? [$school->slug, $tag->slug] : [$tag->slug]) }}">#{{ $tag->name }}</a></li>
                @endforeach</ul>
            @endif
            @unless ($preview)
                <div x-data="{ copied: false }" class="flex flex-wrap gap-2">
                    <flux:button :href="'https://wa.me/?text='.rawurlencode($post->publicUrl())" target="_blank" rel="noopener">Bagikan lewat WhatsApp</flux:button>
                    <flux:button type="button" x-on:click="navigator.clipboard.writeText(@js($post->publicUrl())).then(() => copied = true)" x-text="copied ? 'Tautan disalin' : 'Salin tautan'">Salin tautan</flux:button>
                </div>
            @endunless
        </article>
        @if ($related->isNotEmpty())
            <section class="mt-12 space-y-4"><h2 class="text-2xl font-bold">Artikel Terkait</h2><div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($related as $item)<x-blog-card :post="$item" />@endforeach
            </div></section>
        @endif
    </main>
    @include('blog.footer')
    @fluxScripts
</body>
</html>

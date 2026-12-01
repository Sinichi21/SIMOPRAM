@props(['school' => null, 'posts', 'settings'])

@if ($posts->isNotEmpty())
    <section class="mx-auto max-w-7xl px-5 py-12 lg:px-8" aria-labelledby="landing-blog-heading">
        <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div><h2 id="landing-blog-heading" class="text-3xl font-black">{{ $settings->title }}</h2><p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ $settings->description }}</p></div>
            <a class="font-semibold text-emerald-800 hover:underline dark:text-emerald-400" href="{{ $school ? route('blog.school.index', $school->slug) : route('blog.index') }}">Lihat Artikel Lainnya</a>
        </div>
        <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($posts as $post)<x-blog-card :post="$post" :featured="$school ? $post->featured_local : $post->featured_global" />@endforeach
        </div>
    </section>
@endif

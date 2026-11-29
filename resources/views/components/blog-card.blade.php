@props(['post', 'featured' => false])

<article class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
    @if ($post->image_path)
        <a href="{{ $post->publicUrl() }}" tabindex="-1" aria-hidden="true">
            <img src="{{ route('blog.media', $post) }}" alt="{{ $post->image_alt }}" width="640" height="360" loading="lazy" class="aspect-video w-full object-cover">
        </a>
    @endif
    <div class="flex flex-1 flex-col gap-2 p-5">
        <p class="text-xs font-semibold text-emerald-800 dark:text-emerald-400">{{ $post->category?->name ?? 'Artikel' }}@if ($featured) · Pilihan @endif</p>
        <h3 class="break-words text-lg font-bold"><a class="hover:underline" href="{{ $post->publicUrl() }}">{{ $post->title }}</a></h3>
        <p class="grow break-words text-sm leading-6 text-zinc-600 dark:text-zinc-300">{{ $post->summary(155) }}</p>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $post->school?->name ?? 'SIMPRAM' }} · {{ $post->published_at?->translatedFormat('d F Y') }}</p>
        <a class="mt-2 text-sm font-semibold text-emerald-800 hover:underline dark:text-emerald-400" href="{{ $post->publicUrl() }}">Baca selengkapnya<span class="sr-only"> {{ $post->title }}</span></a>
    </div>
</article>

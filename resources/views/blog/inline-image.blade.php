<figure class="my-5">
    <img src="{{ $url }}" alt="{{ $image['alt'] }}" loading="lazy" class="h-auto max-w-full rounded-lg">
    @if ($image['caption'] !== '')
        <figcaption class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ $image['caption'] }}</figcaption>
    @endif
</figure>

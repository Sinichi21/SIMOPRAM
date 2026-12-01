<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head', ['title' => $settings->title])
    <meta name="description" content="{{ $settings->description }}">
    <link rel="canonical" href="{{ url()->current() }}">
</head>
<body class="simpram-app min-h-screen bg-zinc-50 text-zinc-900 dark:bg-zinc-950 dark:text-zinc-100">
    <x-public-header :school="$school" />
    <main class="mx-auto max-w-7xl space-y-8 px-5 py-10 lg:px-8">
        <header class="max-w-3xl space-y-3">
            <p class="text-sm font-semibold text-emerald-800 dark:text-emerald-400">{{ $school?->name ?? 'SIMPRAM' }}</p>
            <h1 class="text-4xl font-black tracking-tight">{{ $settings->title }}</h1>
            <p class="text-zinc-600 dark:text-zinc-300">{{ $settings->description }}</p>
        </header>
        <form method="get" class="flex flex-wrap items-end gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
            <flux:input name="q" label="Cari artikel" :value="$search" maxlength="100" />
            @unless ($school)
                <label class="grid gap-1 text-sm">Sumber
                    <select name="source" class="rounded-lg border border-zinc-300 bg-white p-2 dark:border-zinc-700 dark:bg-zinc-800">
                        <option value="">Semua sumber</option><option value="global" @selected(request('source') === 'global')>SIMPRAM</option><option value="tenant" @selected(request('source') === 'tenant')>Sekolah</option>
                    </select>
                </label>
                <label class="grid gap-1 text-sm">Sekolah
                    <select name="school" class="rounded-lg border border-zinc-300 bg-white p-2 dark:border-zinc-700 dark:bg-zinc-800">
                        <option value="">Semua sekolah</option>@foreach ($schools as $source)<option value="{{ $source->id }}" @selected(request()->integer('school') === $source->id)>{{ $source->name }}</option>@endforeach
                    </select>
                </label>
            @endunless
            <flux:button type="submit" variant="primary">Cari</flux:button>
        </form>
        @if ($terms->isNotEmpty())
            <nav aria-label="Kategori dan tag" class="flex flex-wrap gap-2">
                <a href="{{ $school ? route('blog.school.index', $school->slug) : route('blog.index') }}" class="rounded-full border border-zinc-300 px-3 py-1 text-sm dark:border-zinc-700">Semua artikel</a>
                @foreach ($terms as $term)
                    <a href="{{ route(($school ? 'blog.school.' : 'blog.').$term->kind, $school ? [$school->slug, $term->slug] : [$term->slug]) }}" class="rounded-full border border-zinc-300 px-3 py-1 text-sm dark:border-zinc-700">{{ $term->kind === 'tag' ? '#' : '' }}{{ $term->name }}</a>
                @endforeach
            </nav>
        @endif
        <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            @forelse ($posts as $post)
                <x-blog-card :post="$post" :featured="$school ? $post->featured_local : $post->featured_global" />
            @empty
                <p class="col-span-full rounded-xl border border-dashed border-zinc-300 p-8 text-zinc-600 dark:border-zinc-700 dark:text-zinc-300">Belum ada artikel yang cocok.</p>
            @endforelse
        </div>
        {{ $posts->links() }}
    </main>
    @include('blog.footer')
    @fluxScripts
</body>
</html>

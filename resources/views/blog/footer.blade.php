<footer class="border-t border-zinc-200 dark:border-zinc-800">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-5 py-8 text-sm lg:px-8">
        <strong>{{ $school?->name ?? 'SIMPRAM' }}</strong>
        <a class="underline" href="{{ $school ? route('schools.landing', $school) : route('home') }}">{{ $school ? 'Halaman sekolah' : 'Beranda SIMPRAM' }}</a>
    </div>
</footer>

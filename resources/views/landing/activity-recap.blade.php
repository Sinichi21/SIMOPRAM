<!DOCTYPE html>
<html lang="id">
<head>@include('partials.head', ['title' => $name])</head>
<body class="simpram-app min-h-screen bg-zinc-50 text-zinc-900 dark:bg-zinc-950 dark:text-zinc-100">
    <x-public-header :school="$school" />
    <main class="app-content mx-auto max-w-5xl space-y-6 px-4 py-8">
        <a class="font-semibold text-emerald-800 dark:text-emerald-300" href="{{ $school ? route('schools.activities.show', [$school, $activity->id]) : route('public.activities.show', $activity->id) }}">{{ $activity->title }}</a>
        <header class="app-page-heading"><h1 class="text-3xl">{{ $name }}</h1></header>
        @include('landing.public-result-table', ['result' => $presentation])
    </main>
    @fluxScripts
</body>
</html>

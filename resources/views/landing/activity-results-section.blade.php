@php
    $forms = collect($results ?? []);
    $combined = collect($recaps ?? []);
    $honors = collect($awards ?? [])->flatMap(fn ($recap) => $recap['awards']);
    $tabs = array_filter(['awards' => $honors->isNotEmpty() ? 'Penghargaan' : null, 'recaps' => $combined->isNotEmpty() ? 'Rekap gabungan' : null, 'forms' => $forms->isNotEmpty() ? 'Per form' : null]);
@endphp
@if ($resultsUnderCorrection ?? false)
    <p role="status" class="mt-6 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">Sebagian hasil yang pernah dipublikasikan sedang dikoreksi.</p>
@endif
@if ($tabs !== [])
    @php($simple = count($tabs) === 1 && $forms->count() === 1 && $forms->first()['legacy'])
    <section class="app-content mt-6 space-y-5 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900 sm:p-8"
        x-data="{ tab: @js(array_key_first($tabs)), form: @js((string) ($forms->first()['id'] ?? '')), recap: @js((string) ($combined->first()['id'] ?? '')) }">
        <h2 class="text-xl font-semibold">{{ $simple ? $forms->first()['title'] : 'Hasil Penilaian Kegiatan' }}</h2>
        @if (count($tabs) > 1)
            <nav aria-label="Bagian hasil penilaian" class="flex flex-wrap gap-2 border-b border-zinc-200 pb-2 dark:border-zinc-700">
                @foreach ($tabs as $key => $label)
                    <button type="button" @click="tab = @js($key)" :aria-pressed="tab === @js($key)" class="rounded-lg px-3 py-2 text-sm font-medium aria-pressed:bg-emerald-100 aria-pressed:text-emerald-900 dark:aria-pressed:bg-emerald-950 dark:aria-pressed:text-emerald-200">{{ $label }}</button>
                @endforeach
            </nav>
        @endif
        @if (isset($tabs['awards']))
            <ul id="activity-awards" x-show="tab === 'awards'" class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($honors as $award)
                    <li class="flex items-start gap-3 py-4">
                        <flux:icon.trophy class="mt-1 size-5 text-amber-600 dark:text-amber-300" />
                        <div><p class="text-sm">{{ $award['name'] }}</p>
                            @foreach ($award['winners'] as $winner)
                                <p class="font-semibold">{{ $winner['name'] }}</p>
                                @if (! empty($winner['members']))<p class="text-xs text-zinc-500">{{ implode(', ', $winner['members']) }}</p>@endif
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        @foreach (['recaps' => [$combined, 'recap', 'rekap'], 'forms' => [$forms, 'form', 'form']] as $key => [$items, $selection, $label])
            @if ($items->isNotEmpty())
                <div x-show="tab === @js($key)" class="space-y-4">
                    @if ($items->count() > 1)
                        <label class="grid max-w-xs gap-1 text-sm">Pilih {{ $label }}
                            <select x-model="{{ $selection }}" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 dark:bg-zinc-800">
                                @foreach ($items as $item)<option value="{{ $item['id'] }}">{{ $item['title'] }}</option>@endforeach
                            </select>
                        </label>
                    @endif
                    @foreach ($items as $item)
                        <div x-show="{{ $selection }} === @js((string) $item['id'])" class="space-y-3">
                            @if ($simple)<p class="text-sm font-medium text-emerald-700 dark:text-emerald-300">Tiga peserta teratas</p>
                            @else <h3 class="font-semibold">{{ $item['title'] }}</h3>@endif
                            @if ($key === 'recaps' && $item['show_rank'])
                                <div class="grid grid-cols-3 items-end gap-2 text-center">
                                    @foreach ([2, 1, 3] as $rank)
                                        <div class="min-w-0">
                                            @foreach (collect($item['rows'])->where('rank', $rank) as $row)
                                                <p class="wrap-anywhere text-sm font-semibold">{{ $row['name'] }}</p>
                                                @if ($item['show_score'])<p class="text-xs tabular-nums">{{ number_format($row['score'], 2) }}</p>@endif
                                            @endforeach
                                            @if (collect($item['rows'])->contains('rank', $rank))
                                                <div @class(['mt-2 grid place-items-center rounded-lg font-bold text-zinc-950', 'h-20 bg-amber-300' => $rank === 1, 'h-14 bg-slate-300' => $rank === 2, 'h-10 bg-orange-300' => $rank === 3])>{{ $rank }}</div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                            @include('landing.public-result-table', ['result' => $item])
                            @php($route = ($school ? 'schools.activities.' : 'public.activities.').($key === 'recaps' ? 'recap' : 'results'))
                            <flux:button :href="route($route, $school ? [$school, $activity->id, $item['id']] : [$activity->id, $item['id']])">{{ $simple ? 'Detail seluruh perolehan nilai' : 'Buka hasil '.$label }}</flux:button>
                        </div>
                    @endforeach
                </div>
            @endif
        @endforeach
    </section>
@endif

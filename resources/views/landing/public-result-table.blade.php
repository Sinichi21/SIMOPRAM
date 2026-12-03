<div class="overflow-x-auto">
    <table class="w-full text-left text-sm">
        <thead><tr>
            @if ($result['show_rank'])<th scope="col">Peringkat</th>@endif
            <th scope="col">{{ $result['show_rank'] ? 'Peserta / regu' : 'Pemenang' }}</th>
            @if ($result['show_score'])<th scope="col" class="text-right">Nilai akhir</th>@endif
        </tr></thead>
        <tbody>
            @forelse ($result['rows'] as $row)
                <tr>
                    @if ($result['show_rank'])<td>{{ $row['rank'] }}</td>@endif
                    <td>
                        <div class="font-medium">{{ $row['name'] }}</div>
                        @if (! empty($row['members']))<p class="text-xs text-zinc-500">{{ implode(', ', $row['members']) }}</p>@endif
                        @if (! empty($row['details']))
                            <details class="mt-1 text-sm">
                                <summary class="cursor-pointer">Rincian nilai</summary>
                                <dl class="mt-2 space-y-1">
                                    @foreach ($row['details'] as $detail)
                                        <div class="flex justify-between gap-3"><dt>{{ $detail['name'] }}</dt><dd>{{ $detail['score'] ?? '—' }}</dd></div>
                                    @endforeach
                                </dl>
                            </details>
                        @endif
                    </td>
                    @if ($result['show_score'])<td class="text-right tabular-nums">{{ number_format($row['score'], 2) }}</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ 1 + (int) $result['show_rank'] + (int) $result['show_score'] }}">Belum ada hasil.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

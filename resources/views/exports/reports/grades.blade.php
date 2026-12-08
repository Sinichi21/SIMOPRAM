<table>
    <thead>

        {{-- IDENTITAS LAPORAN --}}

        <tr>
            <th colspan="{{ 7 + ($selectedConfig?->items?->count() ?? 0) }}">
                REKAP NILAI EKSTRAKURIKULER PRAMUKA
            </th>
        </tr>

        <tr>
            <td>Sekolah</td>
            <td data-type="s" colspan="{{ 6 + ($selectedConfig?->items?->count() ?? 0) }}">
                {{ $school->name }}
            </td>
        </tr>

        <tr>
            <td>NPSN</td>
            <td data-type="s" colspan="{{ 6 + ($selectedConfig?->items?->count() ?? 0) }}">
                {{ $school->npsn ?: '-' }}
            </td>
        </tr>

        <tr>
            <td>Tahun Ajaran</td>
            <td data-type="s" colspan="{{ 6 + ($selectedConfig?->items?->count() ?? 0) }}">
                {{ $academicYear?->name ?? '-' }}
            </td>
        </tr>

        <tr>
            <td>Semester</td>
            <td data-type="s" colspan="{{ 6 + ($selectedConfig?->items?->count() ?? 0) }}">
                {{ $semester?->name ?? 'Semua Semester' }}
            </td>
        </tr>

        <tr>
            <td>Kelas</td>
            <td data-type="s" colspan="{{ 6 + ($selectedConfig?->items?->count() ?? 0) }}">
                {{ $classroom?->name ?? 'Semua Kelas' }}
            </td>
        </tr>

        <tr>
            <td>Konfigurasi Nilai</td>
            <td data-type="s" colspan="{{ 6 + ($selectedConfig?->items?->count() ?? 0) }}">
                {{ $selectedConfig?->name ?? '-' }}
            </td>
        </tr>

        <tr>
            <td>Sumber Data</td>
            <td data-type="s" colspan="{{ 6 + $selectedConfig->items->count() }}">{{ $reportSourceLabel }}</td>
        </tr>
        @if ($selectedClosure)
            <tr><td>Versi Snapshot</td><td data-type="s">v{{ $selectedClosure->version }}</td></tr>
            <tr><td>Dikunci Pada</td><td data-type="s">{{ $selectedClosure->locked_at?->format('d/m/Y H:i:s') }}</td></tr>
            <tr><td>Snapshot Checksum</td><td data-type="s">{{ $selectedClosure->snapshot_checksum }}</td></tr>
        @endif
        @if (isset($exportMode))
            <tr><td>Cakupan</td><td data-type="s">{{ $scopeLabel }}</td></tr>
            <tr><td>Waktu pengambilan data</td><td data-type="s">{{ $reportGeneratedAt->format('d/m/Y H:i:s T') }}</td></tr>
            <tr><td>Jumlah anggota</td><td>{{ $students->count() }}</td></tr>
        @endif

        <tr></tr>

        {{-- HEADER TABLE --}}

        <tr>
            <th>No</th>

            <th>NIS</th>

            <th>Nama Siswa</th>

            <th>Kelas</th>

            @foreach (
                $selectedConfig->items
                    ->sortBy('sort_order')
                as $item
            )
                <th data-type="s">
                    {{ $item->factor?->name ?? 'Faktor '.$item->assessment_factor_id }}
                    ({{ number_format(
                        (float) $item->weight,
                        0
                    ) }}%)
                </th>
            @endforeach

            <th>Nilai Akhir</th>

            <th>Predikat</th>

            <th>Deskripsi</th>
        </tr>
    </thead>

    <tbody>
        @forelse ($students as $index => $student)

            @php
                $studentScores =
                    $scores->get(
                        $student->id,
                        collect()
                    );

                $finalGrade =
                    $finalGrades->get(
                        $student->id
                    );

                $enrollment =
                    $student
                        ->enrollments
                        ->firstWhere(
                            'academic_year_id',
                            $selectedConfig
                                ->academic_year_id
                        );
            @endphp

            <tr>
                <td>
                    {{ $index + 1 }}
                </td>

                <td data-type="s">
                    {{ $student->nis }}
                </td>

                <td data-type="s">
                    {{ $student->name }}
                </td>

                <td data-type="s">
                    {{ $enrollment?->classroom?->name ?? '-' }}
                </td>

                @foreach (
                    $selectedConfig->items
                        ->sortBy('sort_order')
                    as $item
                )

                    @php
                        $score =
                            $studentScores
                                ->firstWhere(
                                    'assessment_factor_id',
                                    $item
                                        ->assessment_factor_id
                                );
                    @endphp

                    <td>
                        {{ $score?->score !== null
                            ? number_format(
                                (float) $score->score,
                                2, '.', ''
                            )
                            : '-'
                        }}
                    </td>

                @endforeach

                <td>
                    {{ $finalGrade
                        ? number_format(
                            (float) $finalGrade
                                ->final_score,
                            2
                        )
                        : '-'
                    }}
                </td>

                <td data-type="s">
                    {{ $finalGrade
                        ?->letter_grade
                        ?? '-'
                    }}
                </td>

                <td data-type="s">
                    {{ $finalGrade
                        ?->description
                        ?? '-'
                    }}
                </td>
            </tr>

        @empty

            <tr>
                <td
                    colspan="{{ 7 + $selectedConfig->items->count() }}"
                >
                    Belum ada data siswa.
                </td>
            </tr>

        @endforelse
    </tbody>
</table>

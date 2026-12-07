<flux:modal wire:model="showAttendanceDetail" class="w-full max-w-4xl">
    @if ($attendanceDetail)
        <div class="space-y-3">
            <flux:heading>Detail Perhitungan Kehadiran</flux:heading>
            <flux:text>{{ $attendanceDetail['student'] }} · Latihan rutin</flux:text>
            @unless (config('attendance.verified_scoring'))
                <flux:text>Pratinjau kebijakan verifikasi. Nilai berjalan masih memakai kebijakan sebelumnya.</flux:text>
            @endunless
            <flux:text>
                {{ $attendanceDetail['points'] }} poin · {{ $attendanceDetail['recorded'] }} dari {{ $attendanceDetail['required'] }} presensi wajib tercatat
                · {{ $attendanceDetail['verified'] }} sesi terverifikasi
                · {{ $attendanceDetail['not_participant'] }} sesi di luar kewajiban siswa
            </flux:text>
            <flux:text>
                Sementara {{ $attendanceDetail['provisional'] ?? 'Belum tersedia' }}
                · Resmi {{ $attendanceDetail['official'] ?? 'Belum tersedia' }}
                · Kelengkapan {{ $attendanceDetail['completeness'] === null ? '—' : $attendanceDetail['completeness'].'%' }}
            </flux:text>
            <flux:text>
                Bobot v{{ $attendanceDetail['weight_version'] }}
                @foreach ($attendanceDetail['weights'] as $status => $weight)
                    · {{ ['present' => 'Hadir', 'late' => 'Terlambat', 'sick' => 'Sakit', 'excused' => 'Izin', 'absent' => 'Alpa'][$status] ?? $status }} {{ $weight * 100 }}%
                @endforeach
            </flux:text>
            <flux:text>Revisi sumber {{ $attendanceDetail['fingerprint'] }}</flux:text>
            @foreach ($attendanceDetail['stored'] as $score)
                <flux:text>
                    Nilai tersimpan {{ $score['score'] }} · {{ $score['source'] }}
                    · {{ $score['synced_at'] ?? 'Waktu sinkronisasi belum tersedia' }}
                    · {{ $score['source'] === 'manual' ? 'Override manual' : ($score['version'] === $attendanceDetail['weight_version'] && $score['fingerprint'] === $attendanceDetail['fingerprint'] ? 'Sesuai revisi sumber' : 'Perlu ditinjau') }}
                </flux:text>
            @endforeach
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr><th>Sesi</th><th>Rencana / Aktual</th><th>Pelaksanaan</th><th>Presensi / Sumber</th><th>Poin</th><th>Keterangan</th></tr></thead>
                    <tbody>
                        @foreach ($attendanceDetail['sessions'] as $entry)
                            <tr wire:key="attendance-calculation-{{ $entry['id'] }}">
                                <td>{{ $entry['activity'] }}</td><td>{{ $entry['planned'] ?? '—' }} / {{ $entry['actual'] ?? '—' }}</td>
                                <td>{{ $entry['execution'] }}</td><td>{{ $entry['status'] ?? 'Belum tercatat' }} / {{ $entry['source'] ?? '—' }}</td>
                                <td>{{ $entry['points'] ?? '—' }}</td><td>{{ $entry['reason'] ?? 'Dihitung' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</flux:modal>

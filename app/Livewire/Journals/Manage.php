<?php

namespace App\Livewire\Journals;

use App\Models\Activity;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Journal;
use App\Models\JournalAttachment;
use App\Support\AutosaveChanges;
use App\Support\SchoolContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

class Manage extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $activityId;

    #[Locked]
    public ?int $journalId = null;

    public ?int $attendance_session_id = null;

    public string $objective = '';

    public string $material = '';

    public string $activity_description = '';

    public string $result = '';

    public string $evaluation = '';

    public string $follow_up = '';

    public string $notes = '';

    public array $attachments = [];

    public function mount(
        int $activityId
    ): void {
        $activity = Activity::query()
            ->findOrFail($activityId);

        $this->activityId =
            $activity->id;

        $journal = Journal::query()
            ->where(
                'activity_id',
                $activity->id
            )
            ->first();

        if ($journal) {
            $this->loadJournal(
                $journal
            );

            return;
        }

        $firstSession =
            AttendanceSession::query()
                ->where(
                    'activity_id',
                    $activity->id
                )
                ->orderBy('open_at')
                ->first();

        $this->attendance_session_id =
            $firstSession?->id;
    }

    protected function rules(): array
    {
        $schoolId =
            app(SchoolContext::class)
                ->id();

        return [
            'attendance_session_id' => [
                'nullable',
                'integer',

                Rule::exists(
                    'attendance_sessions',
                    'id'
                )->where(
                    fn ($query) => $query
                        ->where(
                            'school_id',
                            $schoolId
                        )
                        ->where(
                            'activity_id',
                            $this->activityId
                        )
                ),
            ],

            'objective' => [
                'nullable',
                'string',
                'max:5000',
            ],

            'material' => [
                'nullable',
                'string',
                'max:10000',
            ],

            'activity_description' => [
                'required',
                'string',
                'max:20000',
            ],

            'result' => [
                'nullable',
                'string',
                'max:10000',
            ],

            'evaluation' => [
                'nullable',
                'string',
                'max:10000',
            ],

            'follow_up' => [
                'nullable',
                'string',
                'max:10000',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:5000',
            ],

            'attachments' => [
                'array',
                'max:10',
            ],

            'attachments.*' => [
                'bail',
                function (string $attribute, mixed $file, Closure $fail): void {
                    if (! $file instanceof TemporaryUploadedFile || ! $file->exists()) {
                        $fail('File sementara tidak tersedia. Hapus file tersebut dan unggah kembali.');
                    }
                },
                'file',
                'mimes:jpg,jpeg,png,pdf,doc,docx',
                'max:8192',
            ],
        ];
    }

    #[Renderless]
    public function autosave(string $scope, int $activityId, array $changes): array
    {
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId && $this->activityId === $activityId && $scope === AutosaveChanges::scope('journal', $activityId), 409);

        try {
            return DB::transaction(function () use ($schoolId, $activityId, $changes): array {
                $activity = Activity::query()->where('school_id', $schoolId)->lockForUpdate()->findOrFail($activityId);
                $journal = Journal::query()->where('activity_id', $activity->id)->lockForUpdate()->first();
                abort_unless(auth()->user()?->can($journal ? 'journals.update' : 'journals.create'), 403);
                if ($journal && $journal->status !== 'draft') {
                    return ['error' => 'Jurnal harus berstatus draft agar dapat disimpan otomatis.'];
                }

                $rules = array_intersect_key($this->rules(), array_flip([
                    'objective', 'material', 'activity_description', 'result', 'evaluation', 'follow_up', 'notes',
                ]));
                $current = array_replace(array_fill_keys(array_keys($rules), ''),
                    array_map(fn ($value): string => (string) $value, $journal?->only(array_keys($rules)) ?? []));
                ['values' => $values, 'conflicts' => $conflicts] = AutosaveChanges::compare($changes, $current, $rules);
                if ($conflicts !== []) {
                    return ['conflicts' => $conflicts];
                }

                if ($values !== []) {
                    if ($journal) {
                        $journal->update(array_map(fn (string $value): ?string => $this->nullableText($value), $values)
                            + ['updated_by' => auth()->id()]);
                    } else {
                        $fields = array_replace($current, $values);
                        validator($fields, ['activity_description' => $rules['activity_description']])->validate();
                        $session = $this->validateOnly('attendance_session_id')['attendance_session_id'];
                        $journal = Journal::query()->create(array_map(fn (string $value): ?string => $this->nullableText($value), $fields) + [
                            'activity_id' => $activity->id,
                            'attendance_session_id' => $session,
                            'status' => 'draft',
                            'created_by' => auth()->id(),
                            'updated_by' => auth()->id(),
                        ]);
                    }
                }
                if ($journal) {
                    $this->journalId = $journal->id;
                    foreach (array_replace($current, $values) as $field => $value) {
                        $this->{$field} = $value;
                    }
                }

                return ['savedAt' => now()->toIso8601String(), 'values' => array_intersect_key(array_replace($current, $values), $changes)];
            }, 3);
        } catch (ValidationException $exception) {
            return ['error' => $exception->validator->errors()->first()];
        }
    }

    public function save(): void
    {
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId && auth()->user()->can($this->journalId ? 'journals.update' : 'journals.create'), 403);
        abort_if($this->attachments !== [] && ! auth()->user()->can('journals.attachments'), 403);

        $validated = $this->validate();
        $writtenPaths = [];

        try {
            $journal = DB::transaction(function () use ($schoolId, $validated, &$writtenPaths): Journal {
                $activity = Activity::query()->where('school_id', $schoolId)
                    ->lockForUpdate()->findOrFail($this->activityId);

                $journal = Journal::query()->where('activity_id', $activity->id)->lockForUpdate()->first();
                if ($journal?->id !== $this->journalId) {
                    throw ValidationException::withMessages(['attachments' => 'Jurnal berubah sejak formulir dibuka. Muat ulang halaman sebelum menyimpan.']);
                }

                abort_if($journal?->status === 'published' && ! auth()->user()->can('journals.publish'),
                    403, 'Jurnal yang sudah dipublikasikan tidak dapat diubah.');

                $data = [
                    'activity_id' => $activity->id,
                    'attendance_session_id' => $validated['attendance_session_id'] ?: null,
                    'objective' => $this->nullableText($validated['objective']),
                    'material' => $this->nullableText($validated['material']),
                    'activity_description' => trim($validated['activity_description']),
                    'result' => $this->nullableText($validated['result']),
                    'evaluation' => $this->nullableText($validated['evaluation']),
                    'follow_up' => $this->nullableText($validated['follow_up']),
                    'notes' => $this->nullableText($validated['notes']),
                    'updated_by' => auth()->id(),
                ];

                if ($journal) {
                    $journal->update($data);
                } else {
                    $journal = Journal::query()->create($data + ['created_by' => auth()->id(), 'status' => 'draft']);
                }

                $this->storeAttachments($journal, $validated['attachments'], $writtenPaths);

                return $journal;
            });
        } catch (Throwable $exception) {
            if ($writtenPaths !== []) {
                Storage::disk('local')->delete($writtenPaths);
            }

            throw $exception;
        }

        $this->journalId = $journal->id;
        $this->attachments = [];

        session()->flash('success', 'Jurnal kegiatan berhasil disimpan.');
    }

    /**
     * @param  list<TemporaryUploadedFile>  $attachments
     * @param  list<string>  $writtenPaths
     */
    protected function storeAttachments(Journal $journal, array $attachments, array &$writtenPaths): void
    {
        $disk = Storage::disk('local');
        foreach ($attachments as $attachment) {
            $uploadKey = hash('sha256', $attachment->getFilename());
            $directory = "journal-uploads/{$journal->school_id}/{$journal->id}/{$uploadKey}";

            if ($journal->attachments()->whereLike('path', $directory.'/%')->exists()) {
                continue;
            }

            $path = $directory.'/'.Str::uuid();
            $writtenPaths[] = $path;
            $stream = $attachment->readStream();

            try {
                if (! is_resource($stream) || ! $disk->put($path, $stream)) {
                    throw ValidationException::withMessages(['attachments' => 'Lampiran gagal disimpan. Silakan coba kembali.']);
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $journal->attachments()->create([
                'uploaded_by' => auth()->id(),
                'original_name' => $attachment->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $attachment->getMimeType(),
                'size_bytes' => $attachment->getSize(),
            ]);
        }
    }

    public function deleteAttachment(
        int $id
    ): void {
        abort_unless(
            auth()->user()->can(
                'journals.attachments'
            ),
            403
        );

        $attachment =
            JournalAttachment::query()
                ->where(
                    'journal_id',
                    $this->journalId
                )
                ->findOrFail($id);

        Storage::disk($attachment->storageDisk())
            ->delete(
                $attachment->path
            );

        $attachment->delete();

        session()->flash(
            'success',
            'Lampiran berhasil dihapus.'
        );
    }

    public function publish(): void
    {
        abort_unless(
            auth()->user()->can(
                'journals.publish'
            ),
            403
        );

        $journal =
            Journal::query()
                ->findOrFail(
                    $this->journalId
                );

        $journal->update([
            'status' => 'published',

            'published_at' => now(),

            'updated_by' => auth()->id(),
        ]);

        session()->flash(
            'success',
            'Jurnal berhasil dipublikasikan.'
        );
    }

    public function returnToDraft(): void
    {
        abort_unless(
            auth()->user()->can(
                'journals.publish'
            ),
            403
        );

        $journal =
            Journal::query()
                ->findOrFail(
                    $this->journalId
                );

        $journal->update([
            'status' => 'draft',

            'published_at' => null,

            'updated_by' => auth()->id(),
        ]);

        session()->flash(
            'success',
            'Jurnal dikembalikan menjadi draft.'
        );
    }

    protected function loadJournal(
        Journal $journal
    ): void {
        $this->journalId =
            $journal->id;

        $this->attendance_session_id =
            $journal
                ->attendance_session_id;

        $this->objective =
            $journal->objective ?? '';

        $this->material =
            $journal->material ?? '';

        $this->activity_description =
            $journal
                ->activity_description;

        $this->result =
            $journal->result ?? '';

        $this->evaluation =
            $journal->evaluation ?? '';

        $this->follow_up =
            $journal->follow_up ?? '';

        $this->notes =
            $journal->notes ?? '';
    }

    protected function nullableText(
        ?string $value
    ): ?string {
        $value = trim(
            $value ?? ''
        );

        return $value === ''
            ? null
            : $value;
    }

    protected function attendanceStats(): array
    {
        if (
            ! $this->attendance_session_id
        ) {
            return [
                'participants' => 0,
                'present' => 0,
                'late' => 0,
                'sick' => 0,
                'excused' => 0,
                'absent' => 0,
                'unrecorded' => 0,
            ];
        }

        $session =
            AttendanceSession::query()
                ->withCount('participants')
                ->where(
                    'activity_id',
                    $this->activityId
                )
                ->find(
                    $this->attendance_session_id
                );

        if (! $session) {
            return [
                'participants' => 0,
                'present' => 0,
                'late' => 0,
                'sick' => 0,
                'excused' => 0,
                'absent' => 0,
                'unrecorded' => 0,
            ];
        }

        $counts =
            Attendance::query()
                ->where(
                    'attendance_session_id',
                    $session->id
                )
                ->selectRaw(
                    'status, COUNT(*) as total'
                )
                ->groupBy('status')
                ->pluck(
                    'total',
                    'status'
                );

        $recorded =
            $counts->sum();

        return [
            'participants' => $session
                ->participants_count,

            'present' => (int)
                ($counts['present'] ?? 0),

            'late' => (int)
                ($counts['late'] ?? 0),

            'sick' => (int)
                ($counts['sick'] ?? 0),

            'excused' => (int)
                ($counts['excused'] ?? 0),

            'absent' => (int)
                ($counts['absent'] ?? 0),

            'unrecorded' => max(
                0,
                $session
                    ->participants_count
                -
                $recorded
            ),
        ];
    }

    public function render()
    {
        $activity =
            Activity::query()
                ->with([
                    'academicYear',
                    'semester',
                    'coaches',
                ])
                ->findOrFail(
                    $this->activityId
                );

        $attendanceSessions =
            AttendanceSession::query()
                ->where(
                    'activity_id',
                    $activity->id
                )
                ->orderBy('open_at')
                ->get();

        $journal =
            $this->journalId
                ? Journal::query()
                    ->with('attachments')
                    ->find(
                        $this->journalId
                    )
                : null;

        $attendanceStats =
            $this->attendanceStats();

        return view(
            'livewire.journals.manage',
            compact(
                'activity',
                'attendanceSessions',
                'journal',
                'attendanceStats'
            )
        );
    }
}

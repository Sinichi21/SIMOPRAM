<?php

namespace App\Services;

use App\Models\ActivityRegistration;
use App\Models\Coach;
use App\Models\DocumentBatch;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\ScoutUnitMember;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentScoutLevel;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class BulkDocumentRegistry
{
    public function __construct(
        private ExternalDocumentRegistry $registry,
        private AssessmentAuditService $audit,
        private ReportVerificationService $verification,
        private DocumentIssuanceLimits $limits,
    ) {}

    public function recipientCandidates(string $search = '', ?int $classroomId = null, ?int $levelId = null, ?int $unitId = null, ?int $groupId = null, string $membership = '', string $status = 'active', ?int $activityId = null): QueryBuilder
    {
        $schoolId = $this->schoolId();
        $students = Student::query()->where('school_id', $schoolId)
            ->when($status === 'active', fn (Builder $query) => $query->where('status', 'active'))
            ->when($status === 'inactive', fn (Builder $query) => $query->where('status', '<>', 'active'));
        $this->filterStudents($students, $schoolId, $classroomId, $levelId, $unitId, $groupId);
        $coaches = Coach::query()->where('school_id', $schoolId)
            ->when($status !== '', fn (Builder $query) => $query->where('is_active', $status === 'active'));
        if ($activityId) {
            $registration = ActivityRegistration::query()->where('activity_id', $activityId)->where('status', 'active')
                ->whereHas('activity', fn (Builder $activity) => $activity->where('school_id', $schoolId))
                ->where(fn (Builder $query) => $query->whereNull('entry_id')->orWhereHas('entry', fn (Builder $entry) => $entry->where('status', 'validated')));
            $students->whereExists((clone $registration)->selectRaw('1')->whereColumn('student_id', 'students.id')->toBase());
            $coaches->whereExists((clone $registration)->selectRaw('1')->whereColumn('coach_id', 'coaches.id')->toBase());
        }

        if ($membership === 'coach') {
            $students->whereRaw('1 = 0');
        }
        if ($membership === 'student' || $classroomId || $levelId || $unitId || $groupId) {
            $coaches->whereRaw('1 = 0');
        }

        $profiles = $students->selectRaw("CASE WHEN person_id IS NULL THEN 'student' ELSE 'person' END AS identity_type, COALESCE(person_id, id) AS identity_id, name, 'student' AS membership, CASE WHEN status = 'active' THEN 1 ELSE 0 END AS active")
            ->addSelect([
                'class_name' => StudentEnrollment::query()->select('classrooms.name')
                    ->join('classrooms', 'classrooms.id', '=', 'student_enrollments.classroom_id')
                    ->where('classrooms.school_id', $schoolId)->whereNull('classrooms.deleted_at')
                    ->whereColumn('student_enrollments.student_id', 'students.id')->where('student_enrollments.status', 'active')
                    ->when($classroomId, fn (Builder $query) => $query->where('classroom_id', $classroomId))->latest('student_enrollments.id')->limit(1),
                'level_name' => StudentScoutLevel::query()->select('scout_levels.name')
                    ->join('scout_levels', 'scout_levels.id', '=', 'student_scout_levels.scout_level_id')
                    ->whereColumn('student_scout_levels.student_id', 'students.id')->where('student_scout_levels.is_active', true)
                    ->when($levelId, fn (Builder $query) => $query->where('scout_level_id', $levelId))->latest('student_scout_levels.id')->limit(1),
                'unit_name' => ScoutUnitMember::query()->select('scout_units.name')
                    ->join('scout_units', 'scout_units.id', '=', 'scout_unit_members.scout_unit_id')
                    ->where('scout_units.school_id', $schoolId)->where('scout_units.is_active', true)->whereNull('scout_units.deleted_at')
                    ->whereColumn('scout_unit_members.student_id', 'students.id')->whereNull('scout_unit_members.left_at')
                    ->when($unitId, fn (Builder $query) => $query->where('scout_unit_id', $unitId))
                    ->when($groupId, fn (Builder $query) => $query->where('scout_units.scout_group_id', $groupId))->latest('scout_unit_members.id')->limit(1),
            ])->toBase()->unionAll($coaches->selectRaw("CASE WHEN person_id IS NULL THEN 'coach' ELSE 'person' END AS identity_type, COALESCE(person_id, id) AS identity_id, name, 'coach' AS membership, is_active AS active, position AS class_name, NULL AS level_name, NULL AS unit_name")->toBase());
        $matches = DB::query()->fromSub($profiles, 'profiles');
        foreach (preg_split('/\s+/u', trim(mb_substr($search, 0, 100)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $pattern = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $matches->where(function (QueryBuilder $query) use ($pattern): void {
                $query->whereRaw("profiles.name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereExists(DB::table('people')->selectRaw('1')
                        ->where('profiles.identity_type', 'person')
                        ->whereColumn('people.id', 'profiles.identity_id')
                        ->whereRaw("people.name LIKE ? ESCAPE '!'", [$pattern]));
            });
        }

        return DB::query()->fromSub(
            $matches->selectRaw("
                identity_type, identity_id,
                COALESCE(MIN(CASE WHEN membership = 'student' THEN name END), MIN(name)) AS name,
                MAX(membership) AS membership, MAX(active) AS active,
                CASE WHEN MAX(membership) = 'student' THEN MIN(CASE WHEN membership = 'student' THEN class_name END) ELSE MIN(class_name) END AS class_name,
                MIN(level_name) AS level_name, MIN(unit_name) AS unit_name
            ")->groupBy('identity_type', 'identity_id'),
            'recipients'
        )->orderBy('name')->orderBy('identity_type')->orderBy('identity_id');
    }

    public function whereRecipientKeys(QueryBuilder $query, array $keys): QueryBuilder
    {
        $idsByType = [];
        foreach ($keys as $key) {
            if (preg_match('/^(person|student|coach):([1-9][0-9]*)$/D', $key, $parts) === 1) {
                $idsByType[$parts[1]][] = (int) $parts[2];
            }
        }

        return $query->where(function (QueryBuilder $query) use ($idsByType): void {
            $query->whereRaw('1 = 0');
            foreach ($idsByType as $type => $ids) {
                $query->orWhere(fn (QueryBuilder $identity) => $identity->where('identity_type', $type)->whereIntegerInRaw('identity_id', $ids));
            }
        });
    }

    private function filterStudents(Builder $profiles, int $schoolId, ?int $classroomId, ?int $levelId, ?int $unitId, ?int $groupId): void
    {
        $profiles->when($classroomId, fn (Builder $profiles) => $profiles->whereHas('enrollments', fn (Builder $enrollments) => $enrollments
            ->where('school_id', $schoolId)->where('classroom_id', $classroomId)->where('status', 'active')))
            ->when($levelId, fn (Builder $profiles) => $profiles->whereHas('scoutLevelHistories', fn (Builder $levels) => $levels
                ->where('school_id', $schoolId)->where('scout_level_id', $levelId)->where('is_active', true)))
            ->when($unitId || $groupId, fn (Builder $profiles) => $profiles->whereHas('scoutUnitMembers', fn (Builder $members) => $members
                ->where('school_id', $schoolId)->whereNull('left_at')->whereHas('scoutUnit', fn (Builder $units) => $units
                ->where('school_id', $schoolId)->where('is_active', true)
                ->when($unitId, fn (Builder $units) => $units->whereKey($unitId))
                ->when($groupId, fn (Builder $units) => $units->where('scout_group_id', $groupId)))));
    }

    /** @return list<string> */
    public function externalNames(string $names): array
    {
        return collect(preg_split('/\R/u', $names) ?: [])
            ->map(fn (string $name): string => trim($name))
            ->filter(fn (string $name): bool => $name !== '')
            ->unique(fn (string $name): string => mb_strtolower($name))
            ->values()->all();
    }

    /** @param list<int|string> $personIds */
    public function recipients(array $personIds, string $externalNames, string $mode = 'collective', int $otherRecipients = 0): array
    {
        if (mb_strlen($externalNames) > DocumentIssuanceLimits::MAX_EXTERNAL_INPUT) {
            throw ValidationException::withMessages(['bulkExternalNames' => 'Daftar nama penerima eksternal terlalu panjang.']);
        }
        $keys = array_unique(array_map(fn (int|string $id): string => is_numeric($id) ? 'person:'.$id : $id, $personIds));
        $names = $this->externalNames($externalNames);
        $this->assertRecipientLimit(count($keys) + count($names) + $otherRecipients, $mode);
        $people = $this->whereRecipientKeys($this->recipientCandidates(status: ''), $keys)->get();
        if ($people->count() !== count($keys)) {
            throw ValidationException::withMessages(['bulkPersonIds' => 'Penerima tidak ditemukan atau tidak dapat diakses.']);
        }

        $registered = $people->map(fn (object $person): array => [
            'person_id' => $person->identity_type === 'person' ? (int) $person->identity_id : null,
            'identity_type' => $person->identity_type,
            'identity_id' => (int) $person->identity_id,
            'name' => $person->name,
            'membership' => $person->membership,
            'class_name' => $person->membership === 'student' ? $person->class_name : null,
            'position' => $person->membership === 'coach' ? $person->class_name : null,
            'scout_level' => $person->level_name,
            'unit_name' => $person->unit_name,
            'type' => 'registered',
        ]);
        $external = collect($names)
            ->map(fn (string $name): array => ['person_id' => null, 'name' => $name, 'type' => 'external']);
        $recipients = $registered->concat($external);

        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages(['bulkExternalNames' => 'Silakan pilih minimal satu penerima.']);
        }
        if ($recipients->contains(fn (array $item): bool => mb_strlen($item['name']) > DocumentIssuanceLimits::MAX_NAME_LENGTH)) {
            throw ValidationException::withMessages(['bulkExternalNames' => 'Setiap nama penerima maksimal 255 karakter.']);
        }

        return $recipients->values()->all();
    }

    public function assertRecipientLimit(int $count, string $mode): void
    {
        $limit = $this->limits->limit($mode);
        if ($count > $limit) {
            throw ValidationException::withMessages(['bulkExternalNames' => 'Daftar penerima melebihi batas '.$limit.' orang.']);
        }
    }

    public function create(array $data, string $mode, ?string $groupName, array $personIds, string $externalNames, string $token, string $status): DocumentBatch
    {
        $schoolId = $this->schoolId();
        abort_unless(in_array($mode, ['individual', 'collective'], true), 422);
        abort_unless(in_array($status, ['draft', 'reserved', 'issued'], true), 422);

        return DB::transaction(function () use ($schoolId, $data, $mode, $groupName, $personIds, $externalNames, $token, $status): DocumentBatch {
            School::query()->lockForUpdate()->findOrFail($schoolId);
            $existing = DocumentBatch::query()->where('school_id', $schoolId)->where('code', $token)->first();
            if ($existing) {
                abort_unless((int) $existing->created_by === (int) auth()->id() && $existing->mode === $mode, 409);

                return $existing;
            }

            if (isset($data['assessment_recap'])) {
                $recap = app(ActivityAssessmentWorkspace::class)->issuanceRecap($data['assessment_recap']['id'], $schoolId, lock: true);
                if (($recap->snapshot['version'] ?? null) !== $data['assessment_recap']['version']) {
                    throw ValidationException::withMessages(['registry' => 'Rekap telah berubah. Buka wizard dari hasil final terbaru.']);
                }
            }

            $recipients = $this->recipients($personIds, $externalNames, $mode);
            $batch = DocumentBatch::query()->create([
                'school_id' => $schoolId,
                'created_by' => auth()->id(),
                'code' => $token,
                'title' => $data['title'],
                'mode' => $mode,
                'status' => $status,
            ]);

            if ($mode === 'collective') {
                $this->registry->register([
                    ...$data,
                    'recipient' => $groupName,
                    'recipient_mode' => $mode,
                    'recipients' => $recipients,
                ], $status, bin2hex(random_bytes(24)), $batch->id);
            } else {
                foreach (array_chunk($recipients, $this->limits->values()['chunk_size']) as $chunk) {
                    $this->registry->registerIndividualChunk($batch, $data, $chunk);
                }
            }

            $this->record($batch);

            return $batch;
        }, 3);
    }

    public function transition(int $batchId, string $status, ?string $reason): DocumentBatch
    {
        $schoolId = $this->schoolId();

        return DB::transaction(function () use ($schoolId, $batchId, $status, $reason): DocumentBatch {
            School::query()->lockForUpdate()->findOrFail($schoolId);
            $batch = DocumentBatch::query()->where('school_id', $schoolId)->lockForUpdate()->find($batchId);
            abort_unless($batch, 404);
            if ($batch->status === $status) {
                return $batch;
            }

            $allowed = match ($batch->status) {
                'draft' => ['reserved', 'issued', 'cancelled'],
                'reserved' => ['issued', 'cancelled'],
                default => [],
            };
            abort_unless(in_array($status, $allowed, true), 409);
            $documents = $batch->documents()->where('school_id', $schoolId);
            abort_unless((clone $documents)->exists(), 409, 'Batch belum memiliki dokumen.');

            foreach ($documents->select('id')->lazyById($this->limits->values()['chunk_size']) as $document) {
                $this->registry->transition($document->id, $status, $reason, $batch->id);
            }

            $batch->update(['status' => $status]);
            $this->record($batch);

            return $batch;
        }, 3);
    }

    public function export(int $batchId, string $format): StreamedResponse
    {
        $schoolId = $this->schoolId();
        abort_unless(auth()->user()?->can('reports.export'), 403);
        $mimeType = match ($format) {
            'csv' => 'text/csv; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'zip' => 'application/zip',
            default => abort(422),
        };
        $batch = DocumentBatch::query()->where('school_id', $schoolId)->find($batchId);
        abort_unless($batch, 404);
        abort_unless(in_array($batch->status, ['reserved', 'issued'], true), 409);
        $documents = $batch->documents()->where('school_id', $schoolId)->where('registry_status', $batch->status)
            ->whereNull('revoked_at')->orderBy('id')->get();
        if ($batch->status === 'issued') {
            $latest = ReportVerification::query()->where('school_id', $schoolId)->where('revision_state', 'published')
                ->whereIn('revision_root_id', $documents->modelKeys())->orderByDesc('revision')->get()
                ->unique('revision_root_id')->keyBy('revision_root_id');
            $documents = $documents->map(fn (ReportVerification $document) => $latest->get($document->id, $document));
        }
        $this->audit->record(action: 'document.bulk.export_'.$format, subject: $batch, module: 'report_verification');

        $hasPng = extension_loaded('gd');
        $schoolName = app(SchoolContext::class)->school()?->name;
        $rows = [['document_id', 'document_number', 'document_date', 'recipient_name', 'recipient_type', 'school_name', 'award_title', 'award_category', 'event_name', 'signatory_name', 'signatory_position', 'verification_url', 'qr_filename', 'batch_code']];
        $signatoryCount = $documents->max(fn ($document): int => count($document->metadata['signatories'] ?? [])) ?? 0;
        for ($index = 1; $index <= $signatoryCount; $index++) {
            array_push($rows[0], "signatory_{$index}_name", "signatory_{$index}_position");
        }
        $rows[0][] = 'document_type';
        foreach ($documents as $document) {
            $metadata = $document->metadata;
            $row = [
                $document->id,
                $document->document_number,
                $metadata['document_date'],
                $metadata['recipient'],
                $batch->mode === 'collective' ? 'collective' : $metadata['recipients'][0]['type'],
                $schoolName,
                $document->title,
                $metadata['award_category'] ?? $metadata['type_name'] ?? '',
                $metadata['event_name'] ?? '',
                $metadata['signatories'][0]['name'] ?? $metadata['signatory'] ?? '',
                $metadata['signatories'][0]['position'] ?? $metadata['signatory_position'] ?? '',
                $this->verification->publicUrl($document),
                $document->code.($hasPng ? '.png' : '.svg'),
                'BATCH-'.$batch->id,
            ];
            for ($index = 0; $index < $signatoryCount; $index++) {
                array_push($row, $metadata['signatories'][$index]['name'] ?? '', $metadata['signatories'][$index]['position'] ?? '');
            }
            $row[] = $document->documentTypeLabel();
            $rows[] = $row;
        }

        return response()->streamDownload(function () use ($batch, $documents, $format, $rows, $hasPng): void {
            if ($format === 'xlsx') {
                echo $this->xlsx($rows);

                return;
            }

            if ($format === 'zip') {
                $path = tempnam(sys_get_temp_dir(), 'simpram-qr-');
                if ($path === false) {
                    throw new \RuntimeException('File ZIP sementara tidak dapat dibuat.');
                }

                try {
                    $zip = new ZipArchive;
                    if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                        throw new \RuntimeException('Arsip ZIP tidak dapat dibuka.');
                    }

                    $folder = 'BATCH-'.$batch->id.'/';
                    $csv = $this->csv($rows);
                    if (! $zip->addFromString($folder.'manifest.csv', $csv)
                        || ! $zip->addFromString($folder.'data-piagam.csv', $csv)
                        || ! $zip->addFromString($folder.'data-piagam.xlsx', $this->xlsx($rows))) {
                        throw new \RuntimeException('Data penerbitan tidak dapat dimasukkan ke arsip ZIP.');
                    }
                    foreach ($documents as $document) {
                        foreach ($hasPng ? ['svg', 'png'] : ['svg'] as $imageFormat) {
                            $dataUri = $this->verification->qrDataUri($document, $imageFormat);
                            $binary = base64_decode(explode(',', $dataUri, 2)[1], true);
                            if ($binary === false || ! $zip->addFromString($folder.'qr-'.$imageFormat.'/'.$document->code.'.'.$imageFormat, $binary)) {
                                throw new \RuntimeException('QR tidak dapat dimasukkan ke arsip ZIP.');
                            }
                        }
                    }
                    if (! $zip->close()) {
                        throw new \RuntimeException('Arsip ZIP tidak dapat disimpan.');
                    }
                    readfile($path);
                } finally {
                    unset($zip);
                    unlink($path);
                }

                return;
            }

            echo $this->csv($rows);
        }, 'batch-'.$batch->id.'.'.$format, ['Content-Type' => $mimeType, 'Cache-Control' => 'private, no-store']);
    }

    public function addIssuedRecipient(string $code, string $identity): ReportVerification
    {
        $schoolId = $this->schoolId();

        return DB::transaction(function () use ($code, $identity, $schoolId): ReportVerification {
            School::query()->lockForUpdate()->findOrFail($schoolId);
            $document = ReportVerification::query()->where('school_id', $schoolId)
                ->where('registry_status', 'issued')->where('code', $code)->firstOrFail();
            $root = ReportVerification::query()->where('school_id', $schoolId)->lockForUpdate()
                ->findOrFail($document->revision_root_id ?? $document->id);
            abort_if($root->isRevoked(), 409);
            $batch = DocumentBatch::query()->where('school_id', $schoolId)->where('status', 'issued')
                ->where('mode', 'individual')->lockForUpdate()->findOrFail($root->document_batch_id);
            $recipient = $this->recipients([$identity], '', 'individual')[0];
            $existing = DB::table('document_recipient_links')->join('report_verifications', 'report_verifications.id', '=', 'document_recipient_links.report_verification_id')
                ->where('report_verifications.school_id', $schoolId)->where('document_batch_id', $batch->id)
                ->where('identity_type', $recipient['identity_type'])->where('identity_id', $recipient['identity_id'])
                ->value('report_verifications.id');
            if ($existing !== null) {
                return ReportVerification::query()->findOrFail($existing);
            }
            $this->assertRecipientLimit($batch->documents()->where('school_id', $schoolId)->count() + 1, 'individual');
            $current = app(RegistryDocumentRevision::class)->current($root);
            $added = $this->registry->register([
                ...$current->metadata, 'recipient' => $recipient['name'], 'recipients' => [$recipient],
            ], 'issued', bin2hex(random_bytes(24)), $batch->id);
            $this->audit->record(action: 'document.bulk.recipient_added', subject: $batch,
                newValues: ['document_id' => $added->id], module: 'report_verification');

            return $added;
        }, 3);
    }

    public function csv(array $rows): string
    {
        $output = fopen('php://memory', 'w+b');
        fwrite($output, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($output, array_map(function (int|string|null $value): string {
                $value = (string) $value;

                return preg_match('/^(?:\s*[=+\-@]|[\t\r\n])/u', $value) === 1 ? "'".$value : $value;
            }, $row), escape: '');
        }
        rewind($output);
        $contents = stream_get_contents($output);
        fclose($output);

        return $contents;
    }

    public function xlsx(array $rows): string
    {
        $output = fopen('php://memory', 'w+b');
        $workbook = new Spreadsheet;
        try {
            $sheet = $workbook->getActiveSheet();
            foreach ($rows as $rowIndex => $row) {
                foreach ($row as $columnIndex => $value) {
                    $sheet->setCellValueExplicit([$columnIndex + 1, $rowIndex + 1], (string) $value, DataType::TYPE_STRING);
                }
            }
            (new Xlsx($workbook))->save($output);
            rewind($output);

            return stream_get_contents($output);
        } finally {
            fclose($output);
            $workbook->disconnectWorksheets();
        }
    }

    private function record(DocumentBatch $batch): void
    {
        $this->audit->record(
            action: 'document.bulk.'.$batch->status,
            subject: $batch,
            newValues: ['status' => $batch->status],
            module: 'report_verification',
        );
    }

    private function schoolId(): int
    {
        abort_unless(auth()->user()?->can('report_verifications.view') && auth()->user()?->can('report_verifications.manage'), 403);
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 409, 'Pilih sekolah aktif terlebih dahulu.');

        return $schoolId;
    }
}

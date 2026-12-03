<?php

namespace App\Services;

use App\Models\DocumentBatch;
use App\Models\Letter;
use App\Models\LetterField;
use App\Models\LetterType;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\User;
use App\Notifications\DocumentIssued;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExternalDocumentRegistry
{
    public function __construct(
        private LetterNumberService $numbers,
        private ReportVerificationService $verification,
        private AssessmentAuditService $audit,
        private DocumentIssuanceLimits $limits,
    ) {}

    /** @param array{title:string, type_id:int, field_id:int, administration_type:string, document_date:string, recipient:string, security_classification:string, signatory?:?string, signatory_position?:?string, notes?:?string} $data */
    public function register(array $data, string $status, string $token, ?int $batchId = null): ReportVerification
    {
        $schoolId = $this->schoolId();
        abort_unless(in_array($status, ['draft', 'reserved', 'issued'], true), 422);

        return DB::transaction(function () use ($schoolId, $data, $status, $token, $batchId): ReportVerification {
            School::query()->lockForUpdate()->findOrFail($schoolId);
            $existing = ReportVerification::query()->where('school_id', $schoolId)->whereNotNull('registry_status')->where('code', $token)->first();
            if ($existing) {
                return $existing;
            }

            if ($batchId === null) {
                $limit = $this->limits->limit('collective');
                if (count($data['recipients'] ?? []) > $limit) {
                    throw ValidationException::withMessages(['bulkExternalNames' => 'Daftar penerima melebihi batas '.$limit.' orang.']);
                }
            }

            $type = $this->activeType($schoolId, (int) $data['type_id']);
            $field = LetterField::query()->where('school_id', $schoolId)->where('is_active', true)->findOrFail($data['field_id']);

            return $this->saveNew($schoolId, $data, $status, $token, $batchId, $type, $field);
        }, 3);
    }

    /**
     * Called inside the batch creation transaction with the school row locked.
     *
     * @param  list<array>  $recipients
     */
    public function registerIndividualChunk(DocumentBatch $batch, array $data, array $recipients): void
    {
        $schoolId = $this->schoolId();
        abort_unless((int) $batch->school_id === $schoolId && $batch->mode === 'individual' && DB::transactionLevel() > 0, 409);
        $type = $this->activeType($schoolId, (int) $data['type_id']);
        $field = LetterField::query()->where('school_id', $schoolId)->where('is_active', true)->findOrFail($data['field_id']);
        $numbers = [];
        if ($batch->status !== 'draft') {
            $numbers = $this->numbers->nextOutgoingNumbers($schoolId, Carbon::parse($data['document_date']), $type, $field,
                $data['administration_type'], count($recipients));
            $this->assertNumbersAvailable($schoolId, $numbers);
        }
        foreach ($recipients as $index => $recipient) {
            $this->saveNew($schoolId, [
                ...$data,
                'recipient' => $recipient['name'],
                'recipient_mode' => 'individual',
                'recipients' => [$recipient],
            ], $batch->status, bin2hex(random_bytes(24)), $batch->id, $type, $field, $numbers[$index] ?? null);
        }
    }

    private function saveNew(int $schoolId, array $data, string $status, string $token, ?int $batchId, LetterType $type, LetterField $field, ?string $allocatedNumber = null): ReportVerification
    {
        $document = new ReportVerification;
        $document->forceFill([
            'school_id' => $schoolId,
            'letter_type_id' => $type->id,
            'document_batch_id' => $batchId,
            'code' => $token,
            'document_type' => 'external',
            'title' => $data['title'],
            'metadata' => [
                ...$data,
                'type_name' => $type->name,
                'field_name' => $field->name,
            ],
        ]);

        $this->saveStatus($document, $status, $type, $field, $allocatedNumber);
        $links = [];
        foreach ($data['recipients'] ?? [] as $recipient) {
            if (($recipient['type'] ?? null) === 'registered' && isset($recipient['identity_type'], $recipient['identity_id'])) {
                $links[] = [
                    'report_verification_id' => $document->id,
                    'identity_type' => $recipient['identity_type'],
                    'identity_id' => $recipient['identity_id'],
                ];
            }
        }
        foreach (array_chunk($links, 200) as $chunk) {
            DB::table('document_recipient_links')->insert($chunk);
        }

        return $document;
    }

    public function transition(int $documentId, string $status, ?string $reason = null, ?int $batchId = null): ReportVerification
    {
        $schoolId = $this->schoolId();

        return DB::transaction(function () use ($schoolId, $documentId, $status, $reason, $batchId): ReportVerification {
            School::query()->lockForUpdate()->findOrFail($schoolId);
            $document = ReportVerification::query()->where('school_id', $schoolId)
                ->whereNotNull('registry_status')->whereNull('revision_root_id')->lockForUpdate()->findOrFail($documentId);
            abort_unless($document->document_batch_id === $batchId, 409, 'Kelola dokumen ini melalui batch penerbitan.');
            $allowed = match ($document->registry_status) {
                'draft' => ['reserved', 'issued', 'cancelled'],
                'reserved' => ['issued', 'cancelled'],
                default => [],
            };
            abort_unless(in_array($status, $allowed, true), 409, 'Status dokumen sudah berubah.');

            if ($status === 'cancelled') {
                if (mb_strlen(trim((string) $reason)) < 5 || mb_strlen((string) $reason) > 2000) {
                    throw ValidationException::withMessages(['registryCancellationReason' => 'Alasan pembatalan harus berisi 5–2000 karakter.']);
                }

                $document->forceFill(['revocation_reason' => trim((string) $reason)]);
            }

            return $this->saveStatus($document, $status);
        }, 3);
    }

    private function saveStatus(ReportVerification $document, string $status, ?LetterType $type = null, ?LetterField $field = null, ?string $allocatedNumber = null): ReportVerification
    {
        $previousStatus = $document->registry_status;
        if (in_array($status, ['reserved', 'issued'], true) && $document->external_number === null) {
            if ($allocatedNumber === null) {
                $metadata = $document->metadata;
                $type ??= $this->activeType($document->school_id, (int) $metadata['type_id']);
                $field ??= LetterField::query()->where('school_id', $document->school_id)->where('is_active', true)->findOrFail($metadata['field_id']);
                $allocatedNumber = $this->numbers->nextOutgoing($document->school_id, Carbon::parse($metadata['document_date']), $type, $field, $metadata['administration_type']);
                $this->assertNumbersAvailable($document->school_id, [$allocatedNumber]);
            }

            $document->forceFill(['external_number' => $allocatedNumber, 'document_number' => $allocatedNumber]);
        }

        if (in_array($status, ['reserved', 'issued'], true) && $document->snapshot_checksum === null) {
            $document->forceFill(['snapshot_checksum' => $this->verification->contentChecksum([$document->document_number, $document->title, $document->metadata])]);
        }
        if ($status === 'issued') {
            $document->forceFill([
                'issued_at' => now(),
                'issued_by' => auth()->id(),
            ]);
        }

        $document->forceFill(['registry_status' => $status])->save();
        if (in_array($status, ['reserved', 'issued'], true)) {
            app(DocumentRecipientCode::class)->prepare($document);
        }
        if ($status === 'issued') {
            $this->notifyRecipients($document);
        }
        $this->audit->record(
            action: 'document.external.'.$status,
            subject: $document,
            oldValues: ['status' => $previousStatus],
            newValues: ['status' => $status, 'number' => $document->document_number],
            metadata: $status === 'cancelled' ? ['reason' => $document->revocation_reason] : null,
            module: 'report_verification',
        );

        return $document;
    }

    /** @param list<string> $numbers */
    private function assertNumbersAvailable(int $schoolId, array $numbers): void
    {
        if (count(array_unique($numbers)) !== count($numbers)
            || ReportVerification::query()->where('school_id', $schoolId)->whereIn('document_number', $numbers)->exists()
            || Letter::query()->where('school_id', $schoolId)->where('direction', 'outgoing')->whereIn('letter_number', $numbers)->exists()) {
            throw ValidationException::withMessages(['registry' => 'Nomor sudah digunakan. Periksa pengaturan penomoran persuratan.']);
        }
    }

    public function notifyRecipients(ReportVerification $document, ?array $recipients = null, ?string $title = null): void
    {
        $identities = collect($recipients ?? $document->metadata['recipients'] ?? [])
            ->where('type', 'registered')->groupBy('identity_type');
        if ($identities->isEmpty()) {
            return;
        }

        $schoolId = $document->school_id;
        $people = $identities->get('person', collect())->pluck('identity_id');
        $students = $identities->get('student', collect())->pluck('identity_id');
        $coaches = $identities->get('coach', collect())->pluck('identity_id');
        User::query()->where('is_active', true)
            ->whereHas('schoolMemberships', fn (Builder $membership) => $membership
                ->where('school_id', $schoolId)->where('is_active', true)->whereNull('left_at'))
            ->where(fn (Builder $user) => $user
                ->whereIn('person_id', $people)
                ->orWhereHas('student', fn (Builder $student) => $student->where('school_id', $schoolId)
                    ->where(fn (Builder $identity) => $identity->whereIn('id', $students)->orWhereIn('person_id', $people)))
                ->orWhereHas('coach', fn (Builder $coach) => $coach->where('school_id', $schoolId)
                    ->where(fn (Builder $identity) => $identity->whereIn('id', $coaches)->orWhereIn('person_id', $people))))
            ->eachById(fn (User $recipient) => $recipient->notify($title === null
                ? new DocumentIssued($schoolId) : new DocumentIssued($schoolId, $title)), 100);
    }

    private function schoolId(): int
    {
        abort_unless(auth()->user()?->can('report_verifications.view') && auth()->user()?->can('report_verifications.manage'), 403);
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 409, 'Pilih sekolah aktif terlebih dahulu.');

        return $schoolId;
    }

    private function activeType(int $schoolId, int $id): LetterType
    {
        $type = LetterType::query()->visibleTo($schoolId)->where('is_active', true)->lockForUpdate()->find($id);
        if ($type === null) {
            throw ValidationException::withMessages(['registry' => 'Jenis dokumen tidak aktif atau tidak tersedia untuk sekolah ini.']);
        }

        return $type;
    }
}

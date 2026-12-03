<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ReportVerification extends Model
{
    protected $fillable = [
        'school_id',
        'semester_closure_id',
        'source_id',
        'source_type',
        'code',
        'document_type',
        'revision',
        'series_key',
        'replaces_id',
        'superseded_by_id',
        'document_number',
        'title',
        'snapshot_checksum',
        'metadata',
        'file_disk',
        'file_path',
        'file_name',
        'file_sha256',
        'file_size',
        'archived_at',
        'issued_by',
        'issued_at',
        'verification_count',
        'last_verified_at',
        'revoked_at',
        'revoked_by',
        'revocation_reason',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'required_signatories' => 'array',
            'required_signatory_ids' => 'array',
            'signatory_approvals' => 'array',
            'approval_completed_at' => 'datetime',
            'revision' => 'integer',
            'revision_exclusions' => 'array',
            'file_size' => 'integer',
            'archived_at' => 'datetime',
            'issued_at' => 'datetime',
            'distributed_at' => 'datetime',
            'verification_count' => 'integer',
            'last_verified_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    public function closure(): BelongsTo
    {
        return $this->belongsTo(SemesterClosure::class, 'semester_closure_id')
            ->withoutGlobalScopes();
    }

    public function source(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'source_type', 'source_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null
            || ($this->revision_root_id !== null && $this->revisionRoot?->revoked_at !== null);
    }

    public function revisionRoot(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revision_root_id');
    }

    public function recipientValidity(string $identity): string
    {
        if ($this->isRevoked()) {
            return 'revoked';
        }

        foreach ($this->metadata['recipients'] ?? [] as $recipient) {
            if (isset($recipient['identity_type'], $recipient['identity_id'])
                && $identity === $recipient['identity_type'].':'.$recipient['identity_id']) {
                if ($this->revision_validity === 'invalid') {
                    return 'invalid';
                }

                return in_array($identity, $this->revision_exclusions ?? [], true) ? 'removed' : 'valid';
            }
        }

        return 'not_listed_in_version';
    }

    public function hasArchivedPdf(): bool
    {
        return filled($this->file_path) && filled($this->file_sha256);
    }

    public function publicStatus(): string
    {
        if ($this->isRevoked()) {
            return 'revoked';
        }

        if (in_array($this->registry_status, ['draft', 'reserved', 'cancelled'], true)) {
            return $this->registry_status;
        }

        if (in_array($this->revision_validity, ['limited', 'invalid'], true)) {
            return $this->revision_validity;
        }

        if ($this->superseded_by_id !== null || ($this->closure && $this->closure->isReopened())) {
            return 'superseded';
        }

        return $this->pendingSignatoryIds() === [] ? 'valid' : 'pending';
    }

    /** @return array<int, int> */
    public function pendingSignatoryIds(): array
    {
        $approved = collect($this->signatory_approvals ?? [])
            ->filter(fn (array $approval): bool => $this->file_sha256 !== null
                && ($approval['file_sha256'] ?? null) === $this->file_sha256)
            ->pluck('user_id')->all();

        return array_values(array_diff(
            array_column($this->required_signatories ?? [], 'user_id'),
            $approved
        ));
    }

    public function documentTypeLabel(): string
    {
        if ($this->document_type === 'external') {
            return ($this->metadata['type_name'] ?? null) ?: (($this->metadata['award_category'] ?? null) ?: 'Registrasi Eksternal');
        }
        if ($this->document_type === 'letter' && filled($this->metadata['letter_type'] ?? null)) {
            return $this->metadata['letter_type'];
        }

        return self::systemTypeLabel($this->document_type);
    }

    private static function systemTypeLabel(string $type): string
    {
        return match ($type) {
            'external' => 'Registrasi Eksternal',
            'certificate' => 'Sertifikat',
            'grades' => 'Rekap Nilai',
            'attendance' => 'Rekap Absensi',
            'lpj' => 'LPJ Kegiatan',
            'gudep_rkag' => 'RKAG',
            'gudep_financial_report' => 'LPJ Keuangan',
            'gudep_activity_report' => 'LPJ Kegiatan Khusus',
            'letter' => 'Surat Keluar',
            'inventory_handover' => 'BA Serah Terima Inventaris',
            'inventory_return' => 'BA Pengembalian Inventaris',
            default => str($type)->replace('_', ' ')->title()->toString(),
        };
    }

    /** @return array<string, string> */
    public static function listedTypeOptions(Builder $base): array
    {
        $options = (clone $base)->distinct()->pluck('document_type')
            ->mapWithKeys(fn (string $type): array => [$type => self::systemTypeLabel($type)]);
        $external = (clone $base)->where('document_type', 'external');
        $names = (clone $external)->whereNotNull('metadata->type_name')->distinct()->pluck('metadata->type_name as label');
        $legacy = $external->whereNull('metadata->type_name')->whereNotNull('metadata->award_category')
            ->distinct()->pluck('metadata->award_category as label');
        foreach ($names->merge($legacy)->filter()->unique() as $name) {
            $options->put('external:'.$name, $name);
        }
        $letters = (clone $base)->where('document_type', 'letter')->whereNotNull('metadata->letter_type')
            ->distinct()->pluck('metadata->letter_type as label');
        foreach ($letters->filter() as $name) {
            $options->put('letter:'.$name, $name);
        }

        return $options->sort(SORT_NATURAL | SORT_FLAG_CASE)->all();
    }

    public function scopeOfListedType(Builder $query, string $type): Builder
    {
        if (str_starts_with($type, 'letter:')) {
            return $query->where('document_type', 'letter')->where('metadata->letter_type', substr($type, strlen('letter:')));
        }
        if (! str_starts_with($type, 'external:')) {
            return $query->where('document_type', $type);
        }

        $name = substr($type, strlen('external:'));

        return $query->where('document_type', 'external')->where(fn (Builder $match): Builder => $match
            ->where('metadata->type_name', $name)
            ->orWhere(fn (Builder $legacy): Builder => $legacy->whereNull('metadata->type_name')->where('metadata->award_category', $name)));
    }

    public function scopeOrWhereDocumentMetadataMatches(Builder $query, string $term): Builder
    {
        return $query->orWhere('metadata->type_name', 'like', $term)
            ->orWhere('metadata->award_category', 'like', $term)
            ->orWhere('metadata->letter_type', 'like', $term)
            ->orWhere('metadata->event_name', 'like', $term);
    }

    public function publicTitle(): string
    {
        $classification = (string) data_get($this->metadata, 'security_classification', 'Biasa');

        if (in_array($classification, ['Terbatas', 'Rahasia'], true)) {
            return 'Dokumen berklasifikasi '.$classification;
        }

        return $this->title ?: $this->documentTypeLabel();
    }
}

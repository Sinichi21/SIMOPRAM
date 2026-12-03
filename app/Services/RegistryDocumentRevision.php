<?php

namespace App\Services;

use App\Models\LetterType;
use App\Models\ReportVerification;
use App\Models\User;
use App\Notifications\DocumentIssued;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RegistryDocumentRevision
{
    public function __construct(private AssessmentAuditService $audit, private BulkDocumentRegistry $recipients) {}

    public function propose(string $code, string $kind, string $value, string $reason, string $summary, ?string $identity = null): ReportVerification
    {
        abort_unless(in_array($kind, ['title', 'correct_recipient', 'remove_recipient', 'add_recipient'], true), 422);
        abort_if($kind !== 'title' && $identity === null, 422);

        return $this->proposeChanges(
            $code,
            $kind === 'add_recipient' ? [$identity] : [],
            $kind === 'remove_recipient' ? [$identity] : [],
            $kind === 'correct_recipient' ? [$identity => $value] : [],
            $kind === 'title' ? $value : null,
            $reason,
            $summary,
        );
    }

    /** @param list<string> $added
     * @param  list<string>  $removed
     * @param  array<string, string>  $corrections
     */
    public function proposeChanges(string $code, array $added, array $removed, array $corrections, ?string $newTitle, string $reason, string $summary): ReportVerification
    {
        return DB::transaction(function () use ($code, $added, $removed, $corrections, $newTitle, $reason, $summary): ReportVerification {
            [$root, $base] = $this->lockSeries($code);
            abort_unless($base->id === $this->current($root, lock: true)->id, 409);
            $this->assertRevisable($root);
            $metadata = $base->metadata;
            $title = $newTitle === null ? $base->title : trim($newTitle);
            abort_if(blank($title), 422);

            $original = $metadata['recipients'] ?? [];
            $metadata['recipient_mode'] ??= count($original) > 1 ? 'collective' : 'individual';
            $indexed = collect($original)->filter($this->identity(...))->keyBy($this->identity(...));
            $added = array_values(array_unique($added));
            $removed = array_values(array_unique($removed));
            abort_if(($added !== [] || $removed !== []) && $metadata['recipient_mode'] !== 'collective', 422);
            abort_if(array_intersect($added, $indexed->keys()->all()) !== []
                || array_diff([...$removed, ...array_keys($corrections)], $indexed->keys()->all()) !== []
                || array_intersect($removed, array_keys($corrections)) !== [], 422);
            $roster = [];
            foreach ($original as $recipient) {
                $key = $this->identity($recipient);
                if (in_array($key, $removed, true)) {
                    continue;
                }
                if ($key !== null && isset($corrections[$key])) {
                    $recipient['name'] = trim($corrections[$key]);
                    abort_if(blank($recipient['name']), 422);
                }
                $roster[] = $recipient;
            }
            if ($added !== []) {
                array_push($roster, ...$this->recipients->recipients($added, '', 'collective', count($roster)));
            }
            abort_if($removed !== [] && $roster === [], 422);
            abort_if($title === $base->title && $roster === $original, 422);
            $metadata['title'] = $title;
            if ($roster !== $original) {
                $metadata['recipients'] = $roster;
                if (count($original) === 1 && count($roster) === 1) {
                    $metadata['recipient'] = $roster[0]['name'];
                }
            }

            $revision = (new ReportVerification)->forceFill([
                'school_id' => $root->school_id, 'document_type' => $root->document_type,
                'letter_type_id' => $root->letter_type_id,
                'registry_status' => 'draft', 'revision_state' => 'pending_approval',
                'revision_root_id' => $root->id, 'replaces_id' => $base->id,
                'revision' => max($root->revision ?? 1, (int) $this->versions($root)->orderByDesc('revision')->lockForUpdate()->value('revision')) + 1,
                'code' => bin2hex(random_bytes(24)), 'document_number' => $root->document_number,
                'title' => $title, 'metadata' => $metadata,
                'revision_reason' => $reason, 'revision_summary' => $summary,
                'revision_requested_by' => auth()->id(),
            ]);
            $revision->save();
            $this->record($revision, 'requested');
            User::query()->where('system_role', 'super_admin')->where('is_active', true)->whereKeyNot(auth()->id())
                ->eachById(fn (User $approver) => $approver->notify(new DocumentIssued($root->school_id, 'Revisi dokumen menunggu persetujuan', $revision->code)), 100);

            return $revision;
        }, 3);
    }

    public function decide(string $code, bool $approve): ReportVerification
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        return DB::transaction(function () use ($code, $approve): ReportVerification {
            [$root, $revision] = $this->lockSeries($code);
            abort_unless($revision->revision_state === 'pending_approval', 409);
            abort_if((int) $revision->revision_requested_by === (int) auth()->id(), 403);
            if (! $approve) {
                $revision->forceFill(['revision_state' => 'rejected'])->save();
                $this->record($revision, 'rejected');
                $this->notifyRequester($revision, 'Pengajuan revisi dokumen ditolak');

                return $revision;
            }

            $this->assertRevisable($root);
            $base = $this->current($root, lock: true);
            abort_unless($revision->replaces_id === $base->id, 409, 'Versi dasar telah berubah.');
            $before = collect($base->metadata['recipients'] ?? [])->filter($this->identity(...))->keyBy($this->identity(...));
            $after = collect($revision->metadata['recipients'] ?? [])->filter($this->identity(...))->keyBy($this->identity(...));
            $removed = $before->keys()->diff($after->keys());
            if ($after->keys()->diff($before->keys())->isNotEmpty()) {
                $this->recipients->assertRecipientLimit(count($revision->metadata['recipients']), 'collective');
            }
            $corrected = $before->filter(fn (array $recipient, string $key): bool => $after->has($key)
                && $after[$key]['name'] !== $recipient['name']);

            $this->versions($root)->where('registry_status', 'issued')->lockForUpdate()->get()->each(function (ReportVerification $historical) use ($revision, $base, $removed, $corrected): void {
                if ($historical->revision_validity === 'invalid') {
                    return;
                }

                $roster = collect($historical->metadata['recipients'] ?? [])->filter($this->identity(...))->keyBy($this->identity(...));
                $invalid = ($base->title !== $revision->title && $historical->title === $base->title)
                    || $corrected->contains(fn (array $recipient, string $key): bool => ($roster[$key]['name'] ?? null) === $recipient['name']);
                $excluded = collect($historical->revision_exclusions ?? [])->merge($removed->intersect($roster->keys()))->unique()->values()->all();
                $validity = $invalid ? 'invalid' : ($excluded === [] ? null : 'limited');
                if ($validity !== $historical->revision_validity || $excluded !== ($historical->revision_exclusions ?? [])) {
                    $historical->forceFill(['revision_validity' => $validity, 'revision_exclusions' => $excluded])->save();
                    $this->record($historical, 'validity_changed', ['triggering_revision_id' => $revision->id, 'validity' => $validity]);
                }
            });

            $revision->forceFill([
                'registry_status' => 'issued', 'revision_state' => 'published',
                'issued_at' => now(), 'issued_by' => auth()->id(),
                'snapshot_checksum' => app(ReportVerificationService::class)->contentChecksum([$revision->document_number, $revision->title, $revision->metadata]),
            ])->save();
            app(DocumentRecipientCode::class)->prepare($revision);
            foreach ($after->chunk(200) as $recipients) {
                DB::table('document_recipient_links')->insert($recipients->map(fn (array $recipient): array => [
                    'report_verification_id' => $revision->id,
                    'identity_type' => $recipient['identity_type'], 'identity_id' => $recipient['identity_id'],
                ])->values()->all());
            }
            $this->record($revision, 'published');
            $this->notifyRequester($revision, 'Pengajuan revisi dokumen disetujui');
            $registry = app(ExternalDocumentRegistry::class);
            $registry->notifyRecipients($revision, $after->values()->all(), 'Versi baru dokumen Anda telah terbit');
            $registry->notifyRecipients($revision, $before->only($removed->all())->values()->all(), 'Keberlakuan dokumen Anda telah berubah');

            return $revision;
        }, 3);
    }

    public function current(ReportVerification $root, bool $lock = false): ReportVerification
    {
        return $this->versions($root)->where('registry_status', 'issued')->orderByDesc('revision')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->firstOrFail();
    }

    public function versions(ReportVerification $root): Builder
    {
        return ReportVerification::query()->where('school_id', $root->school_id)
            ->where(fn ($query) => $query->whereKey($root->id)->orWhere('revision_root_id', $root->id));
    }

    private function identity(array $recipient): ?string
    {
        if (($recipient['type'] ?? null) !== 'registered' || ! isset($recipient['identity_type'], $recipient['identity_id'])) {
            return null;
        }

        return $recipient['identity_type'].':'.$recipient['identity_id'];
    }

    private function lockSeries(string $code): array
    {
        abort_unless(auth()->user()?->can('report_verifications.view') && auth()->user()?->can('report_verifications.manage'), 403);
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 409);
        $version = ReportVerification::query()->where('school_id', $schoolId)->where('code', $code)->firstOrFail();
        $root = ReportVerification::query()->where('school_id', $schoolId)->lockForUpdate()->findOrFail($version->revision_root_id ?? $version->id);

        return [$root, $this->versions($root)->lockForUpdate()->findOrFail($version->id)];
    }

    private function assertRevisable(ReportVerification $root): void
    {
        abort_unless($root->registry_status === 'issued' && $root->document_type === 'external' && ! $root->isRevoked(), 409);
        $name = $root->metadata['type_name'] ?? LetterType::query()->visibleTo($root->school_id)->find($root->metadata['type_id'] ?? null)?->name;
        abort_if(blank($name) || preg_match('/keputusan|penetapan/iu', $name), 422);
    }

    private function record(ReportVerification $revision, string $action, array $values = []): void
    {
        $this->audit->record(action: 'document.revision.'.$action, subject: $revision,
            newValues: $values + ['revision' => $revision->revision, 'state' => $revision->revision_state],
            module: 'report_verification');
    }

    private function notifyRequester(ReportVerification $revision, string $title): void
    {
        User::query()->where('is_active', true)->find($revision->revision_requested_by)
            ?->notify(new DocumentIssued($revision->school_id, $title, $revision->code));
    }
}

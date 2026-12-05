<?php

namespace App\Http\Controllers;

use App\Models\AssessmentAuditLog;
use App\Models\GudepAchievement;
use App\Models\ReportVerification;
use App\Services\AssessmentAuditService;
use App\Services\BulkDocumentRegistry;
use App\Services\DocumentRecipientCode;
use App\Services\ExternalDocumentRegistry;
use App\Services\RegistryDocumentRevision;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublishedDocumentController extends Controller
{
    public function exportBatch(int $batchId, string $format, BulkDocumentRegistry $registry): StreamedResponse
    {
        return $registry->export($batchId, $format);
    }

    public function show(Request $request, string $code, SchoolContext $schoolContext, ReportVerificationService $service, DocumentRecipientCode $codes): Response
    {
        abort_unless($request->user()?->can('report_verifications.view'), 403);
        abort_unless($schoolContext->hasSchool(), 409, 'Pilih sekolah aktif terlebih dahulu.');

        $verification = $this->findTenantDocument($code, $schoolContext);
        abort_if($verification->revision_state !== null && $verification->revision_state !== 'published'
            && ! $request->user()->can('report_verifications.manage'), 404);
        $hasPublicCode = $verification->registry_status === null || $verification->external_number !== null || $verification->revision_state === 'published';
        $revisionRoot = $verification->revision_root_id ? $verification->revisionRoot : $verification;

        $mayPrint = $request->user()->can('reports.export') && $request->user()->can('report_verifications.manage')
            && in_array($verification->registry_status, ['reserved', 'issued'], true);

        $search = $request->string('recipientSearch')->trim()->substr(0, 255)->toString();
        $roster = collect($verification->metadata['recipients'] ?? [])
            ->filter(fn (array $recipient): bool => str_contains(mb_strtolower($recipient['name']), mb_strtolower($search)));
        $page = max(1, min($request->integer('recipientPage', 1), (int) ceil($roster->count() / 25)));
        $recipientPage = new LengthAwarePaginator($roster->forPage($page, 25), $roster->count(), 25, $page, [
            'path' => $request->url(), 'pageName' => 'recipientPage',
        ]);
        $recipientPage->appends(['tab' => 'recipients', 'recipientSearch' => $search]);

        return response()->view('reports.published-document-show', [
            'verification' => $verification,
            'publicUrl' => $service->publicUrl($verification),
            'qrSvg' => $hasPublicCode ? $service->qrDataUri($verification, 'svg') : null,
            'qrPng' => $hasPublicCode && extension_loaded('gd') ? $service->qrDataUri($verification, 'png') : null,
            'status' => $verification->publicStatus(),
            'mayPrint' => $mayPrint,
            'printCodes' => $mayPrint ? $codes->codes($verification, $recipientPage->items()) : [],
            'recipientPage' => $recipientPage,
            'recipientSearch' => $search,
            'versions' => $revisionRoot->registry_status === 'issued'
                ? app(RegistryDocumentRevision::class)->versions($revisionRoot)
                    ->when(! $request->user()->can('report_verifications.manage'), fn ($query) => $query->where('registry_status', 'issued'))
                    ->orderByDesc('revision')->get() : collect(),
            'registryHistory' => $verification->registry_status
                ? AssessmentAuditLog::query()->where('school_id', $verification->school_id)
                    ->where('subject_type', ReportVerification::class)->where('subject_id', $verification->id)
                    ->where('module', 'report_verification')->with('user')->latest()->orderByDesc('id')->get()
                : collect(),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function printData(Request $request, string $code, SchoolContext $context, DocumentRecipientCode $codes, ReportVerificationService $verification, AssessmentAuditService $audit, BulkDocumentRegistry $exports): Response
    {
        abort_unless($context->hasSchool(), 409);
        $document = $this->findTenantDocument($code, $context);
        abort_unless(in_array($document->registry_status, ['reserved', 'issued'], true) && ! $document->isRevoked(), 409);
        $format = $request->validate(['format' => ['nullable', 'in:csv,xlsx']])['format'] ?? 'csv';
        $credentials = $codes->codes($document);
        $audit->record(action: 'document.print_data.exported', subject: $document, newValues: ['format' => $format], module: 'report_verification');

        $rows = [['recipient_name', 'recipient_type', 'document_number', 'document_date', 'document_version', 'document_hash',
            'recipient_verification_code', 'verification_url', 'qr_filename', 'document_title', 'award_category', 'event_name',
            'signatory_name', 'signatory_position', 'school_name', 'document_type']];
        $metadata = $document->metadata;
        $excluded = array_fill_keys($document->revision_exclusions ?? [], true);
        foreach ($metadata['recipients'] ?? [] as $recipient) {
            $identity = ($recipient['identity_type'] ?? '').':'.($recipient['identity_id'] ?? '');
            if (! isset($credentials[$identity]) || $document->revision_validity === 'invalid' || isset($excluded[$identity])) {
                continue;
            }
            $rows[] = [$recipient['name'], $recipient['type'], $document->document_number, $metadata['document_date'] ?? null, $document->revision ?? 1,
                $document->snapshot_checksum, $credentials[$identity], $verification->publicUrl($document),
                $document->code.(extension_loaded('gd') ? '.png' : '.svg'), $document->title, $metadata['award_category'] ?? $metadata['type_name'] ?? null,
                $metadata['event_name'] ?? null, $metadata['signatories'][0]['name'] ?? $metadata['signatory'] ?? null,
                $metadata['signatories'][0]['position'] ?? $metadata['signatory_position'] ?? null, $context->school()?->name, $document->documentTypeLabel()];
        }

        $mime = $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8';

        return response()->streamDownload(function () use ($rows, $format, $exports): void {
            echo $format === 'xlsx' ? $exports->xlsx($rows) : $exports->csv($rows);
        }, 'data-pencetakan-versi-'.($document->revision ?? 1).'.'.$format, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store']);
    }

    public function preparePrintCodes(string $code, SchoolContext $context, DocumentRecipientCode $codes, AssessmentAuditService $audit): RedirectResponse
    {
        abort_unless($context->hasSchool(), 409);
        $document = $this->findTenantDocument($code, $context);
        abort_unless(in_array($document->registry_status, ['reserved', 'issued'], true) && ! $document->isRevoked(), 409);
        DB::transaction(function () use ($document, $codes, $audit): void {
            $codes->prepare($document);
            $audit->record(action: 'document.print_codes.prepared', subject: $document, module: 'report_verification');
        }, 3);

        return redirect()->route('reports.published-documents.show', $code)->with('status', 'Kode penerima siap dicetak.');
    }

    public function revokeDocument(Request $request, string $code, SchoolContext $context, ReportVerificationService $verification): RedirectResponse
    {
        abort_unless($context->hasSchool(), 409);
        $document = $this->findTenantDocument($code, $context);
        abort_unless($document->registry_status === 'issued', 409);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']])['reason'];
        $verification->revoke($document, $reason, $request->user()->id);

        return redirect()->route('reports.published-documents.show', $code)->with('status', 'Dokumen dan seluruh versinya telah dicabut.');
    }

    public function markDistributed(string $code, SchoolContext $context, AssessmentAuditService $audit): RedirectResponse
    {
        abort_unless($context->hasSchool(), 409);
        $document = $this->findTenantDocument($code, $context);

        DB::transaction(function () use ($document, $audit): void {
            $root = ReportVerification::query()->where('school_id', $document->school_id)
                ->lockForUpdate()->findOrFail($document->revision_root_id ?? $document->id);
            $version = $root->id === $document->id ? $root : ReportVerification::query()
                ->where('school_id', $root->school_id)->lockForUpdate()->findOrFail($document->id);
            abort_unless($version->registry_status === 'issued' && in_array($version->publicStatus(), ['valid', 'limited'], true), 409);
            if ($version->distributed_at !== null) {
                return;
            }

            $version->forceFill(['distributed_at' => now()])->save();
            $audit->record(action: 'document.version.distributed', subject: $version,
                newValues: ['distributed_at' => $version->distributed_at->toISOString()], module: 'report_verification');
        }, 3);

        return redirect()->route('reports.published-documents.show', $code)->with('status', 'Distribusi versi ini telah dicatat.');
    }

    public function changePrintCode(Request $request, string $code, SchoolContext $context, DocumentRecipientCode $codes, AssessmentAuditService $audit): RedirectResponse
    {
        abort_unless($context->hasSchool(), 409);
        $document = $this->findTenantDocument($code, $context);
        abort_unless(in_array($document->registry_status, ['reserved', 'issued'], true), 409);
        $data = $request->validate([
            'identity' => ['required', 'string', 'max:48'],
            'operation' => ['required', 'in:rotate,revoke'],
        ]);
        $rotate = $data['operation'] === 'rotate';
        DB::transaction(function () use ($data, $rotate, $document, $codes, $audit): void {
            if (! $codes->change($document, $data['identity'], $rotate)) {
                return;
            }
            $audit->record(action: $rotate ? 'document.print_code.rotated' : 'document.print_code.revoked', subject: $document, module: 'report_verification');
            if ($document->registry_status === 'issued') {
                $recipient = collect($document->metadata['recipients'] ?? [])->first(fn (array $item) => ($item['identity_type'] ?? '').':'.($item['identity_id'] ?? '') === $data['identity']);
                if ($recipient !== null) {
                    app(ExternalDocumentRegistry::class)->notifyRecipients($document, [$recipient],
                        $rotate ? 'Kode Verifikasi Penerima untuk dokumen Anda telah diperbarui.' : 'Kode verifikasi dokumen Anda tidak lagi dapat digunakan.');
                }
            }
        }, 3);

        return redirect()->route('reports.published-documents.show', $code)->with('status', $rotate ? 'Kode penerima diperbarui.' : 'Kode penerima dicabut.');
    }

    public function proposeRevision(Request $request, string $code, RegistryDocumentRevision $service): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:title,correct_recipient,remove_recipient,add_recipient'],
            'value' => ['nullable', 'string', 'max:255'],
            'identity' => ['nullable', 'regex:/^(person|student|coach):[1-9][0-9]*$/D'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'summary' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $revision = $service->propose($code, $data['kind'], $data['value'] ?? '', $data['reason'], $data['summary'], $data['identity'] ?? null);

        return redirect()->route('reports.published-documents.show', $revision->code)->with('status', 'Revisi diajukan untuk persetujuan.');
    }

    public function decideRevision(Request $request, string $code, RegistryDocumentRevision $service): RedirectResponse
    {
        $request->validate(['decision' => ['required', 'in:approve,reject']]);
        $revision = $service->decide($code, $request->input('decision') === 'approve');

        return redirect()->route('reports.published-documents.show', $revision->code)->with('status', 'Keputusan revisi disimpan.');
    }

    public function addBatchRecipient(Request $request, string $code, BulkDocumentRegistry $service): RedirectResponse
    {
        $identity = $request->validate(['identity' => ['required', 'string', 'regex:/^(person|student|coach):[1-9][0-9]*$/D']])['identity'];
        $document = $service->addIssuedRecipient($code, $identity);

        return redirect()->route('reports.published-documents.show', $document->code)->with('status', 'Dokumen penerima tersedia dalam batch.');
    }

    public function chooseEntity(Request $request, string $code, string $entity, SchoolContext $context, BulkDocumentRegistry $registry, RegistryDocumentRevision $revisions): View
    {
        abort_unless($context->hasSchool(), 409);
        $document = $this->findTenantDocument($code, $context);
        abort_unless($document->registry_status === 'issued' && ! $document->isRevoked(), 409);
        $search = trim($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? '');
        if ($entity === 'prestasi') {
            abort_unless($request->user()->can('gudep.manage') || $request->user()->can('gudep.development.manage'), 403);
            $root = $document->revisionRoot ?? $document;
            $current = $revisions->current($root);
            $identities = collect($current->metadata['recipients'] ?? [])->filter(fn (array $recipient) => isset($recipient['identity_type'], $recipient['identity_id']))
                ->groupBy('identity_type');
            $people = $identities->get('person', collect())->pluck('identity_id');
            $students = $identities->get('student', collect())->pluck('identity_id');
            $coaches = $identities->get('coach', collect())->pluck('identity_id');
            $options = GudepAchievement::query()->where('school_id', $context->id())->whereIn('kind', ['achievement', 'tkk_award'])
                ->whereNull('report_verification_id')
                ->where(fn ($query) => $query
                    ->whereHas('student', fn ($student) => $student->where('school_id', $context->id())
                        ->where(fn ($identity) => $identity->whereIn('id', $students)->orWhereIn('person_id', $people)))
                    ->orWhereHas('coach', fn ($coach) => $coach->where('school_id', $context->id())
                        ->where(fn ($identity) => $identity->whereIn('id', $coaches)->orWhereIn('person_id', $people))))
                ->when($search !== '', fn ($query) => $query->whereLike('title', '%'.$search.'%'))
                ->with(['student', 'coach'])->orderByDesc('awarded_at')->orderByDesc('id')->paginate(12)->withQueryString()
                ->through(fn (GudepAchievement $award) => [
                    'id' => $award->id, 'label' => $award->title,
                    'context' => implode(' · ', array_filter([$award->student?->name ?? $award->coach?->name, $award->awarded_at?->format('d/m/Y')])),
                ]);
        } else {
            abort_unless(($document->revisionRoot ?? $document)->document_batch_id && data_get($document->metadata, 'recipient_mode') === 'individual', 422);
            $options = $registry->recipientCandidates(search: $search)->paginate(12)->withQueryString()
                ->through(fn (object $recipient) => [
                    'id' => $recipient->identity_type.':'.$recipient->identity_id, 'label' => $recipient->name,
                    'context' => implode(' · ', array_filter([$recipient->level_name, $recipient->class_name, $recipient->unit_name])),
                ]);
        }

        return view('reports.published-document-entity', compact('document', 'entity', 'search', 'options'));
    }

    public function linkAchievement(Request $request, string $code, SchoolContext $context, RegistryDocumentRevision $revisions, AssessmentAuditService $audit): RedirectResponse
    {
        abort_unless($request->user()->can('gudep.manage') || $request->user()->can('gudep.development.manage'), 403);
        abort_unless($context->hasSchool(), 409);
        $id = $request->validate(['achievement_id' => ['required', 'integer', 'min:1']])['achievement_id'];
        $document = $this->findTenantDocument($code, $context);

        DB::transaction(function () use ($id, $document, $revisions, $audit): void {
            $root = ReportVerification::query()->where('school_id', $document->school_id)
                ->lockForUpdate()->findOrFail($document->revision_root_id ?? $document->id);
            abort_unless($root->registry_status === 'issued' && ! $root->isRevoked(), 409);
            $current = $revisions->current($root);
            $achievement = GudepAchievement::query()->where('school_id', $root->school_id)
                ->whereIn('kind', ['achievement', 'tkk_award'])->lockForUpdate()->findOrFail($id);
            $student = $achievement->student;
            $coach = $achievement->coach;
            abort_unless(($student?->school_id === $root->school_id && $this->isAwardRecipient($current, 'student', $student->id, $student->person_id))
                || ($coach?->school_id === $root->school_id && $this->isAwardRecipient($current, 'coach', $coach->id, $coach->person_id)), 422);
            abort_if($achievement->report_verification_id !== null && $achievement->report_verification_id !== $root->id, 409);
            if ($achievement->report_verification_id === null) {
                $achievement->forceFill(['report_verification_id' => $root->id])->save();
                $audit->record(action: 'document.achievement.linked', subject: $root, newValues: ['achievement_id' => $achievement->id], module: 'report_verification');
            }
        }, 3);

        return redirect()->route('reports.published-documents.show', $code)->with('status', 'Dokumen dihubungkan ke prestasi anggota.');
    }

    private function isAwardRecipient(ReportVerification $document, string $type, int $profile, ?int $person): bool
    {
        return $document->recipientValidity($type.':'.$profile) === 'valid'
            || ($person !== null && $document->recipientValidity('person:'.$person) === 'valid');
    }

    public function download(
        Request $request,
        string $code,
        SchoolContext $schoolContext,
        ReportVerificationService $service
    ): Response {
        abort_unless(
            $request->user()?->can('report_verifications.view')
            && $request->user()?->can('reports.export'),
            403
        );
        abort_unless($schoolContext->hasSchool(), 409, 'Pilih sekolah aktif terlebih dahulu.');

        $verification = $this->findTenantDocument($code, $schoolContext);
        abort_if($verification->isRevoked(), 409, 'Dokumen telah dicabut dan tidak dapat diunduh ulang.');

        $binary = $service->archivedPdfBinary($verification);
        if ($request->boolean('review') && ! $request->boolean('download')) {
            $request->attributes->set('file-preview.archive', $verification->code);
            $request->attributes->set('file-preview.title', $verification->title);
            $request->attributes->set('file-preview.permission', ['report_verifications.view', 'reports.export']);
        } else {
            $service->recordRedownload($verification);
        }
        $filename = $verification->file_name ?: 'dokumen-'.$verification->code.'.pdf';

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.addslashes($filename).'"',
            'Content-Length' => (string) strlen($binary),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function attach(Request $request, string $code, SchoolContext $schoolContext, ReportVerificationService $service): RedirectResponse
    {
        abort_unless($request->user()?->can('report_verifications.view') && $request->user()?->can('report_verifications.manage'), 403);
        abort_unless($schoolContext->hasSchool(), 409, 'Pilih sekolah aktif terlebih dahulu.');
        $document = $this->findTenantDocument($code, $schoolContext);
        $request->validate(['archive' => ['required', 'file', 'mimes:pdf', 'max:10240']]);
        $file = $request->file('archive');

        DB::transaction(function () use ($document, $file, $service): void {
            $verification = ReportVerification::query()->where('school_id', $document->school_id)->lockForUpdate()->findOrFail($document->id);
            abort_unless($verification->registry_status === 'issued' && ! $verification->isRevoked(), 409);
            abort_if($verification->hasArchivedPdf(), 409, 'Dokumen sudah memiliki arsip.');

            $service->archivePdf($verification, $file->get(), 'arsip-'.$verification->code.'.pdf', []);
        });

        return redirect()->route('reports.published-documents.show', ['code' => $code])->with('status', 'Arsip PDF berhasil dilampirkan.');
    }

    protected function findTenantDocument(string $code, SchoolContext $schoolContext): ReportVerification
    {
        $code = strtolower($code);
        abort_unless(preg_match('/^[a-f0-9]{48}$/', $code) === 1, 404);

        return ReportVerification::query()
            ->with([
                'school',
                'closure.academicYear',
                'closure.semester',
                'issuer',
                'revoker',
                'source',
            ])
            ->where('school_id', $schoolContext->id())
            ->when(auth()->user()->system_role === 'principal', fn ($query) => $query->whereJsonContains('required_signatory_ids', auth()->id()))
            ->where('code', $code)
            ->firstOrFail();
    }
}

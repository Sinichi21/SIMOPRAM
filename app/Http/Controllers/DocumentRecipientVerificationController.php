<?php

namespace App\Http\Controllers;

use App\Models\ReportVerification;
use App\Services\AssessmentAuditService;
use App\Services\DocumentRecipientCode;
use App\Services\RegistryDocumentRevision;
use App\Support\SchoolContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class DocumentRecipientVerificationController extends Controller
{
    public function show(string $code): Response
    {
        return $this->page($code);
    }

    public function manual(): Response
    {
        return $this->page('', ['manual' => true]);
    }

    public function verifyManual(Request $request, DocumentRecipientCode $printCodes, RegistryDocumentRevision $revisions): Response
    {
        $hash = $request->input('document_hash');
        $input = $request->input('credential');
        if (! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/Di', $hash) || ! is_string($input) || strlen($input) > 24) {
            return $this->page('', ['manual' => true, 'failed' => true], 404);
        }
        $matches = ReportVerification::query()->where('snapshot_checksum', strtolower($hash))
            ->where('registry_status', 'issued')->limit(2)->pluck('code');
        if ($matches->count() !== 1) {
            return $this->page('', ['manual' => true, 'failed' => true], 404);
        }

        $response = $this->verify($request, $matches->sole(), $printCodes, $revisions);

        return $response->isSuccessful() ? $response : $this->page('', ['manual' => true, 'failed' => true], 404);
    }

    public function verify(Request $request, string $code, DocumentRecipientCode $printCodes, RegistryDocumentRevision $revisions): Response
    {
        $token = $request->input('credential');
        if (! is_string($token) || strlen($token) > 80) {
            return $this->page($code, ['failed' => true], 404);
        }

        $document = ReportVerification::query()->where('code', $code)->where('registry_status', 'issued')->first();
        $credential = $document && preg_match('/^[a-f0-9]{64}$/D', $token) ? DB::table('document_recipient_credentials')
            ->where('report_verification_id', $document->id)
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first() : null;
        $identity = $credential?->recipient_identity ?? ($document ? $printCodes->resolve($document, $token) : null);
        if ($identity === null) {
            return $this->page($code, ['failed' => true], 404);
        }

        $latest = $revisions->current($document->revisionRoot ?? $document);
        $recipient = $this->recipient($document, $identity) ?? $this->recipient($latest, $identity);
        if ($recipient === null) {
            return $this->page($code, ['failed' => true], 404);
        }

        return $this->page($code, [
            'verified' => true,
            'recipient' => $credential?->disclosure === 'status_only' ? null : $recipient['name'],
            'number' => $document->document_number,
            'documentType' => $document->documentTypeLabel(),
            'version' => $document->revision ?? 1, 'latestVersion' => $latest->revision ?? 1,
            'validity' => $document->recipientValidity($identity),
            'listedInLatest' => $this->recipient($latest, $identity) !== null,
        ]);
    }

    public function issue(Request $request, string $code, AssessmentAuditService $audit): Response
    {
        $data = $request->validate([
            'identity' => ['required', 'string', 'regex:/^(person|student|coach):[1-9][0-9]*$/D'],
            'duration' => ['nullable', 'integer', 'in:1,3,7,30'],
            'disclosure' => ['nullable', 'in:named,status_only'],
            'purpose' => ['nullable', 'in:registration,employment,administration,other'],
        ]);
        $identity = $data['identity'];
        $document = $this->managedDocument($code);
        $disclosure = $data['disclosure'] ?? 'named';
        $expiresAt = now()->addDays((int) ($data['duration'] ?? 1));
        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($document, $identity, $token, $audit, $expiresAt, $disclosure, $data, $request): void {
            ReportVerification::query()->where('school_id', $document->school_id)->lockForUpdate()
                ->findOrFail($document->revision_root_id ?? $document->id);
            $version = ReportVerification::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($this->recipient($version, $identity) !== null && $version->recipientValidity($identity) === 'valid', 422);
            $credentialId = DB::table('document_recipient_credentials')->insertGetId([
                'report_verification_id' => $document->id, 'recipient_identity' => $identity,
                'token_hash' => hash('sha256', $token), 'expires_at' => $expiresAt,
                'disclosure' => $disclosure, 'purpose' => $data['purpose'] ?? null, 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record(action: 'document.recipient_credential.issued', subject: $document,
                newValues: ['credential_id' => $credentialId], module: 'report_verification');
        });

        return $this->page($code, [
            'shareUrl' => route('reports.verify-recipient.show', $code).'#'.$token,
            'expiresAt' => $expiresAt, 'disclosure' => $disclosure,
        ]);
    }

    public function revoke(Request $request, string $code, AssessmentAuditService $audit): RedirectResponse
    {
        $identity = $request->validate(['identity' => ['required', 'string', 'max:48']])['identity'];
        $document = $this->managedDocument($code);
        DB::transaction(function () use ($document, $identity, $audit): void {
            $revoked = DB::table('document_recipient_credentials')->where('report_verification_id', $document->id)
                ->where('recipient_identity', $identity)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            if ($revoked > 0) {
                $audit->record(action: 'document.recipient_credential.revoked', subject: $document,
                    newValues: ['count' => $revoked], module: 'report_verification');
            }
        });

        return redirect()->route('reports.published-documents.show', $code)->with('status', 'Tautan penerima pada versi ini telah dicabut.');
    }

    private function managedDocument(string $code): ReportVerification
    {
        $school = app(SchoolContext::class)->id();
        abort_unless($school, 409);

        return ReportVerification::query()->where('school_id', $school)
            ->where('registry_status', 'issued')->where('code', $code)->firstOrFail();
    }

    private function recipient(ReportVerification $document, string $identity): ?array
    {
        foreach ($document->metadata['recipients'] ?? [] as $recipient) {
            if (($recipient['type'] ?? null) === 'registered' && isset($recipient['identity_type'], $recipient['identity_id'])
                && $identity === $recipient['identity_type'].':'.$recipient['identity_id']) {
                return $recipient;
            }
        }

        return null;
    }

    private function page(string $code, array $data = [], int $status = 200): Response
    {
        return response()->view('reports.verify-recipient', ['code' => $code] + $data, $status, [
            'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer',
        ]);
    }
}

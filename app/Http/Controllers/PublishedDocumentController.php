<?php

namespace App\Http\Controllers;

use App\Models\AssessmentAuditLog;
use App\Models\ReportVerification;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PublishedDocumentController extends Controller
{
    public function show(Request $request, string $code, SchoolContext $schoolContext, ReportVerificationService $service): View
    {
        abort_unless($request->user()?->can('report_verifications.view'), 403);
        abort_unless($schoolContext->hasSchool(), 409, 'Pilih sekolah aktif terlebih dahulu.');

        $verification = $this->findTenantDocument($code, $schoolContext);
        $hasPublicCode = $verification->registry_status === null || $verification->external_number !== null;

        return view('reports.published-document-show', [
            'verification' => $verification,
            'publicUrl' => $service->publicUrl($verification),
            'qrSvg' => $hasPublicCode ? $service->qrDataUri($verification, 'svg') : null,
            'qrPng' => $hasPublicCode && extension_loaded('gd') ? $service->qrDataUri($verification, 'png') : null,
            'status' => $verification->publicStatus(),
            'registryHistory' => $verification->registry_status
                ? AssessmentAuditLog::query()->where('school_id', $verification->school_id)
                    ->where('subject_type', ReportVerification::class)->where('subject_id', $verification->id)
                    ->where('module', 'report_verification')->with('user')->latest()->orderByDesc('id')->get()
                : collect(),
        ]);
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
        $service->recordRedownload($verification);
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

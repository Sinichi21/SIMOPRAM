<?php

namespace App\Http\Controllers;

use App\Services\RegistryDocumentRevision;
use App\Services\ReportVerificationService;
use Illuminate\Contracts\View\View;

class ReportVerificationController extends Controller
{
    public function show(
        string $code,
        ReportVerificationService $service,
        RegistryDocumentRevision $revisions,
    ): View {
        $verification = $service->findPublic(strtolower($code));
        $publishedVersions = $verification->registry_status === 'issued'
            ? $revisions->versions($verification->revisionRoot ?? $verification)
                ->where('registry_status', 'issued')
                ->where('revision', '>=', $verification->revision ?? 1)
                ->orderByDesc('revision')
                ->limit(6)
                ->get(['revision', 'revision_state', 'revision_summary'])
            : collect();

        return view('reports.verify', [
            'verification' => $verification,
            'latestRevision' => $verification->registry_status === 'issued' ? $publishedVersions->first()?->revision ?? 1 : null,
            'publicChanges' => $publishedVersions->where('revision_state', 'published')->whereNotNull('revision_summary'),
            'status' => $verification->publicStatus(),
        ]);
    }
}

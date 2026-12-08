<?php

use App\Http\Controllers\ActivityAssessmentReportController;
use App\Http\Controllers\ActivityAttendancePrintController;
use App\Http\Controllers\ActivityJudgeController;
use App\Http\Controllers\ActivityLogExportController;
use App\Http\Controllers\ActivityParticipantPortalController;
use App\Http\Controllers\ActivityRegistrationController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\DocumentRecipientVerificationController;
use App\Http\Controllers\FileReviewController;
use App\Http\Controllers\GudepAchievementEvidenceController;
use App\Http\Controllers\GudepCashEvidenceController;
use App\Http\Controllers\GudepOfficerDocumentController;
use App\Http\Controllers\GudepProgramSheetPrintController;
use App\Http\Controllers\InventoryAssetBatchLabelController;
use App\Http\Controllers\InventoryAssetLabelController;
use App\Http\Controllers\InventoryAssetVerificationController;
use App\Http\Controllers\InventoryItemLabelController;
use App\Http\Controllers\InventoryItemVerificationController;
use App\Http\Controllers\InventoryLoanDocumentPreviewController;
use App\Http\Controllers\InventoryLoanEvidenceController;
use App\Http\Controllers\InventoryLoanIssuedDocumentController;
use App\Http\Controllers\InventoryQrScannerController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\LpjReportController;
use App\Http\Controllers\PublicContentMediaController;
use App\Http\Controllers\PublishedDocumentController;
use App\Http\Controllers\ReportPdfController;
use App\Http\Controllers\ReportVerificationController;
use App\Http\Controllers\SchoolRegistrationController;
use App\Http\Controllers\SchoolSwitchController;
use App\Http\Controllers\StudentDocumentController;
use App\Http\Middleware\SetGlobalContentContext;
use App\Livewire\Activities\GudepActivityReportEditor;
use App\Livewire\Administration\GudepAccreditationPortfolio;
use App\Livewire\Administration\GudepDevelopment;
use App\Livewire\Administration\GudepFinance;
use App\Livewire\Administration\GudepFinancialReports;
use App\Livewire\Administration\GudepOperations;
use App\Livewire\Administration\GudepOrganization;
use App\Livewire\Administration\GudepProgramPlanner;
use App\Livewire\Administration\GudepRkag;
use App\Livewire\Auth\Register;
use App\Livewire\Inventory\Index;
use App\Livewire\Inventory\Loans;
use App\Livewire\Notifications\Inbox;
use App\Livewire\PeopleMerge\Index as PeopleMergeIndex;
use App\Livewire\Reports\DocumentRevision;
use App\Livewire\RoleManagement\Index as RoleManagementIndex;
use App\Livewire\Settings\LandingContent;
use App\Livewire\SystemRoleManagement\Index as SystemRoleManagementIndex;
use App\Models\JournalAttachment;
use App\Support\ModuleWorkspace;
use App\Support\SchoolContext;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Root
|--------------------------------------------------------------------------
*/

Route::get('/', [LandingPageController::class, 'index'])->name('home');
Route::get('/berkas/pratinjau/{id}/{mode}', FileReviewController::class)
    ->whereUuid('id')->whereIn('mode', ['review', 'download', 'inline'])
    ->middleware(['auth', 'school', 'signed'])->name('file-review.show');
Route::get('/validasi-penilaian/{code}', [ActivityAssessmentReportController::class, 'verify'])
    ->where('code', '[a-f0-9]{48}')->middleware('throttle:60,1')->name('assessment-reports.verify');
Route::middleware(['auth', 'school'])->group(function () {
    Route::post('/penilaian/{assessmentId}/rekap', [ActivityAssessmentReportController::class, 'store'])
        ->whereNumber('assessmentId')->middleware('throttle:10,1')->name('assessment-reports.store');
    Route::get('/penilaian/rekap/{code}', [ActivityAssessmentReportController::class, 'show'])
        ->where('code', '[a-f0-9]{48}')->name('assessment-reports.show');
});
Route::get('/informasi/lampiran/{kind}/{id}/{index}', PublicContentMediaController::class)->whereIn('kind', ['activities', 'announcements'])->whereNumber(['id', 'index'])->name('public.content.attachment');
Route::get('/informasi/kegiatan/{activityId}/peserta', [ActivityRegistrationController::class, 'participants'])->whereNumber('activityId')->name('public.activities.participants');
Route::get('/informasi/kegiatan/{activityId}/daftar', [ActivityRegistrationController::class, 'create'])->whereNumber('activityId')->name('public.activities.register');
Route::post('/informasi/kegiatan/{activityId}/daftar', [ActivityRegistrationController::class, 'store'])->whereNumber('activityId')->middleware('throttle:5,1')->name('public.activities.register.store');
Route::get('/akses-kegiatan/{token}', [ActivityParticipantPortalController::class, 'open'])->where('token', '[a-zA-Z0-9]{64}')->middleware('throttle:30,1')->name('activity-access.open');
Route::post('/akses-kegiatan/{token}', [ActivityParticipantPortalController::class, 'enter'])->where('token', '[a-zA-Z0-9]{64}')->middleware('throttle:10,1')->name('activity-access.enter');
Route::get('/portal-kegiatan/{registrationId}', [ActivityParticipantPortalController::class, 'portal'])->whereNumber('registrationId')->name('activity-access.portal');
Route::post('/portal-kegiatan/{registrationId}/hadir', [ActivityParticipantPortalController::class, 'checkIn'])->whereNumber('registrationId')->middleware('throttle:10,1')->name('activity-access.check-in');
Route::post('/portal-kegiatan/keluar', [ActivityParticipantPortalController::class, 'leave'])->name('activity-access.leave');
Route::get('/kegiatan-umum-saya', [ActivityParticipantPortalController::class, 'mine'])->middleware('auth')->name('activity-access.mine');
Route::get('/informasi/pengumuman/{announcementId}', [LandingPageController::class, 'globalAnnouncement'])->whereNumber('announcementId')->name('public.announcements.show');
Route::get('/informasi/kegiatan/{activityId}', [LandingPageController::class, 'globalActivity'])->whereNumber('activityId')->name('public.activities.show');
Route::get('/informasi/kegiatan/{activityId}/hasil/{assessmentId}', [LandingPageController::class, 'globalResults'])->whereNumber(['activityId', 'assessmentId'])->name('public.activities.results');
Route::get('/informasi/kegiatan/{activityId}/rekap/{recapId}', [LandingPageController::class, 'globalRecap'])->whereNumber(['activityId', 'recapId'])->name('public.activities.recap');
Route::get('/s/{school:slug}/kegiatan/{activityId}/hasil/{assessmentId}', [LandingPageController::class, 'schoolResults'])->whereNumber(['activityId', 'assessmentId'])->name('schools.activities.results');

Route::middleware(['auth', SetGlobalContentContext::class])->group(function (): void {
    Route::view('/admin/kegiatan-umum/{activityId}/absensi', 'activities.global-attendance')->whereNumber('activityId')->name('admin.activity-attendance');
    Route::get('/admin/kegiatan-umum/{activityId}/absensi/cetak', [ActivityAttendancePrintController::class, 'global'])->whereNumber('activityId')->name('admin.activity-attendance.print');
    Route::view('/admin/kegiatan-umum/{activityId}/peserta', 'activities.global-participants')->whereNumber('activityId')->name('admin.activity-participants');
    Route::view('/admin/kegiatan-umum/{activityId}/formulir', 'activities.registration-settings')->whereNumber('activityId')->name('admin.activity-registration-settings');
    Route::view('/admin/kegiatan-umum/{activityId}/delegasi', 'activities.global-delegates')->whereNumber('activityId')->name('admin.activity-delegates');
    Route::get('/admin/kegiatan-umum/{activityId}/peserta/tambah', [ActivityRegistrationController::class, 'adminCreate'])->whereNumber('activityId')->name('admin.activity-participants.create');
    Route::post('/admin/kegiatan-umum/{activityId}/peserta/tambah', [ActivityRegistrationController::class, 'adminStore'])->whereNumber('activityId')->name('admin.activity-participants.store');
    Route::get('/admin/kegiatan-umum/{activityId}/peserta/{entryId}/edit', [ActivityRegistrationController::class, 'edit'])->whereNumber(['activityId', 'entryId'])->name('admin.activity-participants.edit');
    Route::post('/admin/kegiatan-umum/{activityId}/peserta/{entryId}/edit', [ActivityRegistrationController::class, 'adminStore'])->whereNumber(['activityId', 'entryId'])->name('admin.activity-participants.update');
    Route::get('/admin/kegiatan-umum/{activityId}/peserta/{entryId}/lampiran/{index}', [ActivityRegistrationController::class, 'attachment'])->whereNumber(['activityId', 'entryId', 'index'])->name('admin.activity-participants.attachment');
    Route::view('/admin/kegiatan-umum', 'admin.public-activities')->name('admin.public-activities');
    Route::view('/admin/pengumuman-umum', 'admin.public-announcements')->name('admin.public-announcements');
    Route::view('/admin/penilaian-umum', 'assessments.global-manage')->name('admin.public-assessments');
    Route::view('/admin/kegiatan/{activity}/penilaian', 'assessments.activity-workspace', ['global' => true])
        ->whereNumber('activity')->name('admin.activity-assessment-workspace');
});
Route::livewire('/settings/landing-content', LandingContent::class)
    ->middleware('auth')->name('settings.landing-content');
Route::livewire('/settings/schools/{school:slug}/landing-content', LandingContent::class)
    ->middleware('auth')->name('settings.tenant-content');
Route::livewire('/admin/people/merge', PeopleMergeIndex::class)
    ->middleware('auth')
    ->name('admin.people.merge');
Route::livewire('/register', Register::class)->middleware('guest')->name('register');
Route::livewire('/notifikasi', Inbox::class)->middleware(['auth', 'school'])->name('notifications.index');
Route::get('/verifikasi-penerima/{code}', [DocumentRecipientVerificationController::class, 'show'])
    ->where('code', '[a-f0-9]{48}')->middleware('throttle:30,1,document-recipient-page')->name('reports.verify-recipient.show');
Route::post('/verifikasi-penerima/{code}', [DocumentRecipientVerificationController::class, 'verify'])
    ->where('code', '[a-f0-9]{48}')->middleware('throttle:10,1,document-recipient-verify')->name('reports.verify-recipient.verify');
Route::get('/verifikasi-penerima', [DocumentRecipientVerificationController::class, 'manual'])
    ->middleware('throttle:30,1,document-recipient-page')->name('reports.verify-recipient.manual');
Route::post('/verifikasi-penerima', [DocumentRecipientVerificationController::class, 'verifyManual'])
    ->middleware('throttle:10,1,document-recipient-verify')->name('reports.verify-recipient.manual-submit');
Route::get('/pengaduan', [ComplaintController::class, 'publicForm'])->name('complaints.public');
Route::post('/pengaduan', [ComplaintController::class, 'publicStore'])->middleware('throttle:5,1')->name('complaints.public.store');
Route::post('/pengaduan/lacak', [ComplaintController::class, 'track'])->middleware('throttle:10,1')->name('complaints.track');
require __DIR__.'/blog.php';

Route::get('/s/{school:slug}', [LandingPageController::class, 'school'])->name('schools.landing');
Route::get('/s/{school:slug}/pengumuman/{announcementId}', [LandingPageController::class, 'announcement'])->whereNumber('announcementId')->name('schools.announcements.show');
Route::get('/s/{school:slug}/kegiatan/{activityId}', [LandingPageController::class, 'activity'])->whereNumber('activityId')->name('schools.activities.show');
Route::get('/s/{school:slug}/kegiatan/{activityId}/rekap/{recapId}', [LandingPageController::class, 'schoolRecap'])->whereNumber(['activityId', 'recapId'])->name('schools.activities.recap');
Route::get('/s/{school:slug}/dokumentasi/{activityId}', [LandingPageController::class, 'documentation'])->whereNumber('activityId')->name('schools.documentation.show');
Route::post('/pendaftaran-sekolah', [SchoolRegistrationController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('school-registrations.store');

/*
|--------------------------------------------------------------------------
| PUBLIC REPORT VERIFICATION
|--------------------------------------------------------------------------
|
|
*/

Route::get(
    '/verify/report/{code}',
    [
        ReportVerificationController::class,
        'show',
    ]
)
    ->where(
        'code',
        '[a-f0-9]{48}'
    )
    ->middleware(
        'throttle:60,1'
    )
    ->name(
        'reports.verify'
    );

/*
|--------------------------------------------------------------------------
| Authenticated
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth',
    'school',
])->group(function () {

    Route::get('/pengaduan-saya', [ComplaintController::class, 'index'])->name('complaints.index');
    Route::post('/pengaduan-saya', [ComplaintController::class, 'store'])->middleware('throttle:5,1')->name('complaints.store');
    Route::get('/pengaduan-saya/{complaint}', [ComplaintController::class, 'show'])->whereNumber('complaint')->name('complaints.show');
    Route::patch('/pengaduan-saya/{complaint}', [ComplaintController::class, 'update'])->whereNumber('complaint')->name('complaints.update');
    Route::get('/pengaduan-saya/{complaint}/lampiran', [ComplaintController::class, 'attachment'])->whereNumber('complaint')->name('complaints.attachment');

    Route::view('/pengaturan/integrasi-pesan', 'settings.messaging')
        ->middleware('can:messaging.manage')->name('settings.messaging');

    /*
    |--------------------------------------------------------------------------
    | Global Admin
    |--------------------------------------------------------------------------
    |
    | Tidak membutuhkan school.required.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    */

    Route::view(
        '/dashboard',
        'dashboard'
    )
        ->name(
            'dashboard'
        );

    Route::view('/modul', 'modules.portal')->name('modules.portal');

    Route::view('/persuratan/jenis-dokumen', 'letters.document-types')
        ->middleware('can:document_types.view')->name('letters.document-types');

    Route::get('/modul/{module}', function (string $module) {
        $workspace = ModuleWorkspace::find($module);
        abort_unless($workspace, 404);
        if (ModuleWorkspace::requiresSchool($workspace)) {
            abort_unless(app(SchoolContext::class)->hasSchool(), 409, 'Pilih sekolah aktif terlebih dahulu.');
        }

        $workspace['links'] = ModuleWorkspace::accessibleLinks(auth()->user(), $workspace);
        abort_if($workspace['links'] === [], 403);

        return view('modules.workspace', compact('workspace'));
    })->name('modules.show');

    /*
    |--------------------------------------------------------------------------
    | Switch Sekolah / Global
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/school/switch',
        SchoolSwitchController::class
    )
        ->name(
            'school.switch'
        );

    /*
    |--------------------------------------------------------------------------
    | Administrasi sekolah
    |--------------------------------------------------------------------------
    */

    Route::view(
        '/admin/sekolah',
        'admin.schools'
    )
        ->middleware(
            'can:schools.manage'
        )
        ->name(
            'schools.index'
        );

    Route::get('/admin/pengaturan-role-bawaan', SystemRoleManagementIndex::class)
        ->middleware('can:schools.manage')
        ->name('system-roles.index');

    Route::view('/admin/pengaturan-sistem', 'settings.document-issuance')
        ->middleware('can:schools.manage')
        ->name('settings.document-issuance');

    /*
    |--------------------------------------------------------------------------
    | Tenant Routes
    |--------------------------------------------------------------------------
    */

    Route::view('/admin/permohonan-sekolah', 'admin.school-registrations')
        ->middleware('can:schools.manage')
        ->name('school-registrations.index');

    Route::view('/admin/log-aktivitas', 'admin.activity-logs')
        ->middleware('can:activity-logs.view')->name('activity-logs.index');
    Route::get('/admin/log-aktivitas/export/pdf', ActivityLogExportController::class)
        ->middleware(['can:activity-logs.view', 'throttle:10,1'])->name('activity-logs.export');

    Route::middleware([
        'school.required',
    ])->group(function () {

        Route::get('/pengaturan/role-management', RoleManagementIndex::class)
            ->middleware('can:roles.manage')
            ->name('roles.index');

        Route::get('/administrasi/pembinaan/bukti/{evidence}', [GudepAchievementEvidenceController::class, 'download'])
            ->whereNumber('evidence')
            ->middleware(['can:gudep.view', 'throttle:30,1'])
            ->name('administration.development.evidence.download');

        Route::get('/administrasi/keuangan-sarana/bukti/{evidence}', [GudepCashEvidenceController::class, 'download'])
            ->whereNumber('evidence')
            ->middleware(['can:gudep.finance.view', 'throttle:30,1'])
            ->name('administration.finance.evidence.download');

        Route::get('/administrasi/akreditasi', GudepAccreditationPortfolio::class)
            ->middleware('can:gudep.view')
            ->name('administration.accreditation');

        // v2: standalone finance workspace, preserving the legacy URL for old links.
        Route::get('/keuangan', GudepFinance::class)
            ->middleware('can:gudep.finance.view')
            ->name('finance.index');

        Route::get('/keuangan/rkag', GudepRkag::class)
            ->middleware('can:gudep.finance.view')
            ->name('finance.rkag');

        Route::get('/keuangan/lpj', GudepFinancialReports::class)
            ->middleware('can:gudep.finance.view')
            ->name('finance.lpj');

        Route::get('/kegiatan/{activity}/lpj-khusus', GudepActivityReportEditor::class)
            ->whereNumber('activity')
            ->middleware('can:reports.activities')
            ->name('activities.special-reports');

        Route::get('/administrasi/keuangan-sarana', GudepFinance::class)
            ->middleware('can:gudep.finance.view')
            ->name('administration.finance');

        Route::get('/administrasi/operasional', GudepOperations::class)
            ->middleware('can:gudep.view')
            ->name('administration.operations');

        Route::get('/administrasi/pembinaan', GudepDevelopment::class)
            ->middleware('can:gudep.view')
            ->name('administration.development');

        Route::get('/administrasi/program-kerja', GudepProgramPlanner::class)
            ->middleware('can:gudep.view')
            ->name('administration.programs');

        Route::get('/administrasi/program-kerja/{sheet}/cetak', GudepProgramSheetPrintController::class)
            ->whereNumber('sheet')
            ->middleware(['can:gudep.view', 'throttle:30,1'])
            ->name('administration.programs.print');

        Route::get('/administrasi/organisasi', GudepOrganization::class)
            ->middleware('can:gudep.view')
            ->name('administration.organization');

        Route::get('/administrasi/organisasi/sk/{document}', [GudepOfficerDocumentController::class, 'download'])
            ->whereNumber('document')
            ->middleware(['can:gudep.view', 'throttle:30,1'])
            ->name('administration.officers.sk.download');

        Route::get('/inventaris', Index::class)
            ->middleware('can:inventory.view')
            ->name('inventory.index');

        Route::get('/inventaris/barang/{item}/label', InventoryItemLabelController::class)
            ->whereNumber('item')->middleware(['can:inventory.labels.print', 'throttle:30,1'])
            ->name('inventory.items.labels');

        Route::get('/inventaris/verifikasi/{school}/{item}', InventoryItemVerificationController::class)
            ->whereNumber(['school', 'item'])->middleware(['can:inventory.view', 'throttle:60,1'])
            ->name('inventory.items.verify');

        Route::get('/inventaris/aset/label-massal', InventoryAssetBatchLabelController::class)
            ->name('inventory.assets.batch-labels');
        Route::get('/inventaris/aset/{asset}/label', InventoryAssetLabelController::class)
            ->whereNumber('asset')->middleware(['can:inventory.labels.print', 'throttle:30,1'])
            ->name('inventory.assets.labels');

        Route::get('/inventaris/verifikasi-aset/{school}/{asset}', InventoryAssetVerificationController::class)
            ->whereNumber(['school', 'asset'])->middleware(['can:inventory.view', 'throttle:60,1'])
            ->name('inventory.assets.verify');

        Route::get('/inventaris/pindai', InventoryQrScannerController::class)
            ->middleware(['can:inventory.view', 'throttle:60,1'])
            ->name('inventory.items.scan');

        Route::get('/inventaris/peminjaman', Loans::class)
            ->middleware('can:inventory.view')
            ->name('inventory.loans.index');

        Route::post('/inventaris/peminjaman/bukti/{event}', [InventoryLoanEvidenceController::class, 'store'])
            ->whereNumber('event')->middleware('throttle:20,1')
            ->name('inventory.loans.evidence.store');
        Route::get('/inventaris/peminjaman/foto/{evidence}', [InventoryLoanEvidenceController::class, 'show'])
            ->whereNumber('evidence')->middleware(['can:inventory.view', 'throttle:60,1'])
            ->name('inventory.loans.evidence.show');

        Route::get('/inventaris/peminjaman/{loan}/dokumen/{type}/pratinjau', InventoryLoanDocumentPreviewController::class)
            ->whereNumber('loan')
            ->whereIn('type', ['handover', 'return'])
            ->middleware(['can:inventory.view', 'throttle:20,1'])
            ->name('inventory.loans.documents.preview');

        Route::post('/inventaris/peminjaman/{loan}/dokumen/{type}/terbitkan', [InventoryLoanIssuedDocumentController::class, 'issue'])
            ->whereNumber('loan')->whereIn('type', ['handover', 'return'])
            ->middleware(['can:inventory.documents.reprint', 'throttle:10,1'])
            ->name('inventory.loans.documents.issue');

        Route::get('/inventaris/dokumen/{document}', [InventoryLoanIssuedDocumentController::class, 'show'])
            ->whereNumber('document')->middleware('can:inventory.view')
            ->name('inventory.loans.documents.show');

        Route::post('/inventaris/dokumen/{document}/cetak-ulang', [InventoryLoanIssuedDocumentController::class, 'logReprint'])
            ->whereNumber('document')->middleware(['can:inventory.documents.reprint', 'throttle:10,1'])
            ->name('inventory.loans.documents.reprint');

        Route::post('/inventaris/dokumen/{document}/koreksi', [InventoryLoanIssuedDocumentController::class, 'correct'])
            ->whereNumber('document')->middleware(['can:inventory.documents.correct', 'throttle:5,1'])
            ->name('inventory.loans.documents.correct');

        Route::view(
            '/master/tahun-ajaran',
            'master.academic-years'
        )
            ->middleware(
                'can:academic_years.view'
            )
            ->name(
                'academic-years.index'
            );

        Route::view(
            '/master/semester',
            'master.semesters'
        )
            ->middleware(
                'can:semesters.view'
            )
            ->name(
                'semesters.index'
            );

        Route::view(
            '/master/kelas',
            'master.classrooms'
        )
            ->middleware(
                'can:classrooms.view'
            )
            ->name(
                'classrooms.index'
            );

        Route::view(
            '/master/gugus-depan',
            'master.scout-groups'
        )
            ->middleware(
                'can:gudep.view'
            )
            ->name(
                'scout-groups.index'
            );

        Route::view(
            '/master/pembina',
            'master.coaches'
        )
            ->middleware(
                'can:coaches.view'
            )
            ->name(
                'coaches.index'
            );

        Route::view(
            '/master/siswa',
            'master.students'
        )
            ->middleware(
                'can:students.view'
            )
            ->name(
                'students.index'
            );

        Route::view(
            '/master/regu-barung',
            'master.scout-units'
        )
            ->middleware(
                'can:scout_units.view'
            )
            ->name(
                'scout-units.index'
            );

        Route::view(
            '/kegiatan',
            'activities.index'
        )
            ->middleware(
                'can:activities.view'
            )
            ->name(
                'activities.index'
            );

        Route::view(
            '/absensi',
            'attendances.index'
        )
            ->middleware(
                'can:attendance_sessions.view'
            )
            ->name(
                'attendances.index'
            );

        Route::get(
            '/kegiatan/{activityId}/absensi',
            function (int $activityId) {
                return view(
                    'attendances.manage',
                    compact('activityId')
                );
            }
        )
            ->middleware(
                'can:attendance_sessions.view'
            )
            ->name(
                'attendances.manage'
            );

        Route::get('/kegiatan/{activityId}/absensi/{sessionId}/cetak', [ActivityAttendancePrintController::class, 'school'])
            ->whereNumber(['activityId', 'sessionId'])->middleware('can:attendance_sessions.view')->name('attendances.print');

        Route::get(
            '/master/siswa/{studentId}/akun',
            function (int $studentId) {
                return view(
                    'master.student-account',
                    compact('studentId')
                );
            }
        )
            ->middleware(
                'can:student_accounts.manage'
            )
            ->name(
                'student-accounts.manage'
            );

        Route::get(
            '/master/pembina/{coachId}/akun',
            function (int $coachId) {
                return view('master.coach-account', compact('coachId'));
            }
        )
            ->middleware('can:coach_accounts.manage')
            ->name('coach-accounts.manage');

        Route::view('/admin/persetujuan-user', 'admin.user-approvals')
            ->middleware('can:user_approvals.manage')
            ->name('user-approvals.index');

        Route::view('/admin/akun-pembina', 'admin.account-directory', ['type' => 'coach'])
            ->middleware('can:coach_accounts.manage')
            ->name('coach-accounts.index');

        Route::view('/admin/akun-siswa', 'admin.account-directory', ['type' => 'student'])
            ->middleware('can:student_accounts.manage')
            ->name('student-accounts.index');

        Route::view(
            '/absensi-saya',
            'attendances.self'
        )
            ->middleware(
                'can:attendances.self'
            )
            ->name(
                'attendances.self'
            );

        /*
        |--------------------------------------------------------------------------
        | Persuratan
        |--------------------------------------------------------------------------
        */

        Route::view('/persuratan/surat-masuk', 'letters.incoming')
            ->middleware('can:letters.view')
            ->name('letters.incoming');

        Route::view('/persuratan/surat-keluar', 'letters.outgoing')
            ->middleware('can:letters.view')
            ->name('letters.outgoing');

        Route::view('/persuratan/template', 'letters.templates')
            ->middleware('can:letters.templates')
            ->name('letters.templates');

        Route::view('/persuratan/pengaturan', 'letters.settings')
            ->middleware('can:letters.settings')
            ->name('letters.settings');

        /*
        |--------------------------------------------------------------------------
        | Jurnal Kegiatan
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/jurnal',
            'journals.index'
        )
            ->middleware(
                'can:journals.view'
            )
            ->name(
                'journals.index'
            );

        Route::get(
            '/kegiatan/{activityId}/jurnal',
            function (int $activityId) {
                return view(
                    'journals.manage',
                    compact('activityId')
                );
            }
        )
            ->middleware(
                'can:journals.view'
            )
            ->name(
                'journals.manage'
            );

        Route::get('/jurnal/lampiran/{attachment}', function (int $attachment) {
            $schoolId = app(SchoolContext::class)->id();
            abort_unless($schoolId, 404);
            $file = JournalAttachment::query()->where('school_id', $schoolId)
                ->whereHas('journal')->findOrFail($attachment);
            $disk = Storage::disk($file->storageDisk());
            abort_unless($disk->exists($file->path), 404);

            return $disk->download($file->path, $file->original_name, [
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Type' => $file->mime_type,
            ]);
        })->middleware('can:journals.view')->name('journals.attachments.show');

        /*
        |--------------------------------------------------------------------------
        | Pengumuman
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/pengumuman',
            'announcements.index'
        )
            ->middleware(
                'can:announcements.view'
            )
            ->name(
                'announcements.index'
            );

        Route::get(
            '/pengumuman/buat',
            function () {
                return view(
                    'announcements.manage',
                    [
                        'announcementId' => null,
                    ]
                );
            }
        )
            ->middleware(
                'can:announcements.create'
            )
            ->name(
                'announcements.create'
            );

        Route::get(
            '/pengumuman/{announcementId}/edit',
            function (int $announcementId) {
                return view(
                    'announcements.manage',
                    compact(
                        'announcementId'
                    )
                );
            }
        )
            ->middleware(
                'can:announcements.update'
            )
            ->name(
                'announcements.edit'
            );

        /*
        |--------------------------------------------------------------------------
        | Pengumuman yang diterima pengguna
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/pengumuman-saya',
            'announcements.my'
        )
            ->middleware(
                'can:announcements.my'
            )
            ->name(
                'announcements.my'
            );

        /*
        |--------------------------------------------------------------------------
        | Pengaturan Notifikasi
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/pengaturan-notifikasi',
            'notification-settings.manage'
        )
            ->name(
                'notification-settings.manage'
            );

        /*
        |--------------------------------------------------------------------------
        | Penilaian
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/penilaian/pengaturan',
            'assessments.settings'
        )
            ->middleware(
                'can:assessments.view'
            )
            ->name(
                'assessments.settings'
            );

        Route::view(
            '/penilaian/input',
            'assessments.scores'
        )
            ->middleware(
                'can:assessments.scores.view'
            )
            ->name(
                'assessments.scores'
            );

        /*
        |--------------------------------------------------------------------------
        | Laporan
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/laporan/nilai',
            'reports.grades'
        )
            ->middleware(
                'can:reports.grades.view'
            )
            ->name(
                'reports.grades'
            );

        Route::match(['GET', 'POST'],
            '/laporan/nilai/pdf',
            [
                ReportPdfController::class,
                'grades',
            ]
        )
            ->middleware(
                'can:reports.export'
            )
            ->name(
                'reports.grades.pdf'
            );

        Route::view(
            '/laporan/absensi',
            'reports.attendance'
        )
            ->middleware(
                'can:reports.attendance.view'
            )
            ->name(
                'reports.attendance'
            );

        Route::view('/laporan/absensi/detail', 'reports.attendance-detail')
            ->middleware('can:reports.attendance.view')->name('reports.attendance.detail');

        Route::get(
            '/laporan/absensi/pdf',
            [
                ReportPdfController::class,
                'attendance',
            ]
        )
            ->middleware(
                'can:reports.export'
            )
            ->name(
                'reports.attendance.pdf'
            );

        Route::view('/laporan/lpj', 'reports.lpj')
            ->middleware('can:reports.lpj.view')
            ->name('reports.lpj');

        Route::get('/laporan/lpj/pdf', LpjReportController::class)
            ->middleware('can:reports.export')
            ->name('reports.lpj.pdf');

        Route::view(
            '/pengaturan/dokumen-sekolah',
            'settings.school-documents'
        )
            ->middleware(
                'can:school_documents.view'
            )
            ->name(
                'settings.school-documents'
            );

        Route::view(
            '/pengaturan/bobot-kehadiran',
            'settings.attendance-scoring'
        )
            ->middleware(
                'can:attendance_score_settings.view'
            )
            ->name(
                'settings.attendance-scoring'
            );

        Route::view(
            '/penilaian/kegiatan',
            'assessments.activity-index'
        )
            ->middleware(
                'can:activity_assessments.view'
            )
            ->name(
                'activity-assessments.index'
            );

        Route::view('/kegiatan/{activity}/penilaian', 'assessments.activity-workspace', ['global' => false])
            ->middleware('can:activity_assessments.view')->whereNumber('activity')->name('activity-assessments.workspace');

        Route::view(
            '/penilaian/kegiatan/{assessment}/kelola',
            'assessments.activity-edit'
        )
            ->middleware(
                'can:activity_assessments.view'
            )
            ->whereNumber(
                'assessment'
            )
            ->name(
                'activity-assessments.edit'
            );

        Route::view(
            '/penilaian/kegiatan/{assessment}/nilai',
            'assessments.activity-score'
        )
            ->middleware(
                'can:activity_assessments.score'
            )
            ->whereNumber(
                'assessment'
            )
            ->name(
                'activity-assessments.score'
            );

        Route::view(
            '/penilaian/sinkronisasi',
            'assessments.synchronization'
        )
            ->middleware(
                'can:assessment_sync.view'
            )
            ->name(
                'assessment-sync.index'
            );

        Route::view(
            '/penilaian/audit',
            'assessments.audit'
        )
            ->middleware(
                'can:assessment_audit.view'
            )
            ->name(
                'assessment-audit.index'
            );

        Route::view(
            '/penilaian/kunci-semester',
            'assessments.semester-closures'
        )
            ->middleware(
                'can:semester_closures.view'
            )
            ->name(
                'semester-closures.index'
            );

        Route::view(
            '/persuratan/dokumen-terbit',
            'reports.published-documents'
        )
            ->middleware(
                'can:report_verifications.view'
            )
            ->name(
                'reports.published-documents.index'
            );

        Route::get(
            '/persuratan/dokumen-terbit/{code}',
            [
                PublishedDocumentController::class,
                'show',
            ]
        )
            ->where(
                'code',
                '[a-f0-9]{48}'
            )
            ->middleware(
                'can:report_verifications.view'
            )
            ->name(
                'reports.published-documents.show'
            );

        Route::get('/persuratan/batch-dokumen/{batchId}/ekspor/{format}', [PublishedDocumentController::class, 'exportBatch'])
            ->whereNumber('batchId')->whereIn('format', ['csv', 'xlsx', 'zip'])
            ->middleware(['can:report_verifications.view', 'can:report_verifications.manage', 'can:reports.export'])
            ->name('reports.published-documents.batch-export');

        Route::post('/persuratan/dokumen-terbit/{code}/arsip', [PublishedDocumentController::class, 'attach'])
            ->where('code', '[a-f0-9]{48}')
            ->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])
            ->name('reports.published-documents.attach');
        Route::post('/persuratan/dokumen-terbit/{code}/revisi', [PublishedDocumentController::class, 'proposeRevision'])
            ->where('code', '[a-f0-9]{48}')
            ->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])->name('reports.published-documents.revisions.store');
        Route::livewire('/persuratan/dokumen-terbit/{code}/revisi', DocumentRevision::class)
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])
            ->name('reports.published-documents.revisions.edit');
        Route::get('/persuratan/dokumen-terbit/{code}/data-pencetakan', [PublishedDocumentController::class, 'printData'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage', 'can:reports.export'])
            ->name('reports.published-documents.print-data');
        Route::post('/persuratan/dokumen-terbit/{code}/kode-penerima', [PublishedDocumentController::class, 'preparePrintCodes'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage', 'can:reports.export'])
            ->name('reports.published-documents.print-codes.prepare');
        Route::post('/persuratan/dokumen-terbit/{code}/ubah-kode-penerima', [PublishedDocumentController::class, 'changePrintCode'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage', 'can:reports.export'])
            ->name('reports.published-documents.print-codes.change');
        Route::post('/persuratan/dokumen-terbit/{code}/pencabutan', [PublishedDocumentController::class, 'revokeDocument'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])
            ->name('reports.published-documents.revoke');
        Route::post('/persuratan/dokumen-terbit/{code}/distribusi', [PublishedDocumentController::class, 'markDistributed'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])
            ->name('reports.published-documents.distribute');
        Route::get('/persuratan/dokumen-terbit/{code}/pilih/{entity}', [PublishedDocumentController::class, 'chooseEntity'])
            ->where('code', '[a-f0-9]{48}')->whereIn('entity', ['penerima-batch', 'prestasi'])
            ->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])->name('reports.published-documents.entity.choose');
        Route::post('/persuratan/dokumen-terbit/{code}/keputusan-revisi', [PublishedDocumentController::class, 'decideRevision'])
            ->where('code', '[a-f0-9]{48}')
            ->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])->name('reports.published-documents.revisions.decide');
        Route::post('/persuratan/dokumen-terbit/{code}/tautan-penerima', [DocumentRecipientVerificationController::class, 'issue'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage', 'throttle:30,1'])
            ->name('reports.published-documents.recipient-links.issue');
        Route::delete('/persuratan/dokumen-terbit/{code}/tautan-penerima', [DocumentRecipientVerificationController::class, 'revoke'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])
            ->name('reports.published-documents.recipient-links.revoke');
        Route::post('/persuratan/dokumen-terbit/{code}/penerima-batch', [PublishedDocumentController::class, 'addBatchRecipient'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])
            ->name('reports.published-documents.batch-recipient.store');
        Route::post('/persuratan/dokumen-terbit/{code}/prestasi', [PublishedDocumentController::class, 'linkAchievement'])
            ->where('code', '[a-f0-9]{48}')->middleware(['can:report_verifications.view', 'can:report_verifications.manage'])
            ->name('reports.published-documents.achievement.store');

        Route::get(
            '/persuratan/dokumen-terbit/{code}/download',
            [
                PublishedDocumentController::class,
                'download',
            ]
        )
            ->where(
                'code',
                '[a-f0-9]{48}'
            )
            ->middleware([
                'can:report_verifications.view',
                'can:reports.export',
            ])
            ->name(
                'reports.published-documents.download'
            );

        /*
        |--------------------------------------------------------------------------
        | Area Personal Siswa
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/profil-pramuka-saya',
            'student.scout-profile'
        )->name('student.scout-profile');

        Route::view(
            '/riwayat-nilai',
            'student.grade-history'
        )->name('student.grade-history');

        Route::view(
            '/nilai-saya',
            'student.grades'
        )
            ->name(
                'student.grades'
            );

        Route::view(
            '/keterampilan-saya',
            'student.skills'
        )->name('student.skills');

        /*
        |--------------------------------------------------------------------------
        | Dokumen Siswa
        |--------------------------------------------------------------------------
        */

        Route::view(
            '/dokumen-saya',
            'student.documents'
        )->name('student.documents');

        Route::get(
            '/dokumen-saya/{code}/download',
            [
                StudentDocumentController::class,
                'download',
            ]
        )
            ->where(
                'code',
                '[a-f0-9]{48}'
            )
            ->name(
                'student.documents.download'
            );

    });
});

/*
|--------------------------------------------------------------------------
| Starter Kit
|--------------------------------------------------------------------------
*/

Route::get('/juri/{token}', [ActivityJudgeController::class, 'show'])
    ->where('token', '[a-zA-Z0-9]{64}')->middleware('throttle:60,1')->name('activity-judges.show');
Route::post('/juri/{token}', [ActivityJudgeController::class, 'store'])
    ->where('token', '[a-zA-Z0-9]{64}')->middleware('throttle:30,1')->name('activity-judges.store');

Route::view('/kegiatan/{activityId}/keaktifan', 'assessments.activity-participation')
    ->whereNumber('activityId')->middleware(['auth', 'school', 'school.required', 'can:activity_assessments.view'])
    ->name('activity-participation.show');

require __DIR__.'/settings.php';

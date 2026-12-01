<?php

namespace App\Services;

use App\Models\ReportVerification;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class StudentDocumentAccessService
{
    public function student(User $user): ?Student
    {
        return Student::query()
            ->where('user_id', $user->id)
            ->first();
    }

    public function queryFor(User $user): Builder
    {
        abort_unless(
            $user->hasRole('student'),
            403
        );

        $student = $this->student($user);

        if (! $student) {
            /*
            |--------------------------------------------------------------------------
            | Query yang pasti kosong
            |--------------------------------------------------------------------------
            */
            return ReportVerification::query()
                ->whereRaw('1 = 0');
        }

        return ReportVerification::query()
            ->where(
                'school_id',
                $student->school_id
            )
            ->where(
                function (Builder $query) use (
                    $student,
                    $user
                ): void {
                    $query->where(fn (Builder $legacy) => $this->legacyDocuments($legacy, $student, $user))
                        ->orWhere(fn (Builder $registry) => $registry
                            ->where('registry_status', 'issued')
                            ->whereNotNull('issued_at')
                            ->whereExists(function (QueryBuilder $links) use ($student): void {
                                $links->from('document_recipient_links')
                                    ->whereColumn('report_verification_id', 'report_verifications.id')
                                    ->where(function (QueryBuilder $identity) use ($student): void {
                                        $identity->where(fn (QueryBuilder $profile) => $profile
                                            ->where('identity_type', 'student')->where('identity_id', $student->id));

                                        if ($student->person_id !== null) {
                                            $identity->orWhere(fn (QueryBuilder $person) => $person
                                                ->where('identity_type', 'person')->where('identity_id', $student->person_id));
                                        }
                                    });
                            }));
                }
            );
    }

    private function legacyDocuments(Builder $query, Student $student, User $user): void
    {
        $query->whereNull('registry_status')->whereNotNull('archived_at')->where(
            function (Builder $query) use (
                $student,
                $user
            ): void {
                /*
                |--------------------------------------------------------------------------
                | Satu siswa
                |--------------------------------------------------------------------------
                */

                $query->where(
                    'metadata->student_id',
                    $student->id
                );

                /*
                |--------------------------------------------------------------------------
                | Banyak siswa
                |--------------------------------------------------------------------------
                */

                $query->orWhereJsonContains(
                    'metadata->student_ids',
                    $student->id
                );

                $query->orWhereJsonContains(
                    'metadata->student_ids',
                    (string) $student->id
                );

                /*
                |--------------------------------------------------------------------------
                | Satu user
                |--------------------------------------------------------------------------
                */

                $query->orWhere(
                    'metadata->recipient_user_id',
                    $user->id
                );

                /*
                |--------------------------------------------------------------------------
                | Banyak user
                |--------------------------------------------------------------------------
                */

                $query->orWhereJsonContains(
                    'metadata->recipient_user_ids',
                    $user->id
                );

                $query->orWhereJsonContains(
                    'metadata->recipient_user_ids',
                    (string) $user->id
                );
            }
        );
    }

    public function mayDownloadArchive(ReportVerification $document): bool
    {
        if ($document->registry_status === null) {
            return filled($document->file_path);
        }

        $recipients = $document->metadata['recipients'] ?? [];

        return $document->hasArchivedPdf()
            && $document->publicStatus() === 'valid'
            && ($document->metadata['security_classification'] ?? null) === 'Biasa'
            && ($document->metadata['recipient_mode'] ?? null) !== 'collective'
            && is_array($recipients)
            && count($recipients) === 1
            && ($recipients[0]['type'] ?? null) === 'registered';
    }

    public function findForUser(
        User $user,
        string $code
    ): ReportVerification {
        abort_unless(
            preg_match(
                '/^[a-f0-9]{48}$/',
                strtolower($code)
            ) === 1,
            404
        );

        return $this
            ->queryFor($user)
            ->with([
                'school',
                'closure.academicYear',
                'closure.semester',
                'issuer',
            ])
            ->where(
                'code',
                strtolower($code)
            )
            ->firstOrFail();
    }

    public function countFor(
        User $user
    ): int {
        return $this
            ->queryFor($user)
            ->whereNull('revoked_at')
            ->count();
    }
}

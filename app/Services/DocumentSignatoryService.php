<?php

namespace App\Services;

use App\Models\Coach;
use App\Models\DocumentSignatoryProfile;
use App\Models\SchoolDocumentSetting;
use App\Models\ScoutAdministrationProfile;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class DocumentSignatoryService
{
    public const SLOTS = ['principal' => 'principalSignatoryUserId', 'responsible' => 'responsibleSignatoryUserId', 'coordinator' => 'coordinatorSignatoryUserId', 'default_letter' => 'defaultLetterSignatoryUserId'];

    public function registryConfigured(int $schoolId, string $issuer): array
    {
        $setting = SchoolDocumentSetting::query()->where('school_id', $schoolId)->first();
        $options = [];
        $profile = ScoutAdministrationProfile::query()->where('school_id', $schoolId)->where('type', $issuer)->where('is_active', true)->first();
        if ($profile?->default_signatory_user_id) {
            try {
                $options['issuer'] = $this->resolve($profile->default_signatory_user_id, $schoolId);
            } catch (ValidationException) {
                // Stale settings are excluded until corrected by the school.
            }
        }
        foreach (array_keys(self::SLOTS) as $slot) {
            try {
                $resolved = $this->configured($setting, $slot, $schoolId);
                if (filled($resolved['name'] ?? null)) {
                    $options[$slot] = $resolved;
                }
            } catch (ValidationException) {
                continue;
            }
        }

        return $options;
    }

    public function registryMembers(int $schoolId): Collection
    {
        return $this->usersForSchool($schoolId)
            ->whereIn('system_role', ['coach', 'school_admin', 'principal', 'scout_admin', 'super_admin'])
            ->map(fn (User $user): array => [
                'key' => 'user:'.$user->id, 'identity' => $user->person_id ? 'person:'.$user->person_id : 'user:'.$user->id, 'name' => $user->name, 'person_id' => $user->person_id,
            ])->concat($this->coachesForSchool($schoolId)->map(fn (Coach $coach): array => [
                'key' => 'coach:'.$coach->id, 'identity' => $coach->person_id ? 'person:'.$coach->person_id : 'coach:'.$coach->id, 'name' => $coach->name, 'person_id' => $coach->person_id,
            ]))->unique('identity')->sortBy('name')->values();
    }

    public function registrySnapshots(array $rows, int $schoolId, string $issuer): array
    {
        $configured = null;
        $members = null;
        $snapshots = [];
        foreach ($rows as $index => $row) {
            $source = $row['source'];
            $member = null;
            $reference = $row['reference'] ?? '';
            $name = trim((string) ($row['name'] ?? ''));
            $position = trim((string) ($row['position'] ?? ''));
            if ($source === 'manual' && $name === '' && $position === '' && count($rows) === 1 && blank($row['institution'] ?? null)) {
                continue;
            }
            if ($source === 'configured') {
                $configured ??= $this->registryConfigured($schoolId, $issuer);
                $identity = $configured[$reference] ?? null;
            } elseif ($source === 'member') {
                $members ??= $this->registryMembers($schoolId)->keyBy('key');
                $member = $members->get($reference);
                $identity = $member
                    ? (str_starts_with($reference, 'user:') ? $this->resolve((int) substr($reference, 5), $schoolId) : $this->resolveCoach((int) substr($reference, 6), $schoolId))
                    : null;
            } else {
                $identity = ['name' => $name, 'position' => $position];
            }

            if (blank($identity['name'] ?? null)) {
                $field = $source === 'manual' ? 'name' : 'reference';
                throw ValidationException::withMessages(["signatories.$index.$field" => 'Pilih penandatangan yang tersedia di sekolah aktif atau isi nama lengkap.']);
            }
            $position = $position ?: trim((string) ($identity['position'] ?? ''));
            if ($position === '') {
                throw ValidationException::withMessages(["signatories.$index.position" => 'Isi jabatan penandatangan pada dokumen.']);
            }
            $snapshots[] = [
                'source' => $source,
                'reference' => $source === 'manual' ? null : $reference,
                'person_id' => $member['person_id'] ?? null,
                'user_id' => $identity['user_id'] ?? null,
                'name' => $identity['name'],
                'position' => $position,
                'institution' => trim((string) ($row['institution'] ?? '')),
                'order' => count($snapshots) + 1,
            ];
        }

        return $snapshots;
    }

    public function configured(?SchoolDocumentSetting $setting, string $slot, int $schoolId): ?array
    {
        abort_unless(array_key_exists($slot, self::SLOTS), 422);
        if (! $setting) {
            return null;
        }
        abort_unless((int) $setting->school_id === $schoolId, 404);
        $userId = $setting->getAttribute($slot.'_signatory_user_id');
        if ($userId) {
            return $this->resolve((int) $userId, $schoolId);
        }
        $manual = $setting->manual_signatories[$slot] ?? null;
        if (! empty($manual['coach_id'])) {
            return $this->resolveCoach((int) $manual['coach_id'], $schoolId);
        }
        if (! $manual || ! filled($manual['name'] ?? null)) {
            return null;
        }
        $number = trim((string) ($manual['identifier_number'] ?? ''));
        $type = $manual['identifier_type'] ?? 'NIP';

        return ['user_id' => null, 'name' => $manual['name'], 'position' => $manual['position'],
            'identifier_type' => $type, 'identifier_number' => $number,
            'identity' => $number !== '' ? $type.'. '.$number : ''];
    }

    /** @return Collection<int, Coach> */
    public function coachesForSchool(int $schoolId): Collection
    {
        return Coach::query()->where('school_id', $schoolId)->where('is_active', true)
            ->whereNull('user_id')->orderBy('name')->get();
    }

    public function resolveCoach(int $coachId, int $schoolId): array
    {
        $coach = Coach::query()->where('school_id', $schoolId)->where('is_active', true)->find($coachId);
        if (! $coach) {
            throw ValidationException::withMessages(['signatory' => 'Pembina tidak tersedia. Pilih pembina aktif dari sekolah ini.']);
        }
        if ($coach->user_id) {
            $user = User::query()->where('is_active', true)
                ->whereHas('schoolMemberships', fn ($membership) => $membership
                    ->where('school_id', $schoolId)->where('is_active', true)->whereNull('left_at'))
                ->find($coach->user_id);
            if (! $user) {
                throw ValidationException::withMessages(['signatory' => 'Akun pembina tidak aktif atau tidak memiliki keanggotaan aktif di sekolah ini.']);
            }

            return $this->identityFor($user, $schoolId);
        }
        $number = trim((string) $coach->nip);

        return ['user_id' => null, 'name' => $coach->name, 'position' => $coach->position ?: 'Pembina Pramuka',
            'identifier_type' => 'NTA', 'identifier_number' => $number, 'identity' => $number !== '' ? 'NTA. '.$number : ''];
    }

    public function forReport(?SchoolDocumentSetting $setting, int $schoolId, array $slots, array $requiredNames = []): array
    {
        $signatories = [];
        $labels = ['principal' => 'Kepala Sekolah', 'responsible' => 'Penanggung Jawab', 'coordinator' => 'Koordinator'];
        foreach ($slots as $slot) {
            try {
                $identity = $this->configured($setting, $slot, $schoolId);
                if ($identity === null && $slot === 'responsible' && $setting?->responsible_coach_id) {
                    $identity = $this->resolveCoach($setting->responsible_coach_id, $schoolId);
                }
                $signatories[$slot] = $identity;
            } catch (ValidationException) {
                $this->reportSignatoryError('Penandatangan '.$labels[$slot].' tidak lagi tersedia. Perbarui konfigurasi pada Pengaturan → Dokumen Sekolah.');
            }
            if (array_key_exists($slot, $requiredNames) && blank($identity['name'] ?? $requiredNames[$slot])) {
                $this->reportSignatoryError('Lengkapi penandatangan '.$labels[$slot].' pada Pengaturan → Dokumen Sekolah sebelum menerbitkan PDF.');
            }
        }

        return $signatories;
    }

    private function reportSignatoryError(string $message): never
    {
        $response = request()->expectsJson()
            ? response()->json(['message' => $message, 'errors' => ['signatory' => [$message]]], 422)
            : response()->view('errors.layout', [
                'code' => 422,
                'errorDescription' => $message,
                'errorActionUrl' => auth()->user()?->can('school_documents.view') ? route('settings.school-documents') : null,
                'errorActionLabel' => 'Buka Pengaturan Dokumen Sekolah',
            ], 422);

        throw new HttpResponseException($response);
    }

    /** @return Collection<int, User> */
    public function usersForSchool(int $schoolId): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($schoolId): void {
                $query->whereHas('schoolMemberships', function ($membership) use ($schoolId): void {
                    $membership->where('school_id', $schoolId)->where('is_active', true)->whereNull('left_at');
                })->orWhere(function ($legacy) use ($schoolId): void {
                    $legacy->whereDoesntHave('schoolMemberships')
                        ->whereHas('coach', fn ($coach) => $coach->where('school_id', $schoolId)->where('is_active', true));
                });
            })
            ->with(['coach' => fn ($query) => $query->withTrashed()])
            ->orderBy('name')
            ->get();
    }

    /** @return array{user_id:int|null,name:string,position:string,identifier_type:string,identifier_number:string,identity:string} */
    public function resolve(?int $userId, int $schoolId): array
    {
        if (! $userId) {
            return $this->empty();
        }

        $user = $this->usersForSchool($schoolId)->firstWhere('id', $userId);

        if (! $user) {
            throw ValidationException::withMessages([
                'signatory' => 'User penandatangan tidak aktif atau bukan anggota sekolah aktif.',
            ]);
        }

        return $this->identityFor($user, $schoolId);
    }

    /** @return array{user_id:int,name:string,position:string,identifier_type:string,identifier_number:string,identity:string} */
    public function identityFor(User $user, int $schoolId): array
    {
        $coach = Coach::query()->withTrashed()->where('school_id', $schoolId)->where('user_id', $user->id)->first();
        $profile = DocumentSignatoryProfile::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        $position = trim((string) ($profile?->position ?: $coach?->position));
        $profileType = strtoupper(trim((string) ($profile?->identifier_type ?? '')));
        $profileNumber = trim((string) ($profile?->identifier_number ?? ''));
        $nta = $profileType === 'NTA' ? $profileNumber : '';
        if ($nta === '') {
            $nta = trim((string) $coach?->nip);
        }
        $nip = $profileType === 'NIP' ? $profileNumber : '';
        $identifierType = $nta !== '' ? 'NTA' : ($nip !== '' ? 'NIP' : '');
        $identifierNumber = $nta !== '' ? $nta : $nip;
        $identity = $identifierNumber !== '' ? $identifierType.'. '.$identifierNumber : '';

        return [
            'user_id' => (int) $user->id,
            'name' => trim((string) $user->name),
            'position' => $position,
            'identifier_type' => $identifierType,
            'identifier_number' => $identifierNumber,
            'identity' => $identity,
        ];
    }

    public function saveProfile(
        int $schoolId,
        int $userId,
        ?string $position,
        ?string $identifierType,
        ?string $identifierNumber
    ): DocumentSignatoryProfile {
        $this->resolve($userId, $schoolId);

        $identifierType = strtoupper(trim((string) $identifierType));
        $identifierNumber = trim((string) $identifierNumber);

        if ($identifierNumber !== '' && ! in_array($identifierType, ['NIP', 'NTA'], true)) {
            throw ValidationException::withMessages([
                'profileIdentifierType' => 'Jenis identitas harus NIP atau NTA.',
            ]);
        }

        return DocumentSignatoryProfile::query()->updateOrCreate(
            ['school_id' => $schoolId, 'user_id' => $userId],
            [
                'position' => $this->nullable($position),
                'identifier_type' => $identifierNumber !== '' ? $identifierType : null,
                'identifier_number' => $identifierNumber !== '' ? $identifierNumber : null,
                'is_active' => true,
            ]
        );
    }

    private function nullable(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @return array{user_id:null,name:string,position:string,identifier_type:string,identifier_number:string,identity:string} */
    private function empty(): array
    {
        return [
            'user_id' => null,
            'name' => '',
            'position' => '',
            'identifier_type' => '',
            'identifier_number' => '',
            'identity' => '',
        ];
    }
}

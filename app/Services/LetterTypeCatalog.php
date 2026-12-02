<?php

namespace App\Services;

use App\Models\LetterType;
use App\Support\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LetterTypeCatalog
{
    public function add(string $name, bool $global = false): LetterType
    {
        abort_unless(auth()->user()?->can('document_types.create'), 403);
        abort_if($global && ! auth()->user()->isSuperAdmin(), 403);
        $schoolId = $global ? null : app(SchoolContext::class)->id();
        abort_if(! $global && $schoolId === null, 409, 'Pilih sekolah aktif terlebih dahulu.');
        $name = $this->validateName($name);

        return DB::transaction(function () use ($schoolId, $name): LetterType {
            $this->lockCatalog();
            $existing = $this->findDuplicate($name, $schoolId);
            if ($existing !== null) {
                if ($existing->is_active && ($schoolId !== null || $existing->school_id === null)) {
                    return $existing;
                }

                throw ValidationException::withMessages(['newDocumentType' => 'Nama jenis dokumen sudah digunakan atau tidak aktif.']);
            }
            $this->rejectReservedGlobalName($name, $schoolId);

            $types = LetterType::withoutGlobalScope('school')->where('school_id', $schoolId);
            $codes = array_fill_keys((clone $types)->pluck('code')->all(), true);
            $number = $schoolId === null ? 1 : 5;
            $format = $schoolId === null ? 'G%02d' : '%02d';
            while (isset($codes[sprintf($format, $number)])) {
                $number++;
            }

            return LetterType::query()->create([
                'school_id' => $schoolId,
                'name' => $name,
                'code' => sprintf($format, $number),
                'sort_order' => ((int) $types->max('sort_order')) + 1,
                'is_active' => true,
            ]);
        }, 3);
    }

    public function editable(int $id): LetterType
    {
        abort_unless(auth()->user()?->can('document_types.update'), 403);
        $type = LetterType::query()->find($id);
        abort_if($type === null, 404);
        abort_if($type->school_id === null && ! auth()->user()->isSuperAdmin(), 403);

        return $type;
    }

    public function update(int $id, string $name, bool $active): void
    {
        DB::transaction(function () use ($id, $name, $active): void {
            $this->lockCatalog();
            $type = $this->editable($id);
            $name = $this->validateName($name);
            if ($name !== $type->name || ($active && ! $type->is_active)) {
                $this->rejectReservedGlobalName($name, $type->school_id);
                if ($this->findDuplicate($name, $type->school_id, $type->id) !== null) {
                    throw ValidationException::withMessages(['newDocumentType' => 'Nama jenis dokumen sudah digunakan.']);
                }
            }

            $type->update(['name' => $name, 'is_active' => $active]);
        }, 3);
    }

    private function validateName(string $name): string
    {
        $name = Str::squish($name);
        Validator::make(
            ['newDocumentType' => $name],
            ['newDocumentType' => ['required', 'string', 'max:120']],
            attributes: ['newDocumentType' => 'nama jenis dokumen'],
        )->validate();

        return $name;
    }

    private function findDuplicate(string $name, ?int $schoolId, ?int $except = null): ?LetterType
    {
        $types = $schoolId === null ? LetterType::withoutGlobalScope('school') : LetterType::query()->visibleTo($schoolId);
        $name = mb_strtolower($name);

        return $types->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->orderBy('id')->cursor()
            ->first(fn (LetterType $type): bool => mb_strtolower(Str::squish($type->name)) === $name);
    }

    private function rejectReservedGlobalName(string $name, ?int $schoolId): void
    {
        if ($schoolId === null && in_array(mb_strtolower($name), array_map(mb_strtolower(...), array_column(LetterAdministrationBootstrapService::DEFAULT_TYPES, 1)), true)) {
            throw ValidationException::withMessages(['newDocumentType' => 'Nama ini digunakan oleh jenis dokumen bawaan sekolah.']);
        }
    }

    private function lockCatalog(): void
    {
        DB::table('permissions')->where('name', 'document_types.create')->where('guard_name', 'web')->lockForUpdate()->first();
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = ['document_types.view', 'document_types.create', 'document_types.update'];

    public function up(): void
    {
        $this->changeSchoolNullability(true);
        $this->changeLetterReferenceDeletion('restrict');

        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->foreignId('letter_type_id')->nullable()->constrained('letter_types')->restrictOnDelete();
            $table->index(['letter_type_id', 'school_id'], 'report_verifications_letter_type_school_index');
        });

        DB::table('report_verifications')->where('document_type', 'external')
            ->select(['id', 'school_id', 'metadata'])->chunkById(500, function ($documents): void {
                $references = $documents->mapWithKeys(function (object $document): array {
                    $id = data_get(json_decode($document->metadata ?? '', true), 'type_id');

                    return is_scalar($id) && ctype_digit((string) $id) ? [$document->id => (int) $id] : [];
                });
                $types = DB::table('letter_types')->whereIn('id', $references->unique()->values())->pluck('school_id', 'id');
                foreach ($documents as $document) {
                    $id = $references->get($document->id);
                    if ($id !== null && $types->has($id) && (int) $types->get($id) === (int) $document->school_id) {
                        DB::table('report_verifications')->where('id', $document->id)->update(['letter_type_id' => $id]);
                    }
                }
            });

        foreach (self::PERMISSIONS as $permission) {
            DB::table('permissions')->insertOrIgnore(['name' => $permission, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
        $permissions = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->pluck('id');
        $roles = DB::table('roles')->whereNull('school_id')->where('guard_name', 'web')->whereIn('name', ['school_admin', 'scout_admin'])->pluck('id');
        foreach ($roles as $role) {
            foreach ($permissions as $permission) {
                DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('letter_types')->whereNull('school_id')->exists()) {
            throw new RuntimeException('Master jenis dokumen global harus dipertahankan.');
        }

        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->dropForeign(['letter_type_id']);
        });
        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->dropIndex('report_verifications_letter_type_school_index');
            $table->dropColumn('letter_type_id');
        });
        $this->changeLetterReferenceDeletion('set null');
        $this->changeSchoolNullability(false);
        DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function changeSchoolNullability(bool $nullable): void
    {
        Schema::table('letter_types', function (Blueprint $table): void {
            $table->dropForeign(['school_id']);
        });
        Schema::table('letter_types', function (Blueprint $table) use ($nullable): void {
            $table->unsignedBigInteger('school_id')->nullable($nullable)->change();
            $table->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
        });
    }

    private function changeLetterReferenceDeletion(string $action): void
    {
        foreach (['letters', 'letter_templates'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($action): void {
                $table->dropForeign(['letter_type_id']);
                $table->foreign('letter_type_id')->references('id')->on('letter_types')->onDelete($action);
            });
        }
    }
};

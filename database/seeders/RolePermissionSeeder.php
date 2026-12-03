<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();

        $permissions = [
            'dashboard.view',
            'roles.view',
            'roles.manage',

            'school.profile.view',
            'school.profile.update',

            'students.view',
            'students.create',
            'students.update',
            'students.delete',
            'students.import',

            'coaches.view',
            'coaches.create',
            'coaches.update',
            'coaches.toggle',
            'coaches.delete',

            'activities.view',
            'activities.create',
            'activities.update',
            'activities.delete',
            'activities.publish',
            'activities.cancel',

            'activity_assessments.view',
            'activity_assessments.create',
            'activity_assessments.update',
            'activity_assessments.score',
            'activity_assessments.publish',
            'activity_assessments.delete',

            'attendance.view',
            'attendance.open',
            'attendance.close',
            'attendance.checkin',
            'attendance.manual',
            'attendance.verify',
            'attendance.update',
            'attendances.self',
            'attendance_sessions.view',
            'attendance_sessions.manage',

            'journals.view',
            'journals.create',
            'journals.update',
            'journals.submit',
            'journals.approve',
            'journals.publish',
            'journals.attachments',

            'letters.view',
            'letters.create',
            'letters.update',
            'letters.delete',
            'letters.publish',
            'letters.attachments',
            'letters.templates',
            'letters.settings',
            'document_types.view',
            'document_types.create',
            'document_types.update',
            'letters.dispositions',

            'announcements.view',
            'announcements.create',
            'announcements.update',
            'announcements.publish',
            'announcements.archive',
            'announcements.my',

            'notifications.logs.view',

            'assessments.view',
            'assessments.input',
            'assessments.configure',
            'assessments.finalize',
            'assessments.manage',
            'assessment_factors.view',
            'assessment_factors.manage',
            'assessments.scores.view',
            'assessments.scores.manage',
            'assessments.calculate',
            'assessment_sync.view',
            'assessment_sync.manage',
            'assessment_audit.view',

            'reports.attendance',
            'reports.grades',
            'reports.activities',
            'reports.grades.view',
            'reports.attendance.view',
            'reports.lpj.view',
            'reports.export',
            'report_verifications.view',
            'report_verifications.manage',
            'documents.approve',

            'notifications.telegram',
            'notifications.whatsapp',

            'academic_years.view',
            'academic_years.manage',

            'semesters.view',
            'semesters.manage',

            'gudep.view',
            'gudep.manage',
            'gudep.development.manage',
            'gudep.operations.manage',
            'gudep.finance.view',
            'gudep.finance.manage',
            'gudep.finance.rkag.approve',
            'gudep.finance.lpj.approve',
            'gudep.activity_lpj.approve',
            'gudep.activity_lpj.templates.manage',
            'gudep.finance.close.approve',

            'classrooms.view',
            'classrooms.manage',

            'scout_units.view',
            'scout_units.manage',

            'academic_years.view',
            'academic_years.manage',

            'semesters.view',
            'semesters.manage',

            'gudep.view',
            'gudep.manage',

            'classrooms.view',
            'classrooms.manage',

            'schools.view',
            'schools.create',
            'schools.update',
            'schools.toggle',

            'student_accounts.manage',
            'coach_accounts.manage',
            'user_approvals.manage',
            'attendances.self',

            'school_documents.view',
            'school_documents.manage',

            'attendance_score_settings.view',
            'attendance_score_settings.manage',

            'semester_closures.view',
            'semester_closures.manage',

            'inventory.view',
            'inventory.manage',
            'inventory.stock.manage',
            'inventory.loans.request',
            'inventory.loans.approve',
            'inventory.loans.record_manual',
            'inventory.handover.process',
            'inventory.returns.process',
            'inventory.labels.print',
            'inventory.documents.reprint',
            'inventory.documents.correct',
            'inventory.audit.view',
        ];

        foreach (array_merge($permissions, config('blog.permissions')) as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Global Role Definitions
        |--------------------------------------------------------------------------
        |
        | Assignment user tetap menggunakan school_id.
        |
        */

        setPermissionsTeamId(null);

        $scoutAdmin = Role::firstOrCreate([
            'name' => 'scout_admin',
            'guard_name' => 'web',
            'school_id' => null,
        ]);

        $schoolAdmin = Role::firstOrCreate([
            'name' => 'school_admin',
            'guard_name' => 'web',
            'school_id' => null,
        ]);

        $principal = Role::firstOrCreate([
            'name' => 'principal',
            'guard_name' => 'web',
            'school_id' => null,
        ]);
        if ($principal->wasRecentlyCreated) {
            $principal->syncPermissions([
                'dashboard.view', 'report_verifications.view', 'reports.export',
                'documents.approve', 'announcements.my',
            ]);
        }

        $coach = Role::firstOrCreate([
            'name' => 'coach',
            'guard_name' => 'web',
            'school_id' => null,
        ]);

        $student = Role::firstOrCreate([
            'name' => 'student',
            'guard_name' => 'web',
            'school_id' => null,
        ]);

        if ($scoutAdmin->wasRecentlyCreated) {
            $scoutAdmin->syncPermissions(Permission::all());
        }

        if ($schoolAdmin->wasRecentlyCreated) {
            $schoolAdmin->syncPermissions(Permission::all());
        }

        if ($coach->wasRecentlyCreated) {
            $coach->syncPermissions([
                'dashboard.view',

                'students.view',
                'coaches.view',

                'activities.view',
                'activities.create',
                'activities.update',

                'activity_assessments.view',
                'activity_assessments.score',
                'activity_assessments.create',
                'activity_assessments.update',

                'attendance.view',
                'attendance.open',
                'attendance.close',
                'attendance.manual',
                'attendance.verify',
                'attendance.update',
                'attendance.checkin',
                'attendances.self',
                'attendance_sessions.view',
                'attendance_sessions.manage',

                'journals.view',
                'journals.create',
                'journals.update',
                'journals.submit',
                'journals.publish',
                'journals.attachments',

                'letters.view',
                'letters.create',
                'letters.update',
                'letters.attachments',

                'announcements.view',
                'announcements.create',
                'announcements.update',
                'announcements.my',

                'reports.attendance',
                'reports.grades',
                'reports.activities',
                'reports.grades.view',
                'reports.attendance.view',
                'reports.lpj.view',
                'reports.export',

                'academic_years.view',
                'semesters.view',
                'gudep.view',
                'gudep.development.manage',
                'classrooms.view',
                'scout_units.view',
                'scout_units.manage',

                'assessments.view',
                'assessments.input',
                'assessments.configure',
                'assessments.finalize',
                'assessments.manage',
                'assessment_factors.view',
                'assessment_factors.manage',
                'assessments.calculate',
                'assessment_sync.view',
                'assessment_sync.manage',
                // 'assessment_audit.view',
                'assessments.scores.view',
                'assessments.scores.manage',

                'attendance_score_settings.view',
                'semester_closures.view',
                'report_verifications.view',
            ]);
        }

        // Existing built-in roles may have been customized by a system administrator.
        // Inventory permissions are included in the initial Permission::all() grant
        // when administrator roles are first created; never re-grant them on reseed.

        if ($student->wasRecentlyCreated) {
            $student->syncPermissions([
                'dashboard.view',
                'activities.view',
                'attendance.checkin',
                'announcements.view',
                'assessments.view',
                'attendance_sessions.view',
                'attendances.self',
                'announcements.my',
            ]);
        }

        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();
    }
}

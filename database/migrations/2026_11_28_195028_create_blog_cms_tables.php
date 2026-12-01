<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_settings', function (Blueprint $table): void {
            $table->unsignedBigInteger('scope_key')->primary();
            $table->foreignId('school_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->boolean('enabled')->default(true);
            $table->boolean('show_landing')->default(true);
            $table->string('title');
            $table->string('description', 500)->nullable();
            $table->unsignedTinyInteger('landing_limit')->default(6);
            $table->unsignedTinyInteger('page_size')->default(12);
        });

        Schema::create('blog_terms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('scope_key');
            $table->string('kind', 12);
            $table->string('name', 100);
            $table->string('slug', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['scope_key', 'kind', 'slug']);
        });

        Schema::create('blog_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('scope_key');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('blog_terms')->nullOnDelete();
            $table->string('title', 180);
            $table->string('slug', 180);
            $table->string('excerpt', 500)->nullable();
            $table->longText('content');
            $table->string('image_path')->nullable();
            $table->string('image_alt', 180)->nullable();
            $table->string('image_caption', 300)->nullable();
            $table->json('inline_media')->nullable();
            $table->string('seo_title', 180)->nullable();
            $table->string('seo_description', 320)->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('published_at')->nullable();
            $table->boolean('featured_local')->default(false);
            $table->boolean('featured_global')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['scope_key', 'slug']);
            $table->index(['school_id', 'status', 'published_at']);
        });

        Schema::create('blog_post_tag', function (Blueprint $table): void {
            $table->foreignId('blog_post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blog_term_id')->constrained()->cascadeOnDelete();
            $table->primary(['blog_post_id', 'blog_term_id']);
        });

        Schema::create('blog_publications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blog_post_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('status', 16);
            $table->unsignedInteger('revision');
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('request_note')->nullable();
            $table->text('review_note')->nullable();
            $table->text('end_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->unique(['blog_post_id', 'active_slot']);
            $table->index(['status', 'approved_at']);
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        foreach (config('blog.permissions') as $permission) {
            DB::table('permissions')->insertOrIgnore(['name' => $permission, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
        $ids = DB::table('permissions')->whereIn('name', config('blog.permissions'))->pluck('id');
        foreach (DB::table('roles')->where('name', 'school_admin')->where('guard_name', 'web')->pluck('id') as $role) {
            foreach ($ids as $id) {
                DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', config('blog.permissions'))->delete();
        foreach (['notifications', 'blog_publications', 'blog_post_tag', 'blog_posts', 'blog_terms', 'blog_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

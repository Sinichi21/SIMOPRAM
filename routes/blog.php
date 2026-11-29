<?php

use App\Http\Controllers\BlogController;
use Illuminate\Support\Facades\Route;

Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/kategori/{term}', [BlogController::class, 'index'])->name('blog.category');
Route::get('/blog/tag/{term}', [BlogController::class, 'index'])->name('blog.tag');
Route::get('/blog/media/{post}', [BlogController::class, 'media'])->whereNumber('post')->name('blog.media');
Route::get('/blog/media/{post}/{image}', [BlogController::class, 'inline'])->whereNumber('post')->whereUuid('image')->name('blog.media.inline');
Route::get('/blog/{post}', [BlogController::class, 'show'])->where('post', '(?!kategori$|tag$|media$)[a-z0-9-]+')->name('blog.show');

Route::prefix('/s/blog/{school}')->name('blog.school.')->group(function (): void {
    Route::get('/', [BlogController::class, 'index'])->name('index');
    Route::get('/kategori/{term}', [BlogController::class, 'index'])->name('category');
    Route::get('/tag/{term}', [BlogController::class, 'index'])->name('tag');
    Route::get('/{post}', [BlogController::class, 'schoolShow'])->where('post', '(?!kategori$|tag$|media$)[a-z0-9-]+')->name('show');
});
Route::get('/s/b/{school}/{post?}', [BlogController::class, 'alias'])->name('blog.school.alias');

Route::middleware(['auth', 'school'])->group(function (): void {
    Route::view('/pengelolaan/blog', 'blog.manage', ['global' => false])->middleware('school.required')->name('blog.admin.school');
    Route::view('/admin/blog', 'blog.manage', ['global' => true])->name('blog.admin.global');
    Route::get('/pengelolaan/blog/{post}/preview', [BlogController::class, 'preview'])->whereNumber('post')->name('blog.admin.preview');
    Route::get('/pengelolaan/blog/{post}/gambar', [BlogController::class, 'previewMedia'])->whereNumber('post')->name('blog.admin.media');
    Route::get('/pengelolaan/blog/{post}/gambar/{image}', [BlogController::class, 'previewInline'])->whereNumber('post')->whereUuid('image')->name('blog.admin.inline');
});

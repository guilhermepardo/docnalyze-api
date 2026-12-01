<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CloudinaryWebhookController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\FileShareController;
use App\Http\Controllers\Api\FolderController;
use App\Http\Controllers\Api\PdfViewerProxyController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WordProcessorProxyController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'name' => config('app.name'),
    'status' => 'ok',
]));

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1')->name('register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login');
    // Signs in, or signs up on first use, with a Google Identity Services ID token.
    Route::post('google', [AuthController::class, 'google'])->middleware('throttle:10,1')->name('google');

    // Opened from the verification email; its signature is checked in the controller so failures redirect to the web client.
    Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->whereUuid('id')->middleware('throttle:6,1')->name('verification.verify');
    Route::post('email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:3,1')->name('verification.resend');

    Route::middleware('auth:api')->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::post('refresh', [AuthController::class, 'refresh'])->name('refresh');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    });
});

// Cloudinary upload webhook: authenticated by its signature (see UploadNotificationRequest), not a JWT.
Route::post('upload', CloudinaryWebhookController::class)->name('cloudinary.upload');

Route::prefix('files')->name('files.')->middleware('auth:api')->group(function () {
    Route::post('upload-signature', [FileController::class, 'uploadSignature'])->middleware('throttle:30,1')->name('upload-signature');
    Route::get('shared', [FileShareController::class, 'sharedWithMe'])->name('shared');
    Route::get('recent', [FileController::class, 'recent'])->name('recent');
    // Only the file's owner manages who it is shared with.
    Route::get('{fileId}/shares', [FileShareController::class, 'index'])->whereUuid('fileId')->name('shares.index');
    Route::post('{fileId}/shares', [FileShareController::class, 'store'])->whereUuid('fileId')->middleware('throttle:30,1')->name('shares.store');
    Route::delete('{fileId}/shares/{userId}', [FileShareController::class, 'destroy'])->whereUuid(['fileId', 'userId'])->middleware('throttle:30,1')->name('shares.destroy');
    Route::patch('{fileId}', [FileController::class, 'move'])->whereUuid('fileId')->middleware('throttle:30,1')->name('move');
    Route::delete('{fileId}', [FileController::class, 'destroy'])->whereUuid('fileId')->middleware('throttle:30,1')->name('destroy');
});

// Picking who to share a file with: users already shared with, or one new user by exact email.
Route::prefix('users')->name('users.')->middleware('auth:api')->group(function () {
    Route::get('shared-with', [UserController::class, 'sharedWith'])->name('shared-with');
    // Throttled like other share actions, to limit probing which emails are registered.
    Route::get('lookup', [UserController::class, 'lookup'])->middleware('throttle:30,1')->name('lookup');
});

// Syncfusion PDF Viewer client's serviceUrl; each {action} (Load, RenderPdfPages, ...) is forwarded to the PDF Viewer server.
Route::post('pdfviewer/{action}', PdfViewerProxyController::class)->middleware('auth:api')->where('action', '[A-Za-z]+')->name('pdfviewer');

// Syncfusion Document Editor client's serviceUrl; each allowed {action} (Import, SystemClipboard, RestrictEditing) is forwarded to the Word Processor server.
Route::post('word-processor/{action}', WordProcessorProxyController::class)->middleware('auth:api')->where('action', '[A-Za-z]+')->name('word-processor');

// Folders are stored in the database and mirrored to Cloudinary; {path} is relative to the user's root folder and may contain slashes.
Route::prefix('folders')->name('folders.')->middleware('auth:api')->group(function () {
    Route::get('/', [FolderController::class, 'index'])->name('index');
    Route::get('{path}', [FolderController::class, 'show'])->where('path', '.+')->name('show');
});

Route::prefix('folders')->name('folders.')->middleware(['auth:api', 'throttle:30,1'])->group(function () {
    Route::post('/', [FolderController::class, 'store'])->name('store');
    Route::patch('{path}', [FolderController::class, 'update'])->where('path', '.+')->name('update');
    Route::delete('{path}', [FolderController::class, 'destroy'])->where('path', '.+')->name('destroy');
});

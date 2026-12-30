<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CloudinaryWebhookController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\FileCommentController;
use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\FileShareController;
use App\Http\Controllers\Api\FolderController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PdfViewerProxyController;
use App\Http\Controllers\Api\RagFileController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WordProcessorProxyController;
use App\Http\Middleware\AuthenticateRag;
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

// Called by docnalyze-rag, with the token both services share instead of a JWT.
Route::prefix('rag/files')->name('rag.files.')->middleware(AuthenticateRag::class)->group(function () {
    Route::get('{fileId}/download-url', [RagFileController::class, 'downloadUrl'])->whereUuid('fileId')->name('download-url');
    Route::post('{fileId}/ingestion', [RagFileController::class, 'reportIngestion'])->whereUuid('fileId')->name('ingestion');
});

Route::prefix('files')->name('files.')->middleware('auth:api')->group(function () {
    Route::post('upload-signature', [FileController::class, 'uploadSignature'])->middleware('throttle:30,1')->name('upload-signature');
    Route::get('shared', [FileShareController::class, 'sharedWithMe'])->name('shared');
    Route::get('recent', [FileController::class, 'recent'])->name('recent');
    // Only the file's owner manages who it is shared with.
    Route::get('{fileId}/shares', [FileShareController::class, 'index'])->whereUuid('fileId')->name('shares.index');
    Route::post('{fileId}/shares', [FileShareController::class, 'store'])->whereUuid('fileId')->middleware('throttle:30,1')->name('shares.store');
    Route::delete('{fileId}/shares/{userId}', [FileShareController::class, 'destroy'])->whereUuid(['fileId', 'userId'])->middleware('throttle:30,1')->name('shares.destroy');
    // Comments on a file, some with an annotation showing what they are about, for everyone who can open it.
    // Replies to a comment are loaded on demand: `GET comments?parent_id=`.
    Route::get('{fileId}/comments', [FileCommentController::class, 'index'])->whereUuid('fileId')->name('comments.index');
    Route::post('{fileId}/comments', [FileCommentController::class, 'store'])->whereUuid('fileId')->middleware('throttle:60,1')->name('comments.store');
    Route::patch('{fileId}/comments/{commentId}', [FileCommentController::class, 'update'])->whereUuid(['fileId', 'commentId'])->middleware('throttle:60,1')->name('comments.update');
    Route::delete('{fileId}/comments/{commentId}', [FileCommentController::class, 'destroy'])->whereUuid(['fileId', 'commentId'])->middleware('throttle:60,1')->name('comments.destroy');
    Route::patch('{fileId}', [FileController::class, 'move'])->whereUuid('fileId')->middleware('throttle:30,1')->name('move');
    Route::delete('{fileId}', [FileController::class, 'destroy'])->whereUuid('fileId')->middleware('throttle:30,1')->name('destroy');
});

// Picking who to share a file with: the user's contacts, or anyone else by exact email.
Route::prefix('users')->name('users.')->middleware('auth:api')->group(function () {
    // Throttled to limit probing which emails are registered.
    Route::get('/', [UserController::class, 'search'])->middleware('throttle:60,1')->name('search');
    Route::get('contacts', [UserController::class, 'contacts'])->name('contacts');
});

// What the user is told about files they can open: shared with them, or commented on by others.
Route::prefix('notifications')->name('notifications.')->middleware('auth:api')->group(function () {
    Route::get('/', [NotificationController::class, 'index'])->name('index');
    Route::post('read', [NotificationController::class, 'readAll'])->middleware('throttle:60,1')->name('read-all');
    Route::patch('{notificationId}/read', [NotificationController::class, 'read'])->whereUuid('notificationId')->middleware('throttle:60,1')->name('read');
});

// The user's chats. A conversation is created with its first message.
Route::prefix('conversations')->name('conversations.')->middleware('auth:api')->group(function () {
    Route::get('/', [ConversationController::class, 'index'])->name('index');
    Route::post('/', [ConversationController::class, 'store'])->middleware('throttle:30,1')->name('store');
    Route::get('{conversationId}', [ConversationController::class, 'show'])->whereUuid('conversationId')->name('show');
    Route::post('{conversationId}/messages', [ConversationController::class, 'sendMessage'])->whereUuid('conversationId')->middleware('throttle:30,1')->name('messages.store');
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

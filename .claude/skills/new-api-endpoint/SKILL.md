---
name: new-api-endpoint
description: Use when adding or changing an HTTP endpoint in docnalyze-api (routes/api.php, app/Http/Controllers/Api, app/Http/Requests, or a service in app/Services the endpoint calls), especially any endpoint that takes a file ID, folder path or user ID. Covers the route (auth:api, throttle, UUID constraints), the FormRequest with Doctrine exists/unique rules, a thin controller over a service, FileAccessService and folder scoping against IDOR, the JSON error shape, and the feature test with denied-access cases.
---

# New API endpoint (docnalyze-api)

API-only: every route goes in `routes/api.php` (served under `/api`), and every response is JSON. `bootstrap/app.php` renders all exceptions as JSON. There are no Eloquent API Resources; entities serialize themselves (`JsonSerializable`).

## Checklist

1. **Route**: add it inside the existing prefix group (`auth`, `files`, `folders`) with a `->name()`.
   - Protected routes use `auth:api` (JWT). The only unauthenticated ones are login/register/google, email verification and the Cloudinary webhook, which checks its own signature.
   - Writes and expensive calls get a `throttle` like their neighbours:
     - `throttle:30,1` for file and folder writes (`files.move`, `files.shares.store`, the folder write group);
     - `throttle:10,1` for auth;
     - stricter limits for email sending (`6,1`, `3,1`).
   - UUID segments get `->whereUuid('fileId')` (several: `->whereUuid(['fileId', 'userId'])`). Folder paths use `->where('path', '.+')`.
   - Declare static segments (`files/shared`, `files/recent`) before `{fileId}` routes.
2. **FormRequest** in `app/Http/Requests/<Area>/<Verb><Noun>Request.php` (`php artisan make:request Files/XRequest --no-interaction`):
   - `authorize()` returns `true`. Authorization is done by scoped lookups (step 4), not policies.
   - `rules()` has an `@return array<string, mixed>` docblock and a one-line comment per non-obvious field.
   - `exists`/`unique` rules take the entity class, never a table name: `'exists:'.User::class.',email'` (`ShareFileRequest`), `'unique:'.User::class.',email'` (`RegisterRequest`).
   - Folder paths reuse `'regex:'.CloudinaryService::FOLDER_PATH_PATTERN` plus `max:255` (`CreateFolderRequest`, `MoveFileRequest`).
   - Put typed accessors for parsed input on the request (`RecentFilesRequest::limit()`, `ListFolderRequest::foldersOnly()`).
3. **Controller** in `app/Http/Controllers/Api`:
   - Inject services through constructor promotion (`private readonly FolderService $folders`).
   - Get the user with a private `user(): User` helper (`auth('api')->user()`).
   - Put domain logic in `app/Services/<Area>` and keep the controller to the HTTP mapping. `FolderController` is the model: it calls `FolderService` and maps the service's exceptions in `handleFolderErrors()`.
   - Simple one-entity lookups through `EntityManagerInterface` are acceptable (`FileShareController`).
4. **Authorization (no IDOR)**: every ID or path from the client is resolved *scoped to the authenticated user*:
   - **Viewing a file** (owner or shared): `FileAccessService::findViewableFile($user, $fileId)`. It returns null for non-UUIDs, other users' files and revoked shares. When a file is opened, call `recordAccess($file, $user)`; record any other action with `ActivityService::record()`, before the `flush()` that saves it.
   - **Changing a file** (owner only): `findOneBy(['id' => $fileId, 'user' => $user])`, as in `FileController::findUsersFile()` and `FileShareController::findOwnFile()`.
   - **Folders**: `FolderService::find($user, $path)` / `get()`. Paths are relative to the user's root and are never trusted as full Cloudinary paths.
   - A missing resource and someone else's resource return the **same 404**. Never return a 403 that confirms the ID exists.
5. **Responses and errors**:
   - Success responses wrap the payload in a named key: `['file' => $file]`, `['share' => $share]` with status 201, `['shares' => [...]]`, `['folder' => ..., 'items' => [...]]`. A delete returns 204 (`response()->noContent()`).
   - Errors are `response()->json(['message' => '<Sentence.>'], <status>)`:
     - 404 `'File not found.'` / `'Folder not found.'`;
     - 409 for duplicates or conflicts;
     - 422 for business-rule refusals (e.g. `'You cannot share a file with yourself.'`);
     - 429 for `Cloudinary\Api\Exception\RateLimited`;
     - 502 when an upstream service is down.
   - Validation errors use Laravel's default 422 `{message, errors}` shape.
   - Never serialize passwords, tokens or `secure_url`. Strip owner-only fields for non-owners (`FileController::recent()`).
6. **Feature test** in `tests/Feature/<Feature>Test.php` (`php artisan make:test --phpunit XTest --no-interaction`). Follow `FileShareTest` / `FileMoveTest`:
   - `use RefreshDoctrineSchema;`. In `setUp()`, set the `services.cloudinary.*` config the code needs, so the test doesn't depend on `.env`.
   - Write private `createUser()` / `createFile()` helpers using entity constructors (no factories), and get a token with `auth('api')->login($user)` plus `withToken()`.
   - Use `Http::fake()` for Cloudinary and Syncfusion, plus `Http::assertNothingSent()` on refusals.
   - **Required cases:**
     - `test_<x>_requires_a_token` (`assertUnauthorized()`);
     - the happy path;
     - validation (422);
     - **another user's resource → 404** (`test_user_cannot_move_another_users_file_or_into_another_users_folder`);
     - for viewer-style access, **an unshared or revoked file → 404** (`test_revoked_users_can_no_longer_open_the_file`, `test_another_users_file_is_refused`);
     - a check that nothing was written or sent upstream on refusal.
7. Finish with `vendor/bin/pint --dirty --format agent`, `php artisan test --compact tests/Feature/XTest.php`, and `php artisan route:list --path=api`.

## Example

```php
// routes/api.php, inside Route::prefix('files')->name('files.')->middleware('auth:api')
Route::post('{fileId}/comments', [FileCommentController::class, 'store'])->whereUuid('fileId')->middleware('throttle:30,1')->name('comments.store');
```

```php
public function store(StoreFileCommentRequest $request, string $fileId): JsonResponse
{
    $file = $this->fileAccess->findViewableFile($this->user(), $fileId);

    if ($file === null) {
        return response()->json(['message' => 'File not found.'], 404);
    }

    return response()->json(['comment' => $this->comments->add($file, $this->user(), $request->string('body')->toString())], 201);
}
```

```php
public function test_a_file_that_is_not_shared_with_the_user_is_not_found(): void
{
    $owner = $this->createUser('jane@example.com');
    $file = $this->createFile($owner);

    $this->withToken(auth('api')->login($this->createUser('bob@example.com')))
        ->postJson("/api/files/{$file->getId()}/comments", ['body' => 'Hi'])
        ->assertNotFound();
}
```

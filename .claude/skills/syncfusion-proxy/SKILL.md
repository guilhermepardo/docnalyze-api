---
name: syncfusion-proxy
description: Use when touching the Syncfusion proxies or servers in docnalyze-api: SyncfusionProxyController, PdfViewerProxyController, WordProcessorProxyController, any new Syncfusion proxy (e.g. bringing a SpreadsheetProxyController back), PdfViewerDocuments, the /api/pdfviewer or /api/word-processor routes, docker/pdfviewer-server, the pdfviewer/word-processor services in docker-compose.yml, config/services.php pdfviewer/word_processor, or env vars such as PDFVIEWER_*, WORD_PROCESSOR_URL and SYNCFUSION_LICENSE_KEY. Covers action allowlists, never forwarding client-supplied document paths or URLs (SSRF), size limits, allowed hosts, keeping the servers private, and the required feature test per proxy.
---

# Syncfusion proxies (docnalyze-api)

The Syncfusion servers have **no authentication** and will read any URL or path they are given. The browser only ever talks to the API's `auth:api` proxies:

- `POST /api/pdfviewer/{action}` → `PdfViewerProxyController` → `pdfviewer`, built from `docker/pdfviewer-server`;
- `POST /api/word-processor/{action}` → `WordProcessorProxyController` → `syncfusion/word-processor-server`.

Both extend `app/Http/Controllers/Api/SyncfusionProxyController.php`. The spreadsheet proxy and its server were removed (commit `7dda6c8`), so today there is no `SpreadsheetProxyController`, route or compose service.

Background: findings 1, 2 and 5 of `../upload-security-review.md` (SSRF via `Load`, servers listening on 0.0.0.0, no allowlist or size limit). The rules below are how the current code addresses them. Don't regress any of them.

## Checklist

1. **Allowlist actions per proxy.** Override `allowedActions()` with a `private const array ALLOWED_ACTIONS` and a docblock saying what was left out and why. The base `allowedActions()` returns `null` ("forward everything"), so a new proxy must never keep that default. Unknown actions get a 404 before anything is sent. Current lists:
   - PDF: `Load`, `Unload`, `RenderPdfPages`, `RenderPdfTexts`, `RenderThumbnailImages`, `RenderAnnotationComments`, `RenderTaggedContent`, `Bookmarks`, `ValidatePassword`, `Download`, `Print`, `PrintImages`. Annotation and form-field import/export are excluded because they read and write server paths.
   - Word: `Import`, `SystemClipboard`, `RestrictEditing`. `ImportFileURL`, `LoadDocument` and `Save` are excluded because they read URLs or server paths or write files.
   - Spreadsheet, if it is reintroduced: only what the UI uses (`open`, `save`).

   Before adding an action, check whether it takes a path, URL or file name. If it does, it is not allowed.
2. **Never forward a client-supplied document path or URL.** The client sends a **file ID**. The proxy resolves it with `FileAccessService::findViewableFile($user, $id)` (404 otherwise), then either:
   - **PDF**: replaces `document` with `CloudinaryService::signedFileUrl()` (TTL `FileAccessService::SIGNED_URL_TTL_SECONDS`) and sets `isFileName`. See `PdfViewerProxyController::forwardDocumentOpening()`. `document` on any other action is a 400. Keys that differ only in case from `document`/`hashId`/`password` are refused (`CHECKED_KEYS`). The body is decoded and re-encoded, so what is forwarded is exactly what was checked.
   - **Word**: downloads the file server-side and uploads its bytes (`SyncfusionProxyController::forwardUsersFile()`, with an extension allowlist `FILE_EXTENSIONS`).

   Call `recordAccess()` only after success.
3. **The PDF `hashId` belongs to the proxy.** `PdfViewerDocuments` generates it (random, ignoring the client's) and maps `hashId → {fileId, userId}`. Every non-Load action re-checks that mapping and that the user can still open the file, so revoking a share takes effect. `Unload` is answered locally and never forwarded. Password-opened documents get a per-user hashId.
4. **Size limits are explicit, not left to PHP ini defaults.**
   - Uploads are capped at `CloudinaryService::MAX_FILE_BYTES` (20 MB, enforced in the webhook).
   - The PDF server refuses downloads over `PDFVIEWER_DOCUMENT_MAX_SIZE_MB` and anything that isn't a PDF (`docker/pdfviewer-server/DocumentSource.cs`).
   - Containers get a `mem_limit`, and the proxy timeout is `TIMEOUT_SECONDS = 60`.
   - The Word proxy's multipart `Import` (a file from the user's computer) has **no explicit cap** yet. Any new path that forwards uploaded bytes must validate the size before forwarding.
5. **`PDFVIEWER_DOCUMENT_ALLOWED_HOSTS` must match where signed URLs point.** Today `privateDownloadUrl` points at `api.cloudinary.com`, which is the default in `.env.example`, `docker-compose.yml` and `ServerSettings.cs`. If you change how `signedFileUrl()` builds URLs (CDN, custom domain, `res.cloudinary.com`), update the allowed hosts in all three. Never add internal hosts, `localhost` or wildcards. Keep `DocumentSource` refusing local paths and base64 (`isFileName` must be true).
6. **The servers are never exposed directly.**
   - In `docker-compose.yml`, every `ports:` entry is bound to `127.0.0.1:` (the API on the host reaches them via `PDFVIEWER_URL`/`WORD_PROCESSOR_URL` on localhost).
   - In AWS they live on private subnets only, reachable from the API's security group and never from a public load balancer.
   - Never add a public port, a CORS header or an auth bypass on the server side.
7. **Config**: base URLs live in `config/services.php` (`services.pdfviewer.url`, `services.word_processor.url`), read through `serviceKey()`. `document_sliding_expiration_minutes` must equal the server's `DOCUMENT_SLIDING_EXPIRATION_TIME`; compose passes both from `PDFVIEWER_DOCUMENT_SLIDING_EXPIRATION_TIME`. Document new variables in `.env.example`.
8. **Routes** stay `->middleware('auth:api')->where('action', '[A-Za-z]+')`. These two routes have no `throttle` yet (review finding 5). If you add one, size it for the bursts of `RenderPdfPages`/`RenderThumbnailImages` a single document produces.
9. **Every proxy has a feature test, and it is updated when the proxy changes.**
   - Existing tests: `tests/Feature/PdfViewerProxyTest.php` and `tests/Feature/WordProcessorProxyTest.php`. Each test uses `Http::fake()` and `Http::assertSent()`/`assertNothingSent()`.
   - Required cases:
     - `requires_a_token`;
     - `actions_the_*_does_not_need_are_refused`;
     - `another_users_file_is_refused`;
     - a file ID that isn't the user's (non-UUID, unknown);
     - a revoked share;
     - multipart refused or handled;
     - `bad_gateway_when_the_service_is_down`.
   - **There is no `SpreadsheetProxyTest`.** Any change that brings back or touches a spreadsheet proxy must add one with these same cases in the same change.
   - Server-side C# changes in `docker/pdfviewer-server` need a manual check: `docker compose up -d --build pdfviewer`, then load a file through the app.

## Adding a proxy (shape)

```php
class SpreadsheetProxyController extends SyncfusionProxyController
{
    /** Open and save only; other actions read or write server paths. */
    private const array ALLOWED_ACTIONS = ['open', 'save'];

    private const array FILE_EXTENSIONS = ['xls', 'xlsx'];

    protected function serviceKey(): string { return 'spreadsheet'; }
    protected function actionPath(): string { return 'api/spreadsheet'; }
    protected function serviceName(): string { return 'spreadsheet'; }
    protected function allowedActions(): array { return self::ALLOWED_ACTIONS; }

    protected function forward(Request $request, string $action, string $url): UpstreamResponse
    {
        return $action === 'open'
            ? $this->forwardUsersFile($request, $url, 'file', self::FILE_EXTENSIONS)
            : parent::forward($request, $action, $url);
    }
}
```

This also needs:
- a `127.0.0.1:`-bound, pinned-image compose service with a `mem_limit`;
- a `services.spreadsheet.url` entry and an `.env.example` line;
- `CloudinaryService::ALLOWED_FORMATS` updated;
- the `SpreadsheetProxyTest` described in step 9.

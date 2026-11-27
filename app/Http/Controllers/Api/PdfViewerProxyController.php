<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\User;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Files\FileAccessService;
use App\Services\PdfViewer\PdfViewerDocuments;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response as UpstreamResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * Forwards the Syncfusion PDF Viewer's requests (Load, RenderPdfPages, Unload, ...) to the PDF Viewer
 * server. The client points its `serviceUrl` at `/api/pdfviewer` and sends the JWT through
 * `ajaxRequestSettings.ajaxHeaders`.
 *
 * The server downloads whatever URL or path it gets as `document`, so the client never sends one: it loads
 * the file's ID, and the proxy replaces that ID with a short-lived signed URL to the file once it has
 * checked the user can open it. Any other `document` is refused, so the server only fetches the app's files.
 *
 * Every other request names the loaded document by its `hashId`, which the proxy makes on Load (random, whatever
 * the client sent). A file has one hashId at a time, shared by everyone viewing it, so the server caches one
 * copy of it ({@see PdfViewerDocuments}); a document opened with a password has one per user instead. Any user
 * who can open the file may use its hashId; a hashId that is unknown, expired, or another user's own document
 * is refused, and so is one for a file the user can no longer open (a share was revoked). Others may still be
 * viewing that document, so it is left on the server, as it is on Unload: it expires when nobody uses it.
 */
class PdfViewerProxyController extends SyncfusionProxyController
{
    /**
     * Actions the viewer uses to show, print and download a document. Annotation and form field
     * import and export are left out: the server reads and writes files at paths given in those requests.
     */
    private const array ALLOWED_ACTIONS = [
        'Load',
        'Unload',
        'RenderPdfPages',
        'RenderPdfTexts',
        'RenderThumbnailImages',
        'RenderAnnotationComments',
        'RenderTaggedContent',
        'Bookmarks',
        'ValidatePassword',
        'Download',
        'Print',
        'PrintImages',
    ];

    /**
     * Actions that open a document from a file ID in `document`. Load caches it on the server under the
     * hashId the proxy makes; ValidatePassword (the page organizer's import) only opens it and caches nothing.
     */
    private const array DOCUMENT_OPENING_ACTIONS = ['Load', 'ValidatePassword'];

    /** Keys the proxy checks or sets; the same names in another case are refused, so none slips past. */
    private const array CHECKED_KEYS = ['document', 'hashId', 'password'];

    public function __construct(
        private readonly FileAccessService $fileAccess,
        private readonly CloudinaryService $cloudinary,
        private readonly PdfViewerDocuments $documents,
    ) {}

    protected function serviceKey(): string
    {
        return 'pdfviewer';
    }

    protected function actionPath(): string
    {
        return 'api/PdfViewer';
    }

    protected function serviceName(): string
    {
        return 'PDF viewer';
    }

    protected function allowedActions(): array
    {
        return self::ALLOWED_ACTIONS;
    }

    protected function acceptsMultipart(): bool
    {
        return false;
    }

    /**
     * Check the request is the user's, forward it, and keep the hashId's entry in step with the server.
     *
     * The body is always decoded and encoded again, so what is forwarded is exactly what was checked
     * (no duplicate keys, nothing PHP could not parse); objects are kept as objects, so `{}` stays `{}`.
     */
    protected function forward(Request $request, string $action, string $url): UpstreamResponse
    {
        if ($this->isMultipart($request)) {
            abort(response(['message' => 'File uploads are not accepted.'], 415));
        }

        $body = $this->decodedBody($request);

        /** @var User $user */
        $user = auth('api')->user();

        if (in_array($action, self::DOCUMENT_OPENING_ACTIONS, true)) {
            return $this->forwardDocumentOpening($request, $action, $url, $body, $user);
        }

        if (property_exists($body, 'document')) {
            abort(response(['message' => 'Only Load takes a document; name the loaded document by its hashId.'], 400));
        }

        $hashId = $body->hashId ?? null;
        $entry = is_string($hashId) && $hashId !== '' ? $this->documents->find($hashId) : null;

        if ($entry === null || ($entry['userId'] !== null && $entry['userId'] !== $user->getId())) {
            abort(response(['message' => 'Document not found.'], 404));
        }

        if ($this->fileAccess->findViewableFile($user, $entry['fileId']) === null) {
            abort(response(['message' => 'File not found.'], 404));
        }

        if ($action === 'Unload') {
            return $this->unloadedResponse();
        }

        $upstream = $this->send($url, $body, $request);

        if ($upstream->successful()) {
            $this->documents->remember($hashId, $entry['fileId'], $entry['userId']);
        }

        return $upstream;
    }

    /**
     * Unload is answered here, as the server would, and never forwarded: the document is shared, and the
     * server's own count of its viewers (`documentLiveCount`) is lowered by any Unload, so one viewer sending
     * a few would clear it for the rest. Nobody needs it cleared at once either: it expires from the server's
     * cache when no request has used it for the sliding expiration, as do the documents of closed tabs.
     */
    private function unloadedResponse(): UpstreamResponse
    {
        return new UpstreamResponse(new Psr7Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'Document cache is cleared'));
    }

    /**
     * Load and ValidatePassword: swap the file ID in `document` for a signed URL to the file. Load caches the
     * document under the file's hashId (the user's own one when a password is given), remembered once the
     * server has cached it, and counts as an access.
     */
    private function forwardDocumentOpening(Request $request, string $action, string $url, stdClass $body, User $user): UpstreamResponse
    {
        $file = is_string($body->document ?? null) ? $this->fileAccess->findViewableFile($user, $body->document) : null;

        if ($file === null) {
            abort(response(['message' => 'File not found.'], 404));
        }

        $expiresAt = new DateTimeImmutable('+'.FileAccessService::SIGNED_URL_TTL_SECONDS.' seconds');
        $body->document = $this->cloudinary->signedFileUrl($file, $expiresAt);
        $body->isFileName = 'true';
        unset($body->hashId);

        if ($action !== 'Load') {
            return $this->send($url, $body, $request);
        }

        $ownerId = $this->opensWithPassword($body) ? $user->getId() : null;
        $hashId = $this->documents->hashIdFor($file->getId(), $ownerId);
        $body->hashId = $hashId;
        $upstream = $this->send($url, $body, $request);

        if ($upstream->successful()) {
            $this->rememberLoadedDocument($upstream, $hashId, $file, $ownerId);
            $this->fileAccess->recordAccess($file, $user, $request);
        }

        return $upstream;
    }

    /**
     * Whether the Load gives a password. The server caches a document opened with a password together with
     * it and never asks for it again (ValidatePassword only checks a password, caching nothing), so such a
     * document is the user's own. Without a password the server caches only a document that needs none.
     */
    private function opensWithPassword(stdClass $body): bool
    {
        $password = $body->password ?? null;

        return $password !== null && $password !== '';
    }

    /**
     * The viewer takes the hashId of later requests from the Load response, so it must be the one the proxy
     * made. A loaded document (one with a page count) under any other ID is refused. Other answers, such as
     * a request for the password, cache nothing and are passed on.
     */
    private function rememberLoadedDocument(UpstreamResponse $upstream, string $hashId, File $file, ?string $ownerId): void
    {
        $result = json_decode($upstream->body(), true);

        if (! is_array($result) || ! array_key_exists('pageCount', $result)) {
            return;
        }

        if (($result['hashId'] ?? null) !== $hashId) {
            report(new \UnexpectedValueException('The PDF viewer server cached a document under another hashId than the one it was given.'));
            abort(response(['message' => "The {$this->serviceName()} service is unavailable."], 502));
        }

        $this->documents->remember($hashId, $file->getId(), $ownerId);
    }

    private function decodedBody(Request $request): stdClass
    {
        $body = json_decode($request->getContent());

        if (! $body instanceof stdClass) {
            abort(response(['message' => 'The request body must be a JSON object.'], 400));
        }

        foreach (array_keys(get_object_vars($body)) as $key) {
            foreach (self::CHECKED_KEYS as $checkedKey) {
                if ($key !== $checkedKey && strcasecmp($key, $checkedKey) === 0) {
                    abort(response(['message' => 'File not found.'], 404));
                }
            }
        }

        return $body;
    }

    private function send(string $url, stdClass $body, Request $request): UpstreamResponse
    {
        return $this->client()
            ->withBody(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $request->header('Content-Type', 'application/json'))
            ->post($url);
    }
}

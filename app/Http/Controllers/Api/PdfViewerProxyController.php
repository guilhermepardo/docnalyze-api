<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Files\FileAccessService;
use DateTimeImmutable;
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

    public function __construct(
        private readonly FileAccessService $fileAccess,
        private readonly CloudinaryService $cloudinary,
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
     * Swap the file ID in `document` for a signed URL to the file. Loading a file counts as an access to it.
     *
     * The body is always decoded and encoded again, so what is forwarded is exactly what was checked
     * (no duplicate keys, nothing PHP could not parse); objects are kept as objects, so `{}` stays `{}`.
     */
    protected function forwardedBody(Request $request, string $action): string
    {
        $body = json_decode($request->getContent());

        if (! $body instanceof stdClass) {
            abort(response(['message' => 'The request body must be a JSON object.'], 400));
        }

        foreach (array_keys(get_object_vars($body)) as $key) {
            if ($key !== 'document' && strcasecmp($key, 'document') === 0) {
                abort(response(['message' => 'File not found.'], 404));
            }
        }

        if (property_exists($body, 'document')) {
            /** @var User $user */
            $user = auth('api')->user();
            $file = is_string($body->document) ? $this->fileAccess->findViewableFile($user, $body->document) : null;

            if ($file === null) {
                abort(response(['message' => 'File not found.'], 404));
            }

            $expiresAt = new DateTimeImmutable('+'.FileAccessService::SIGNED_URL_TTL_SECONDS.' seconds');
            $body->document = $this->cloudinary->signedFileUrl($file, $expiresAt);
            $body->isFileName = 'true';

            if ($action === 'Load') {
                $this->fileAccess->recordAccess($file, $user, $request);
            }
        }

        return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

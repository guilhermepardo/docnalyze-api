<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Cloudinary\FileDownloadException;
use App\Services\Files\FileAccessService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as UpstreamResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Forwards a Syncfusion client component's requests to its Syncfusion server (docker compose service),
 * so only authenticated users can reach it. Each `{action}` is appended to the server's action path.
 */
abstract class SyncfusionProxyController extends Controller
{
    /** Rendering or converting large documents can be slow. */
    private const int TIMEOUT_SECONDS = 60;

    /** Key under `services` in config/services.php holding the server's base URL, e.g. `pdfviewer`. */
    abstract protected function serviceKey(): string;

    /** Path on the server that each action is appended to, e.g. `api/PdfViewer`. */
    abstract protected function actionPath(): string;

    /** Human-readable service name used in error messages, e.g. `PDF viewer`. */
    abstract protected function serviceName(): string;

    /**
     * Actions the server may be asked for; null forwards every action.
     *
     * @return ?list<string>
     */
    protected function allowedActions(): ?array
    {
        return null;
    }

    /** Whether file uploads (multipart requests) are forwarded; they skip {@see forwardedBody()}. */
    protected function acceptsMultipart(): bool
    {
        return true;
    }

    /**
     * The body to forward for a non-multipart request. May abort the request instead.
     */
    protected function forwardedBody(Request $request, string $action): string
    {
        return $request->getContent();
    }

    public function __invoke(Request $request, string $action): Response
    {
        $allowedActions = $this->allowedActions();

        if ($allowedActions !== null && ! in_array($action, $allowedActions, true)) {
            return response(['message' => 'Not found.'], 404);
        }

        $url = rtrim((string) config("services.{$this->serviceKey()}.url"), '/').'/'.$this->actionPath().'/'.$action;

        try {
            $upstream = $this->forward($request, $action, $url);
        } catch (ConnectionException) {
            return response(['message' => "The {$this->serviceName()} service is unavailable."], 502);
        }

        $response = response($upstream->body(), $upstream->status())
            ->header('Content-Type', $upstream->header('Content-Type') ?: 'application/json');

        // File exports (e.g. spreadsheet save) are downloads; keep their file name.
        if ($upstream->header('Content-Disposition') !== '') {
            $response->header('Content-Disposition', $upstream->header('Content-Disposition'));
        }

        return $response;
    }

    /**
     * Send the request on to the server. Non-multipart bodies go through {@see forwardedBody()}.
     * May abort the request instead.
     */
    protected function forward(Request $request, string $action, string $url): UpstreamResponse
    {
        $isMultipart = $this->isMultipart($request);

        if ($isMultipart && ! $this->acceptsMultipart()) {
            abort(response(['message' => 'File uploads are not accepted.'], 415));
        }

        if (! $isMultipart) {
            return $this->client()
                ->withBody($this->forwardedBody($request, $action), $request->header('Content-Type', 'application/json'))
                ->post($url);
        }

        return $this->forwardMultipart($request, $url);
    }

    protected function client(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT_SECONDS);
    }

    protected function isMultipart(Request $request): bool
    {
        return $request->allFiles() !== []
            || str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data');
    }

    /**
     * PHP parses multipart bodies into fields and files and leaves no raw body to forward,
     * so file uploads (Word import, spreadsheet open) are rebuilt as multipart requests.
     */
    protected function forwardMultipart(Request $request, string $url): UpstreamResponse
    {
        $client = $this->client()->asMultipart();

        foreach ($request->allFiles() as $field => $files) {
            /** @var UploadedFile $file */
            foreach (Arr::wrap($files) as $file) {
                $client = $client->attach($field, $file->getContent(), $file->getClientOriginalName());
            }
        }

        // ConvertEmptyStringsToNull turns empty fields into null, which multipart cannot encode.
        $fields = array_map(fn (mixed $value): string => (string) $value, $request->post());

        return $client->post($url, $fields);
    }

    /**
     * Send one of the app's files to the server as an upload in `$field`, named after the file so the server
     * picks the right parser. The file is looked up by the `fileId` in the JSON body and must be the user's
     * own or shared with them (404 otherwise) and have one of `$extensions` (422 otherwise). The file is
     * fetched from Cloudinary here, so the browser never gets a link to it, and the access is recorded.
     *
     * @param  list<string>  $extensions
     */
    protected function forwardUsersFile(Request $request, string $url, string $field, array $extensions): UpstreamResponse
    {
        if ($this->isMultipart($request) || ! $request->isJson()) {
            abort(response(['message' => 'Send the file ID as JSON.'], 415));
        }

        $fileId = $request->json('fileId');

        /** @var User $user */
        $user = auth('api')->user();
        $fileAccess = app(FileAccessService::class);
        $file = is_string($fileId) ? $fileAccess->findViewableFile($user, $fileId) : null;

        if ($file === null) {
            abort(response(['message' => 'File not found.'], 404));
        }

        if (! in_array($file->getExtension(), $extensions, true)) {
            abort(response(['message' => "This file cannot be opened in the {$this->serviceName()}."], 422));
        }

        try {
            $contents = app(CloudinaryService::class)->downloadFile($file);
        } catch (FileDownloadException $e) {
            report($e);
            abort(response(['message' => 'The file could not be fetched from storage.'], 502));
        }

        $fileAccess->recordAccess($file, $user, $request);

        return $this->client()
            ->attach($field, $contents, $file->getFilenameWithExtension())
            ->post($url);
    }
}

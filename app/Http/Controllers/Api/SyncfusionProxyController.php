<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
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

    public function __invoke(Request $request, string $action): Response
    {
        $url = rtrim((string) config("services.{$this->serviceKey()}.url"), '/').'/'.$this->actionPath().'/'.$action;

        try {
            $upstream = $this->forward($request, $url);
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
     * PHP parses multipart bodies into fields and files and leaves no raw body to forward,
     * so file uploads (Word import, spreadsheet open) are rebuilt as multipart requests.
     */
    private function forward(Request $request, string $url): UpstreamResponse
    {
        $client = Http::timeout(self::TIMEOUT_SECONDS);

        $isMultipart = $request->allFiles() !== []
            || str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data');

        if (! $isMultipart) {
            return $client
                ->withBody($request->getContent(), $request->header('Content-Type', 'application/json'))
                ->post($url);
        }

        $client = $client->asMultipart();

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
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;

/**
 * Forwards the Syncfusion PDF Viewer's requests (Load, RenderPdfPages, Unload, ...) to the PDF Viewer
 * server, so only authenticated users can reach it. The client points its `serviceUrl` at
 * `/api/pdfviewer` and sends the JWT through `ajaxRequestSettings.ajaxHeaders`.
 */
class PdfViewerProxyController extends Controller
{
    /** Rendering large documents can be slow. */
    private const int TIMEOUT_SECONDS = 60;

    public function __invoke(Request $request, string $action): Response
    {
        $url = rtrim((string) config('services.pdfviewer.url'), '/').'/api/PdfViewer/'.$action;

        try {
            $upstream = Http::timeout(self::TIMEOUT_SECONDS)
                ->withBody($request->getContent(), $request->header('Content-Type', 'application/json'))
                ->post($url);
        } catch (ConnectionException) {
            return response(['message' => 'The PDF viewer service is unavailable.'], 502);
        }

        return response($upstream->body(), $upstream->status())
            ->header('Content-Type', $upstream->header('Content-Type') ?: 'application/json');
    }
}

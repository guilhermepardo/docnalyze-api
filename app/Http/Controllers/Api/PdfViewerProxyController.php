<?php

namespace App\Http\Controllers\Api;

/**
 * Forwards the Syncfusion PDF Viewer's requests (Load, RenderPdfPages, Unload, ...) to the PDF Viewer
 * server. The client points its `serviceUrl` at `/api/pdfviewer` and sends the JWT through
 * `ajaxRequestSettings.ajaxHeaders`.
 */
class PdfViewerProxyController extends SyncfusionProxyController
{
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
}

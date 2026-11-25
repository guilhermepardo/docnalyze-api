<?php

namespace App\Http\Controllers\Api;

/**
 * Forwards the Syncfusion Spreadsheet's requests (open, save) to the Spreadsheet server. The client sets
 * `openUrl` to `/api/spreadsheet/open` and `saveUrl` to `/api/spreadsheet/save`, sending the JWT with each request.
 */
class SpreadsheetProxyController extends SyncfusionProxyController
{
    protected function serviceKey(): string
    {
        return 'spreadsheet';
    }

    protected function actionPath(): string
    {
        return 'api/spreadsheet';
    }

    protected function serviceName(): string
    {
        return 'spreadsheet';
    }
}

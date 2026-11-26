<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Client\Response as UpstreamResponse;
use Illuminate\Http\Request;

/**
 * Forwards the Syncfusion Spreadsheet's requests (open, save) to the Spreadsheet server, sending the JWT with each request.
 *
 * To open one of the app's files, the client posts `{"fileId": "..."}` as JSON to `open`: the proxy checks the
 * user can open the file, fetches it from Cloudinary and uploads it to the server, so the browser never gets a
 * link to it. A multipart `open` (the File menu's Open, for a file on the user's computer) is forwarded as is.
 *
 * `save` converts the workbook JSON the client sends into a file and returns it as a download; only the
 * fields that conversion needs are forwarded, and the file name must be a plain name.
 */
class SpreadsheetProxyController extends SyncfusionProxyController
{
    private const array ALLOWED_ACTIONS = ['open', 'save'];

    /** Formats the server opens that users can upload. */
    private const array FILE_EXTENSIONS = ['xls', 'xlsx'];

    /** Formats the client offers in Save As. */
    private const array SAVE_TYPES = ['Xlsx', 'Xls', 'Csv', 'Pdf'];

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

    protected function allowedActions(): array
    {
        return self::ALLOWED_ACTIONS;
    }

    protected function forward(Request $request, string $action, string $url): UpstreamResponse
    {
        if ($action === 'save') {
            return $this->client()->asForm()->post($url, $this->saveFields($request));
        }

        if (! $this->isMultipart($request)) {
            return $this->forwardUsersFile($request, $url, 'file', self::FILE_EXTENSIONS);
        }

        return parent::forward($request, $action, $url);
    }

    /**
     * The save form, limited to the fields the conversion reads. Uploads and any other field are dropped.
     *
     * @return array{JSONData: string, fileName: string, saveType: string, pdfLayoutSettings?: string}
     */
    private function saveFields(Request $request): array
    {
        $jsonData = $request->post('JSONData');
        $fileName = $request->post('fileName');
        $saveType = $request->post('saveType');
        $pdfLayoutSettings = $request->post('pdfLayoutSettings');

        $isPlainName = is_string($fileName)
            && $fileName !== ''
            && mb_strlen($fileName) <= 255
            && preg_match('#[/\\\\:\x00-\x1f]#', $fileName) !== 1
            && ! str_contains($fileName, '..');

        if (! is_string($jsonData) || ! $isPlainName || ! in_array($saveType, self::SAVE_TYPES, true)
            || ($pdfLayoutSettings !== null && ! is_string($pdfLayoutSettings))) {
            abort(response(['message' => 'The save request is invalid.'], 422));
        }

        return array_filter([
            'JSONData' => $jsonData,
            'fileName' => $fileName,
            'saveType' => $saveType,
            'pdfLayoutSettings' => $pdfLayoutSettings,
        ], fn (?string $value): bool => $value !== null);
    }
}

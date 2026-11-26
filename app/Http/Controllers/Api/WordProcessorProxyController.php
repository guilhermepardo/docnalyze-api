<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Client\Response as UpstreamResponse;
use Illuminate\Http\Request;

/**
 * Forwards the Syncfusion Document Editor's requests to the Word Processor server. The client points its
 * `serviceUrl` at `/api/word-processor/` and sends the JWT through the component's `headers` property.
 *
 * To open one of the app's files, the client posts `{"fileId": "..."}` as JSON to `Import`: the proxy checks
 * the user can open the file, fetches it from Cloudinary and uploads it to the server, so the browser never
 * gets a link to it. A multipart `Import` (the toolbar's Open, for a file on the user's computer) is forwarded as is.
 */
class WordProcessorProxyController extends SyncfusionProxyController
{
    /**
     * Actions the editor uses to open a document, paste with formatting and restrict editing. Left out: the
     * server's `ImportFileURL` and `LoadDocument` (they read arbitrary URLs and server paths), `Save` (it writes
     * to a server path) and the export and spell-check actions, which the app does not use (it saves documents
     * as .docx in the browser).
     */
    private const array ALLOWED_ACTIONS = ['Import', 'SystemClipboard', 'RestrictEditing'];

    /** Formats the server imports that users can upload. */
    private const array FILE_EXTENSIONS = ['doc', 'docx'];

    protected function serviceKey(): string
    {
        return 'word_processor';
    }

    protected function actionPath(): string
    {
        return 'api/documenteditor';
    }

    protected function serviceName(): string
    {
        return 'word processor';
    }

    protected function allowedActions(): array
    {
        return self::ALLOWED_ACTIONS;
    }

    protected function forward(Request $request, string $action, string $url): UpstreamResponse
    {
        if ($action === 'Import' && ! $this->isMultipart($request)) {
            return $this->forwardUsersFile($request, $url, 'files', self::FILE_EXTENSIONS);
        }

        return parent::forward($request, $action, $url);
    }
}

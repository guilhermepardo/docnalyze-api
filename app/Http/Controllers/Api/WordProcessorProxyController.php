<?php

namespace App\Http\Controllers\Api;

/**
 * Forwards the Syncfusion Document Editor's requests (Import, SystemClipboard, SpellCheck, ...) to the
 * Word Processor server. The client points its `serviceUrl` at `/api/word-processor/` and sends the JWT
 * through the component's `headers` property.
 */
class WordProcessorProxyController extends SyncfusionProxyController
{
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
}

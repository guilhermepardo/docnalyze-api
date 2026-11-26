namespace PdfViewerServer;

/// <summary>
/// Downloads the document a Load or ValidatePassword request names. The proxy always sends a signed URL
/// (`document` + `isFileName: true`); local paths and inline base64 documents are refused, and only the
/// allowed hosts are fetched, so the server cannot be pointed at the file system or the internal network.
/// </summary>
public sealed class DocumentSource(IHttpClientFactory httpClientFactory, ServerSettings settings, ILogger<DocumentSource> logger)
{
    public const string HttpClientName = "documents";

    private static readonly byte[] PdfSignature = "%PDF-"u8.ToArray();

    /// <summary>The PDF signature may follow some junk bytes; PDF readers look for it in the first 1 KB.</summary>
    private const int SignatureSearchBytes = 1024;

    /// <summary>The downloaded document, or null with the reason it was refused.</summary>
    public async Task<(MemoryStream? Document, string? Error)> FetchAsync(IReadOnlyDictionary<string, string?> request, CancellationToken cancellationToken)
    {
        if (!request.TryGetValue("document", out string? document) || string.IsNullOrEmpty(document))
        {
            return (null, "No document was given.");
        }

        if (!request.TryGetValue("isFileName", out string? isFileName) || !bool.TryParse(isFileName, out bool isUrl) || !isUrl)
        {
            return (null, "Only documents given by URL are accepted.");
        }

        if (!Uri.TryCreate(document, UriKind.Absolute, out Uri? url)
            || (url.Scheme != Uri.UriSchemeHttps && url.Scheme != Uri.UriSchemeHttp)
            || !settings.AllowedDocumentHosts.Contains(url.Host))
        {
            return (null, "The document URL is not allowed.");
        }

        HttpClient client = httpClientFactory.CreateClient(HttpClientName);

        try
        {
            using HttpResponseMessage response = await client.GetAsync(url, HttpCompletionOption.ResponseHeadersRead, cancellationToken);

            if (!response.IsSuccessStatusCode)
            {
                logger.LogWarning("Document download from {Host} failed with HTTP {Status}.", url.Host, (int)response.StatusCode);

                return (null, "The document could not be downloaded.");
            }

            if (response.Content.Headers.ContentLength > settings.MaxDocumentBytes)
            {
                return (null, "The document is too large.");
            }

            await using Stream body = await response.Content.ReadAsStreamAsync(cancellationToken);
            var buffer = new MemoryStream();
            byte[] chunk = new byte[81920];
            int read;

            while ((read = await body.ReadAsync(chunk, cancellationToken)) > 0)
            {
                if (buffer.Length + read > settings.MaxDocumentBytes)
                {
                    return (null, "The document is too large.");
                }

                buffer.Write(chunk, 0, read);
            }

            if (!IsPdf(buffer))
            {
                return (null, "The document is not a PDF.");
            }

            buffer.Position = 0;

            return (buffer, null);
        }
        catch (Exception exception) when (exception is HttpRequestException or TaskCanceledException)
        {
            logger.LogWarning(exception, "Document download from {Host} failed.", url.Host);

            return (null, "The document could not be downloaded.");
        }
    }

    private static bool IsPdf(MemoryStream document)
    {
        ReadOnlySpan<byte> head = document.GetBuffer().AsSpan(0, (int)Math.Min(document.Length, SignatureSearchBytes));

        return head.IndexOf(PdfSignature) >= 0;
    }
}

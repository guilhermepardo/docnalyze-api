using System.Text.Json;
using Microsoft.Extensions.Caching.Distributed;
using Syncfusion.EJ2.PdfViewer;

namespace PdfViewerServer;

/// <summary>
/// The PDF Viewer actions the Docnalyze proxy forwards (PdfViewerProxyController::ALLOWED_ACTIONS), with the
/// request and response bodies of Syncfusion's stock web service: a JSON object in, Syncfusion's result as
/// JSON (or a plain string) out, as text/plain. Annotation and form field import and export are left out.
/// </summary>
public sealed class PdfViewerActions(DocumentResidency residency, DocumentLocks locks, DocumentSource documents, IDistributedCache cache)
{
    private const string TextContentType = "text/plain; charset=utf-8";

    /// <summary>Actions that work on a loaded document, named by its hashId.</summary>
    private static readonly Dictionary<string, Func<PdfRenderer, Dictionary<string, string?>, object>> DocumentActions = new(StringComparer.Ordinal)
    {
        ["RenderPdfPages"] = (renderer, request) => renderer.GetPage(request!),
        ["RenderPdfTexts"] = (renderer, request) => renderer.GetDocumentText(request!),
        ["RenderThumbnailImages"] = (renderer, request) => renderer.GetThumbnailImages(request!),
        ["RenderAnnotationComments"] = (renderer, request) => renderer.GetAnnotationComments(request!),
        ["RenderTaggedContent"] = (renderer, request) => renderer.GetTaggedElements(request!),
        ["Bookmarks"] = (renderer, request) => renderer.GetBookmarks(request!),
        ["PrintImages"] = (renderer, request) => renderer.GetPrintImage(request!),
        // Not an action of the stock service; the proxy allows it, so answer it like PrintImages.
        ["Print"] = (renderer, request) => renderer.GetPrintImage(request!),
    };

    public async Task<IResult> HandleAsync(string action, HttpContext context)
    {
        bool isKnownAction = action is "Load" or "ValidatePassword" or "Download" or "Unload" || DocumentActions.ContainsKey(action);

        if (!isKnownAction)
        {
            return Results.NotFound();
        }

        Dictionary<string, string?>? request = await ReadRequestAsync(context.Request, context.RequestAborted);

        if (request is null)
        {
            return Results.Text("The request body must be a JSON object.", TextContentType, statusCode: StatusCodes.Status400BadRequest);
        }

        CancellationToken cancellationToken = context.RequestAborted;

        return action switch
        {
            "Load" => await LoadAsync(request, cancellationToken),
            "ValidatePassword" => await ValidatePasswordAsync(request, cancellationToken),
            _ => await WithLoadedDocumentAsync(action, request, cancellationToken),
        };
    }

    /// <summary>
    /// Caches the document under the request's hashId, which Load requires: it is never derived from the
    /// content (Syncfusion's default, an MD5 anyone holding the file could work out). The server is only
    /// reachable through the proxy (bound to 127.0.0.1), which makes the hashIds itself, one per file shared by
    /// its viewers, and ignores any the browser sends, so the hashId given here is trusted as it is.
    ///
    /// A document already cached under the hashId is not downloaded again: Syncfusion's Load still needs the
    /// document's bytes, so it gets the cached ones, and then answers from the cached document (checking the
    /// password it was cached with, if any) without writing it again. The lease is held while downloading, so
    /// simultaneous first Loads of a document download it once.
    /// </summary>
    private async Task<IResult> LoadAsync(Dictionary<string, string?> request, CancellationToken cancellationToken)
    {
        if (!request.TryGetValue("hashId", out string? hashId) || string.IsNullOrEmpty(hashId))
        {
            return Results.Text("hashId is required.", TextContentType, statusCode: StatusCodes.Status400BadRequest);
        }

        using IDisposable lease = await locks.AcquireAsync(hashId, cancellationToken);
        MemoryStream? document = await CachedDocumentAsync(hashId, cancellationToken);

        if (document is null)
        {
            (document, string? error) = await documents.FetchAsync(request, cancellationToken);

            if (document is null)
            {
                return Results.Text(error, TextContentType, statusCode: StatusCodes.Status422UnprocessableEntity);
            }
        }

        PdfRenderer renderer = residency.CreateRenderer();

        try
        {
            return Json(renderer.Load(document, request!));
        }
        finally
        {
            residency.Release(hashId, renderer);
        }
    }

    /// <summary>The bytes of the document cached under <paramref name="hashId"/> (Syncfusion's keys), if it is.</summary>
    private async Task<MemoryStream?> CachedDocumentAsync(string hashId, CancellationToken cancellationToken)
    {
        if (await cache.GetAsync(DocumentResidency.DocumentInfoKey + hashId, cancellationToken) is not { Length: > 0 })
        {
            return null;
        }

        return await cache.GetAsync(DocumentResidency.DocumentContentKey + hashId, cancellationToken) is { Length: > 0 } content
            ? new MemoryStream(content, 0, content.Length, writable: false, publiclyVisible: true)
            : null;
    }

    /// <summary>
    /// Opens a password-protected document with the password the user typed. The stock service only reads
    /// this document from a local path; here it is downloaded like Load's.
    /// </summary>
    private async Task<IResult> ValidatePasswordAsync(Dictionary<string, string?> request, CancellationToken cancellationToken)
    {
        (MemoryStream? document, string? error) = await documents.FetchAsync(request, cancellationToken);

        if (document is null)
        {
            return Results.Text(error, TextContentType, statusCode: StatusCodes.Status422UnprocessableEntity);
        }

        request.TryGetValue("password", out string? password);
        PdfRenderer renderer = residency.CreateRenderer();

        try
        {
            return Json(renderer.Load(document, password));
        }
        finally
        {
            residency.Release(null, renderer);
        }
    }

    private async Task<IResult> WithLoadedDocumentAsync(string action, Dictionary<string, string?> request, CancellationToken cancellationToken)
    {
        if (!request.TryGetValue("hashId", out string? hashId) || string.IsNullOrEmpty(hashId))
        {
            return Results.Text("hashId is required.", TextContentType, statusCode: StatusCodes.Status400BadRequest);
        }

        using IDisposable lease = await locks.AcquireAsync(hashId, cancellationToken);
        PdfRenderer renderer = residency.CreateRenderer();
        int openedStreamId = 0;

        try
        {
            switch (action)
            {
                case "Download":
                    return Results.Text(renderer.GetDocumentAsBase64(request!), TextContentType);

                // The proxy answers Unload itself (documents are shared); this serves direct calls only.
                case "Unload":
                    openedStreamId = residency.Open(hashId);
                    renderer.ClearCache(request!);

                    return Results.Text("Document cache is cleared", TextContentType);

                default:
                    return Json(DocumentActions[action](renderer, request));
            }
        }
        finally
        {
            residency.Release(hashId, renderer, openedStreamId);
        }
    }

    /// <summary>Serialized like the stock service: System.Text.Json defaults, sent as text.</summary>
    private static IResult Json(object? result) => Results.Text(JsonSerializer.Serialize(result), TextContentType);

    /// <summary>
    /// The body as Syncfusion expects it: every value as a string. Strings are taken as they are, booleans
    /// become "True"/"False" and numbers, arrays and objects their JSON text, as the stock service binds them.
    /// </summary>
    private static async Task<Dictionary<string, string?>?> ReadRequestAsync(HttpRequest request, CancellationToken cancellationToken)
    {
        JsonDocument body;

        try
        {
            body = await JsonDocument.ParseAsync(request.Body, cancellationToken: cancellationToken);
        }
        catch (JsonException)
        {
            return null;
        }

        using (body)
        {
            if (body.RootElement.ValueKind != JsonValueKind.Object)
            {
                return null;
            }

            var values = new Dictionary<string, string?>(StringComparer.Ordinal);

            foreach (JsonProperty property in body.RootElement.EnumerateObject())
            {
                values[property.Name] = property.Value.ValueKind switch
                {
                    JsonValueKind.String => property.Value.GetString(),
                    JsonValueKind.True => bool.TrueString,
                    JsonValueKind.False => bool.FalseString,
                    JsonValueKind.Null => null,
                    _ => property.Value.GetRawText(),
                };
            }

            return values;
        }
    }
}

using System.Reflection;
using System.Security.Cryptography;
using Microsoft.Extensions.Caching.Distributed;
using Microsoft.Extensions.Caching.Memory;
using Syncfusion.EJ2.PdfViewer;
using Syncfusion.PdfToImageConverter;

namespace PdfViewerServer;

/// <summary>
/// Keeps loaded documents in Redis only.
///
/// Given a memory cache and a distributed cache, Syncfusion's PdfRenderer writes each loaded document to the
/// distributed cache (keys PDF_INFO{hashId} and PDF_CONTENT{hashId}) and reads it back from there when the
/// process does not have it. But it also keeps its own copy for as long as the document is open: the bytes in
/// a static StreamManager, the opened Pdfium document under PDF_REF{hashId} in the memory cache. Neither copy
/// is freed when the cache entries expire, only on Unload, so documents whose viewer never unloads (closed
/// tabs) stay in the process for good.
///
/// So after every request, <see cref="Release"/> drops the process's copy of the document (what Unload does,
/// without touching Redis), and the next request reads it from Redis again. That costs one Redis read and one
/// Pdfium open per request, little next to rendering, which re-parses the whole document every time anyway.
/// Requests for one document must not overlap for this to be safe: see <see cref="DocumentLocks"/>.
///
/// StreamManager, PdfiumViewer, CacheManagement and the converter's document fields are internal to Syncfusion,
/// so they are reached by reflection; the constructor checks they are all there (checked against 35.1.37).
/// </summary>
public sealed class DocumentResidency
{
    private const string DocumentReferenceKey = "PDF_REF";

    internal const string DocumentInfoKey = "PDF_INFO";

    internal const string DocumentContentKey = "PDF_CONTENT";

    private const BindingFlags Static = BindingFlags.Static | BindingFlags.Public | BindingFlags.NonPublic;

    private const BindingFlags Instance = BindingFlags.Instance | BindingFlags.Public | BindingFlags.NonPublic;

    private readonly IMemoryCache _memoryCache;

    private readonly IDistributedCache _distributedCache;

    private readonly int _slidingExpirationMinutes;

    private readonly Func<string, int> _getHashIndex;

    private readonly Func<int, bool, Stream?> _getStream;

    private readonly Action<int> _unregisterStream;

    private readonly Action<string> _unregisterHashId;

    private readonly Action<nint> _closeDocument;

    private readonly ConstructorInfo _cacheManagementConstructor;

    private readonly MethodInfo _cacheManagementGetDocument;

    private readonly PropertyInfo _rendererConverter;

    private readonly PropertyInfo _converterDocument;

    private readonly PropertyInfo _converterDocumentId;

    public DocumentResidency(IMemoryCache memoryCache, IDistributedCache distributedCache, ServerSettings settings)
    {
        _memoryCache = memoryCache;
        _distributedCache = distributedCache;
        _slidingExpirationMinutes = settings.SlidingExpirationMinutes;

        Assembly converterAssembly = typeof(PdfToImageConverter).Assembly;
        Type streamManager = Required(converterAssembly.GetType("Syncfusion.PdfToImageConverter.StreamManager"), "StreamManager");
        Type pdfium = Required(converterAssembly.GetType("Syncfusion.PdfToImageConverter.PdfiumViewer"), "PdfiumViewer");
        Type cacheManagement = Required(typeof(PdfRenderer).Assembly.GetType("Syncfusion.EJ2.PdfViewer.CacheManagement"), "CacheManagement");

        _getHashIndex = Method(streamManager, "GetHashIndex", typeof(string)).CreateDelegate<Func<string, int>>();
        _getStream = Method(streamManager, "Get", typeof(int), typeof(bool)).CreateDelegate<Func<int, bool, Stream?>>();
        _unregisterStream = Method(streamManager, "Unregister", typeof(int)).CreateDelegate<Action<int>>();
        _unregisterHashId = Method(streamManager, "UnregisterHashID", typeof(string)).CreateDelegate<Action<string>>();
        _closeDocument = Method(pdfium, "FPDF_CloseDocument", typeof(nint)).CreateDelegate<Action<nint>>();

        _cacheManagementConstructor = Required(
            cacheManagement.GetConstructor(Instance, [typeof(IMemoryCache), typeof(IDistributedCache), typeof(string), typeof(int)]),
            "CacheManagement(IMemoryCache, IDistributedCache, string, int)");
        _cacheManagementGetDocument = Required(cacheManagement.GetMethod("GetDocument", Instance, Type.EmptyTypes), "CacheManagement.GetDocument()");

        _rendererConverter = Required(typeof(PdfRenderer).GetProperty("PdfToImageConverter", Instance), "PdfRenderer.PdfToImageConverter");
        _converterDocument = Required(typeof(PdfToImageConverter).GetProperty("Document", Instance), "PdfToImageConverter.Document");
        _converterDocumentId = Required(typeof(PdfToImageConverter).GetProperty("DocumentID", Instance), "PdfToImageConverter.DocumentID");

        // Redis keeps, in PDF_INFO, the StreamManager ID the document had in the process that loaded it, and
        // Unload unregisters that ID. StreamManager numbers from 1 in every process, so after a restart that
        // ID may belong to another document. Starting at a random point makes such a clash very unlikely.
        FieldInfo nextId = Required(streamManager.GetField("_nextId", Static), "StreamManager._nextId");
        nextId.SetValue(null, RandomNumberGenerator.GetInt32(1 << 20, 1 << 30));
    }

    public PdfRenderer CreateRenderer() => new(_memoryCache, _distributedCache, _slidingExpirationMinutes);

    /// <summary>
    /// Opens the document in the process (from Redis if needed) and returns its StreamManager ID, so it can be
    /// released after Unload: Syncfusion's ClearCache forgets the ID before it would free the bytes.
    /// </summary>
    public int Open(string hashId)
    {
        object cache = _cacheManagementConstructor.Invoke([_memoryCache, _distributedCache, hashId, _slidingExpirationMinutes]);
        _cacheManagementGetDocument.Invoke(cache, null);

        return _getHashIndex(hashId);
    }

    /// <summary>
    /// Drops the process's copy of the document <paramref name="hashId"/> (if given) and of whatever else
    /// <paramref name="renderer"/> opened, leaving the document in Redis. Call it once the request is done.
    /// </summary>
    public void Release(string? hashId, PdfRenderer renderer, int openedStreamId = 0)
    {
        var closedDocuments = new HashSet<nint>();
        var streamIds = new HashSet<int>();

        if (openedStreamId > 0)
        {
            streamIds.Add(openedStreamId);
        }

        if (!string.IsNullOrEmpty(hashId))
        {
            if (_memoryCache.TryGetValue(DocumentReferenceKey + hashId, out nint document) && document != IntPtr.Zero)
            {
                _closeDocument(document);
                closedDocuments.Add(document);
            }

            _memoryCache.Remove(DocumentReferenceKey + hashId);
            // Without this, the next request would trust this process's copy of the document's info
            // (open count, password) over the one in Redis, which other instances may have changed.
            _memoryCache.Remove(DocumentInfoKey + hashId);

            int hashIndex = _getHashIndex(hashId);

            if (hashIndex > 0)
            {
                streamIds.Add(hashIndex);
            }

            _unregisterHashId(hashId);
        }

        // Load opens the downloaded document in the renderer's converter even when the document was already
        // cached, and ValidatePassword opens it there only; for renders the converter just points at the
        // cached document, closed above.
        if (_rendererConverter.GetValue(renderer) is PdfToImageConverter converter)
        {
            var converterDocument = (nint)_converterDocument.GetValue(converter)!;
            var converterDocumentId = (int)_converterDocumentId.GetValue(converter)!;

            if (converterDocument != IntPtr.Zero && closedDocuments.Add(converterDocument))
            {
                _closeDocument(converterDocument);
            }

            if (converterDocumentId > 0)
            {
                streamIds.Add(converterDocumentId);
            }

            _converterDocument.SetValue(converter, IntPtr.Zero);
            _converterDocumentId.SetValue(converter, 0);
        }

        foreach (int streamId in streamIds)
        {
            _getStream(streamId, false)?.Dispose();
            _unregisterStream(streamId);
        }
    }

    private static MethodInfo Method(Type type, string name, params Type[] parameters) =>
        Required(type.GetMethod(name, Static, parameters), $"{type.Name}.{name}");

    private static T Required<T>(T? member, string description) where T : class =>
        member ?? throw new InvalidOperationException(
            $"Syncfusion internal {description} was not found. The Syncfusion package changed: review DocumentResidency.");
}

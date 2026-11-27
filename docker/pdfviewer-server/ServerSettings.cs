namespace PdfViewerServer;

/// <summary>Settings read from the environment (docker-compose.yml passes them in).</summary>
public sealed record ServerSettings(int SlidingExpirationMinutes, IReadOnlySet<string> AllowedDocumentHosts, long MaxDocumentBytes)
{
    /// <summary>Syncfusion's own default for DOCUMENT_SLIDING_EXPIRATION_TIME in the stock image.</summary>
    private const int DefaultSlidingExpirationMinutes = 10;

    /// <summary>Host of the signed URLs CloudinaryService::signedFileUrl() makes (private download URLs).</summary>
    private const string DefaultAllowedDocumentHosts = "api.cloudinary.com";

    private const int DefaultMaxDocumentMegabytes = 100;

    public static ServerSettings FromConfiguration(IConfiguration configuration)
    {
        int slidingMinutes = ReadPositiveInt(configuration, "DOCUMENT_SLIDING_EXPIRATION_TIME", DefaultSlidingExpirationMinutes);
        int maxMegabytes = ReadPositiveInt(configuration, "DOCUMENT_MAX_SIZE_MB", DefaultMaxDocumentMegabytes);

        string hosts = configuration["DOCUMENT_ALLOWED_HOSTS"] is { Length: > 0 } configured ? configured : DefaultAllowedDocumentHosts;
        var allowedHosts = hosts
            .Split(',', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries)
            .ToHashSet(StringComparer.OrdinalIgnoreCase);

        return new ServerSettings(slidingMinutes, allowedHosts, maxMegabytes * 1024L * 1024L);
    }

    private static int ReadPositiveInt(IConfiguration configuration, string key, int fallback)
    {
        string? value = configuration[key];

        if (string.IsNullOrWhiteSpace(value))
        {
            return fallback;
        }

        if (!int.TryParse(value, out int parsed) || parsed <= 0)
        {
            throw new InvalidOperationException($"{key} must be a positive whole number, got '{value}'.");
        }

        return parsed;
    }
}

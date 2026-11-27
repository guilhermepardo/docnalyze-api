using PdfViewerServer;

// PDF Viewer web service for the Syncfusion EJ2 PDF Viewer, reached only through the Docnalyze API proxy
// (PdfViewerProxyController), which checks the user may open the file and sends a signed URL to it.
//
// Unlike the stock syncfusion/pdfviewer-server image, loaded documents live in Redis: each request takes the
// document from Redis and the server drops its own copy once the request is done (see DocumentResidency), so
// the process holds no documents between requests and a restart (or a second instance) loses nothing.
var builder = WebApplication.CreateBuilder(args);

string redisConnectionString = builder.Configuration["REDIS_CACHE_CONNECTION_STRING"] ?? string.Empty;
if (string.IsNullOrWhiteSpace(redisConnectionString))
{
    throw new InvalidOperationException("Set REDIS_CACHE_CONNECTION_STRING: loaded documents are kept in Redis.");
}

builder.Services.AddMemoryCache();
builder.Services.AddStackExchangeRedisCache(options =>
{
    options.Configuration = redisConnectionString;
    options.InstanceName = "pdfviewer:";
});
builder.Services.AddSingleton(ServerSettings.FromConfiguration(builder.Configuration));
builder.Services.AddSingleton<DocumentLocks>();
builder.Services.AddSingleton<DocumentResidency>();
builder.Services.AddSingleton<PdfViewerActions>();
builder.Services.AddHttpClient(DocumentSource.HttpClientName, client => client.Timeout = TimeSpan.FromSeconds(60))
    // A redirect could lead anywhere; the allowed hosts are only checked on the URL the proxy sent.
    .ConfigurePrimaryHttpMessageHandler(() => new SocketsHttpHandler { AllowAutoRedirect = false });
builder.Services.AddSingleton<DocumentSource>();

string licenseKey = builder.Configuration["SYNCFUSION_LICENSE_KEY"] ?? string.Empty;
if (!string.IsNullOrWhiteSpace(licenseKey))
{
    Syncfusion.Licensing.SyncfusionLicenseProvider.RegisterLicense(licenseKey.Trim());
}

var app = builder.Build();

// Fail at startup, not on the first request, if a Syncfusion upgrade changed the internals we rely on.
app.Services.GetRequiredService<DocumentResidency>();

app.MapPost("/api/PdfViewer/{action}", (string action, HttpContext context, PdfViewerActions actions) =>
    actions.HandleAsync(action, context));

app.Run();

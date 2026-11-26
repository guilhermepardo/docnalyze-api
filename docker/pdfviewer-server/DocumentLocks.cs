namespace PdfViewerServer;

/// <summary>
/// Runs the requests for one document (one hashId) one at a time. Each request puts the document into the
/// process and takes it out again when it is done (see <see cref="DocumentResidency"/>), which must not happen
/// while another request for the same document is still using it. Different documents run in parallel.
/// </summary>
public sealed class DocumentLocks
{
    private readonly Dictionary<string, Entry> _entries = new(StringComparer.Ordinal);

    public async Task<IDisposable> AcquireAsync(string hashId, CancellationToken cancellationToken)
    {
        Entry entry;

        lock (_entries)
        {
            if (!_entries.TryGetValue(hashId, out entry!))
            {
                entry = new Entry();
                _entries[hashId] = entry;
            }

            entry.Users++;
        }

        try
        {
            await entry.Gate.WaitAsync(cancellationToken);
        }
        catch
        {
            Leave(hashId, entry);
            throw;
        }

        return new Lease(this, hashId, entry);
    }

    private void Leave(string hashId, Entry entry)
    {
        lock (_entries)
        {
            if (--entry.Users == 0)
            {
                _entries.Remove(hashId);
            }
        }
    }

    private sealed class Entry
    {
        public SemaphoreSlim Gate { get; } = new(1, 1);

        public int Users { get; set; }
    }

    private sealed class Lease(DocumentLocks locks, string hashId, Entry entry) : IDisposable
    {
        private int _disposed;

        public void Dispose()
        {
            if (Interlocked.Exchange(ref _disposed, 1) == 0)
            {
                entry.Gate.Release();
                locks.Leave(hashId, entry);
            }
        }
    }
}

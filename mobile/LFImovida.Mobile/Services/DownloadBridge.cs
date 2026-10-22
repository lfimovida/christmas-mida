using System.Globalization;
using System.Text;
using LFImovida.Mobile.Core;

namespace LFImovida.Mobile.Services;

/// <summary>
/// Downloads from inside the web view. WebViews do not save files: the
/// platform builds PDFs and exports as blobs and hands them to an
/// &lt;a download&gt; (or window.open), which a WebView ignores. The page
/// script below catches those, reads the file in the page (same-origin fetch,
/// so the session cookie goes along and nothing native ever holds it), and
/// signals lfapp://download/&lt;id&gt;; the app then pulls the file in base64
/// chunks, writes it to its cache and opens it with the system viewer.
/// </summary>
public sealed class DownloadBridge
{
    private const int ChunkChars = 512 * 1024;
    private const int MaxBytes = 50 * 1024 * 1024;

    private readonly SemaphoreSlim _one = new(1, 1);

    public static string DownloadsDirectory => Path.Combine(FileSystem.CacheDirectory, "downloads");

    /// <summary>Camera photos taken for uploads (Android moves them here).</summary>
    public static string CapturesDirectory => Path.Combine(FileSystem.CacheDirectory, "captures");

    /// <summary>
    /// Files may be ID cards and FINEs: whatever an earlier session downloaded
    /// or photographed is deleted when the app starts (not sooner: the page or
    /// the viewer may still be reading it).
    /// </summary>
    public static void ClearDownloads()
    {
        foreach (var dir in new[] { DownloadsDirectory, CapturesDirectory })
        {
            try
            {
                if (Directory.Exists(dir))
                    Directory.Delete(dir, recursive: true);
            }
            catch (IOException) { }
            catch (UnauthorizedAccessException) { }
        }
    }

    /// <summary>Installs the page script; safe to run on every page load.</summary>
    public Task InjectAsync(WebView webView) => webView.EvaluateJavaScriptAsync(_script);

    private readonly string _token = PageScript.NewToken();
    private readonly string _script;

    public DownloadBridge() => _script = PageScript.For(_token);

    /// <summary>Whether a download signal came from our page script.</summary>
    public bool IsOwnSignal(Uri signal) =>
        System.Security.Cryptography.CryptographicOperations.FixedTimeEquals(
            Encoding.ASCII.GetBytes(NavigationPolicy.DownloadToken(signal) ?? ""),
            Encoding.ASCII.GetBytes(_token));

    /// <summary>Asks the page to fetch a same-origin URL and hand it over.</summary>
    public Task RequestAsync(WebView webView, string url)
    {
        var literal = System.Text.Json.JsonSerializer.Serialize(url);
        return webView.EvaluateJavaScriptAsync($"window.__lfApp && window.__lfApp.fetchUrl({literal}, '', false)");
    }

    public async Task ReceiveAsync(WebView webView, string id)
    {
        await _one.WaitAsync();
        try
        {
            var meta = await webView.EvaluateJavaScriptAsync($"window.__lfApp ? window.__lfApp.meta('{id}') : ''");
            // The value comes back through JSON.stringify; our alphabet has no
            // quote or backslash, so strip whatever quoting survived.
            var parts = Unquote(meta).Split('|');
            if (parts.Length != 3 || !int.TryParse(parts[1], NumberStyles.None, CultureInfo.InvariantCulture, out var length)
                || length <= 0 || length > MaxBytes / 3 * 4 + 4)
                return;

            var type = DownloadNames.ContentType(Uri.UnescapeDataString(parts[0]));
            var name = DownloadNames.Sanitize(Uri.UnescapeDataString(parts[2]), type);

            var base64 = new StringBuilder(length);
            for (var offset = 0; offset < length; offset += ChunkChars)
            {
                var part = await webView.EvaluateJavaScriptAsync($"window.__lfApp.chunk('{id}', {offset}, {ChunkChars})");
                if (string.IsNullOrEmpty(part))
                    break;
                base64.Append(Unquote(part));
            }

            byte[] bytes;
            try
            {
                bytes = Convert.FromBase64String(base64.ToString());
            }
            catch (FormatException)
            {
                return;
            }

            var dir = Path.Combine(DownloadsDirectory, Guid.NewGuid().ToString("N"));
            Directory.CreateDirectory(dir);
            var path = Path.Combine(dir, name);
            await File.WriteAllBytesAsync(path, bytes);
            await OpenAsync(name, path, type);
        }
        finally
        {
            try
            {
                await webView.EvaluateJavaScriptAsync($"window.__lfApp && window.__lfApp.drop('{id}')");
            }
            catch (Exception) { }
            _one.Release();
        }
    }

    private static string Unquote(string? value) => (value ?? "").Replace("\"", "").Replace("\\", "");

    private static async Task OpenAsync(string name, string path, string type)
    {
        try
        {
            if (await Launcher.Default.OpenAsync(new OpenFileRequest(name, new ReadOnlyFile(path, type))))
                return;
        }
        catch (Exception)
        {
            // No app can open this type: offer the share sheet instead.
        }
        await Share.Default.RequestAsync(new ShareFileRequest(name, new ShareFile(path, type)));
    }
}

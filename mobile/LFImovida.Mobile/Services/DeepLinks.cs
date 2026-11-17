namespace LFImovida.Mobile.Services;

/// <summary>
/// Hands App Links / Universal Links from the platform entry points
/// (MainActivity, the iOS lifecycle) to the page. A link that arrives before
/// the page exists waits here. The page decides whether the URL may load.
/// </summary>
public static class DeepLinks
{
    private static readonly object Gate = new();
    private static string? _pending;
    private static Action<string>? _handler;

    public static void Receive(string? url)
    {
        if (string.IsNullOrEmpty(url))
            return;
        Action<string>? handler;
        lock (Gate)
        {
            handler = _handler;
            if (handler is null)
                _pending = url;
        }
        handler?.Invoke(url);
    }

    /// <summary>Registers the page and returns a link that arrived before it.</summary>
    public static string? Attach(Action<string> handler)
    {
        lock (Gate)
        {
            _handler = handler;
            var pending = _pending;
            _pending = null;
            return pending;
        }
    }
}

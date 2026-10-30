namespace LFImovida.Mobile.Core;

public enum NavigationDecision
{
    /// <summary>Our platform over https: load it in the app.</summary>
    Load,
    /// <summary>Another site or app (browser, e-mail, phone, WhatsApp): hand it to the OS.</summary>
    OpenExternally,
    /// <summary>The page's download bridge signalling a file is ready (lfapp://download/&lt;id&gt;).</summary>
    Download,
    /// <summary>The page script signalling who is signed in may have changed (lfapp://session).</summary>
    Session,
    /// <summary>Anything else: file:, content:, intent:, javascript:, http to our own host...</summary>
    Block,
}

/// <summary>
/// Decides what happens to a top-level navigation. Sub-frames never reach
/// this: the platform code lets them load https only and never opens anything
/// outside from them.
/// </summary>
public static class NavigationPolicy
{
    public const string BridgeScheme = "lfapp";

    private static readonly HashSet<string> ExternalSchemes = new(StringComparer.OrdinalIgnoreCase)
    {
        "https", "http", "mailto", "tel", "sms", "whatsapp",
    };

    public static NavigationDecision Decide(AppConfig config, string? url)
    {
        if (string.IsNullOrWhiteSpace(url) || !Uri.TryCreate(url, UriKind.Absolute, out var uri))
            return NavigationDecision.Block;

        if (uri.Scheme == Uri.UriSchemeHttps && config.IsAllowedHost(uri.Host) && uri.IsDefaultPort
            && string.IsNullOrEmpty(uri.UserInfo))
            return NavigationDecision.Load;

        if (uri.Scheme.Equals(BridgeScheme, StringComparison.OrdinalIgnoreCase))
            return uri.Host.ToLowerInvariant() switch
            {
                "download" when DownloadId(uri) is not null => NavigationDecision.Download,
                "session" when uri.AbsolutePath is "" or "/" => NavigationDecision.Session,
                _ => NavigationDecision.Block,
            };

        // Our own host any other way (plain http, another port, credentials
        // in the URL) is never loaded, and not bounced to the browser either.
        if ((uri.Scheme == Uri.UriSchemeHttp || uri.Scheme == Uri.UriSchemeHttps) && config.IsAllowedHost(uri.Host))
            return NavigationDecision.Block;

        return ExternalSchemes.Contains(uri.Scheme) ? NavigationDecision.OpenExternally : NavigationDecision.Block;
    }

    private static readonly HashSet<string> SubframeSchemes = new(StringComparer.OrdinalIgnoreCase)
    {
        "https", "about", "blob", "data",
    };

    /// <summary>
    /// Sub-frames (PDF previews, embeds, tag scripts' hidden frames) load
    /// https and in-page documents only, and never reach <see cref="Decide"/>
    /// themselves. A frame that moves the whole page (target=_top, _blank) is
    /// held to our own site on iOS; Android reports that as a page
    /// navigation, so there it can still open another site outside the app.
    /// The download signal carries a per-session token either way.
    /// </summary>
    public static bool AllowsSubframe(string? url) =>
        Uri.TryCreate(url, UriKind.Absolute, out var uri) && SubframeSchemes.Contains(uri.Scheme);

    /// <summary>The t= token of a bridge signal (download, session), or null.</summary>
    public static string? DownloadToken(Uri uri)
    {
        foreach (var pair in uri.Query.TrimStart('?').Split('&'))
            if (pair.StartsWith("t=", StringComparison.Ordinal))
                return pair[2..];
        return null;
    }

    /// <summary>The id in lfapp://download/&lt;id&gt; (digits only), or null.</summary>
    public static string? DownloadId(Uri uri)
    {
        var id = uri.AbsolutePath.Trim('/');
        return id.Length is > 0 and <= 9 && id.All(char.IsAsciiDigit) ? id : null;
    }
}

using System.Reflection;
using System.Text.RegularExpressions;

namespace LFImovida.Mobile.Core;

/// <summary>
/// Which platform this build opens. The URL is fixed at build time
/// (MSBuild property LfWebAppUrl, set by the pipeline's webAppUrl parameter)
/// and read back from the assembly metadata, so an installed app can never be
/// pointed elsewhere at runtime.
/// </summary>
public sealed partial class AppConfig
{
    public const string ProductionUrl = "https://lfimovida.pt";
    public const string MetadataKey = "LfWebAppUrl";

    // Same rule as the LfValidateWebAppUrl target in the csproj: production,
    // or one of our dev/staging hosts. Always https, always the site root.
    [GeneratedRegex(@"^https://(lfimovida\.pt|[a-z0-9-]+\.outsmartis\.dev)/?\z")]
    private static partial Regex AllowedUrl();

    private readonly HashSet<string> _hosts;

    private AppConfig(Uri start, IEnumerable<string> hosts)
    {
        StartUri = start;
        _hosts = new HashSet<string>(hosts, StringComparer.OrdinalIgnoreCase);
    }

    /// <summary>The page the app opens on launch.</summary>
    public Uri StartUri { get; }

    public bool IsProduction => StartUri.Host.Equals("lfimovida.pt", StringComparison.OrdinalIgnoreCase);

    /// <summary>Hosts that load inside the app. Everything else opens outside.</summary>
    public IReadOnlyCollection<string> AllowedHosts => _hosts;

    public bool IsAllowedHost(string? host) => host is not null && _hosts.Contains(host);

    public static AppConfig Create(string url)
    {
        if (!AllowedUrl().IsMatch(url))
            throw new ArgumentException($"URL da plataforma inválido: '{url}'.", nameof(url));

        var start = new Uri(url.TrimEnd('/') + "/");
        var hosts = new List<string> { start.Host };
        if (start.Host == "lfimovida.pt")
            hosts.Add("www.lfimovida.pt");
        return new AppConfig(start, hosts);
    }

    public static AppConfig FromAssembly(Assembly assembly)
    {
        var url = assembly.GetCustomAttributes<AssemblyMetadataAttribute>()
            .FirstOrDefault(a => a.Key == MetadataKey)?.Value;
        return Create(string.IsNullOrEmpty(url) ? ProductionUrl : url);
    }
}

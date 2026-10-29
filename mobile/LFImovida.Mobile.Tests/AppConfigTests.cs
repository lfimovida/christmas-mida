using System.Xml.Linq;
using LFImovida.Mobile.Core;
using Xunit;

namespace LFImovida.Mobile.Tests;

public class AppConfigTests
{
    [Theory]
    [InlineData("https://lfimovida.pt")]
    [InlineData("https://lfimovida.pt/")]
    [InlineData("https://lf.outsmartis.dev")]
    [InlineData("https://lf-staging-pr440.outsmartis.dev/")]
    public void Accepts_production_and_our_dev_hosts(string url)
    {
        Assert.Equal("https", AppConfig.Create(url).StartUri.Scheme);
    }

    [Theory]
    [InlineData("http://lfimovida.pt")]
    [InlineData("https://lfimovida.pt.evil.com")]
    [InlineData("https://evil.com/lfimovida.pt")]
    [InlineData("https://lfimovida.pt@evil.com")]
    [InlineData("https://outsmartis.dev")]
    [InlineData("https://a.b.outsmartis.dev")]
    [InlineData("https://lfimovida.pt/login")]
    [InlineData("https://lfimovida.pt:8443")]
    [InlineData("file:///data/data/pt.lfimovida.app/")]
    [InlineData("https://lfimovida.pt\n")]
    [InlineData("")]
    public void Rejects_anything_else(string url)
    {
        Assert.Throws<ArgumentException>(() => AppConfig.Create(url));
    }

    [Fact]
    public void Production_also_allows_www()
    {
        var config = AppConfig.Create(AppConfig.ProductionUrl);
        Assert.True(config.IsProduction);
        Assert.True(config.IsAllowedHost("www.lfimovida.pt"));
        Assert.Equal(new Uri("https://lfimovida.pt/"), config.StartUri);
    }

    [Fact]
    public void A_test_build_allows_only_its_own_host()
    {
        var config = AppConfig.Create("https://lf.outsmartis.dev");
        Assert.False(config.IsProduction);
        Assert.Equal(["lf.outsmartis.dev"], config.AllowedHosts);
        Assert.False(config.IsAllowedHost("lfimovida.pt"));
    }

    [Fact]
    public void Without_metadata_the_app_opens_production()
    {
        var config = AppConfig.FromAssembly(typeof(AppConfigTests).Assembly);
        Assert.True(config.IsProduction);
    }

    /// <summary>The csproj refuses at build time exactly what AppConfig refuses at run time.</summary>
    [Theory]
    [InlineData("https://lfimovida.pt", true)]
    [InlineData("https://lf.outsmartis.dev/", true)]
    [InlineData("http://lfimovida.pt", false)]
    [InlineData("https://lfimovida.pt.evil.com", false)]
    [InlineData("https://a.b.outsmartis.dev", false)]
    [InlineData("https://lfimovida.pt\n", false)]
    public void Csproj_rule_matches_AppConfig(string url, bool allowed)
    {
        var csproj = XDocument.Load(Path.Combine(RepoMobileDir(), "LFImovida.Mobile", "LFImovida.Mobile.csproj"));
        var condition = csproj.Descendants("Error").Single().Attribute("Condition")!.Value;
        var pattern = condition.Split("'")[3];

        Assert.Equal(allowed, System.Text.RegularExpressions.Regex.IsMatch(url, pattern));
        Assert.Equal(allowed, Record.Exception(() => AppConfig.Create(url)) is null);
    }

    internal static string RepoMobileDir()
    {
        var dir = new DirectoryInfo(AppContext.BaseDirectory);
        while (dir is not null && !File.Exists(Path.Combine(dir.FullName, "LFImovida.Mobile", "LFImovida.Mobile.csproj")))
            dir = dir.Parent;
        return dir?.FullName ?? throw new DirectoryNotFoundException("mobile/ not found above the test output");
    }
}

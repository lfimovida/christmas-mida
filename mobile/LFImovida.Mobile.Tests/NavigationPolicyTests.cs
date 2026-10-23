using LFImovida.Mobile.Core;
using Xunit;

namespace LFImovida.Mobile.Tests;

public class NavigationPolicyTests
{
    private static readonly AppConfig Prod = AppConfig.Create(AppConfig.ProductionUrl);
    private static readonly AppConfig Dev = AppConfig.Create("https://lf.outsmartis.dev");

    [Theory]
    [InlineData("https://lfimovida.pt/dashboard")]
    [InlineData("https://LFIMOVIDA.PT/login?next=/x")]
    [InlineData("https://www.lfimovida.pt/")]
    [InlineData("https://lfimovida.pt:443/storage/doc.pdf")]
    public void Own_https_pages_load_in_the_app(string url)
    {
        Assert.Equal(NavigationDecision.Load, NavigationPolicy.Decide(Prod, url));
    }

    [Theory]
    [InlineData("https://wa.me/351912345678")]
    [InlineData("https://www.asf.com.pt")]
    [InlineData("http://example.com")]
    [InlineData("mailto:geral@lfimovida.pt")]
    [InlineData("tel:+351912345678")]
    [InlineData("sms:+351912345678")]
    [InlineData("whatsapp://send?phone=351912345678")]
    [InlineData("https://lfimovida.pt.evil.com/")]
    [InlineData("https://lfimovida.pt@evil.com/")]
    public void Other_sites_and_apps_open_outside(string url)
    {
        Assert.Equal(NavigationDecision.OpenExternally, NavigationPolicy.Decide(Prod, url));
    }

    [Theory]
    [InlineData("http://lfimovida.pt/login")]
    [InlineData("https://lfimovida.pt:8443/")]
    [InlineData("https://user:pass@lfimovida.pt/")]
    [InlineData("file:///data/data/pt.lfimovida.app/shared_prefs/x.xml")]
    [InlineData("content://com.android.providers.downloads/1")]
    [InlineData("intent://scan/#Intent;scheme=zxing;end")]
    [InlineData("javascript:alert(1)")]
    [InlineData("data:text/html,<script>alert(1)</script>")]
    [InlineData("blob:https://lfimovida.pt/1234")]
    [InlineData("about:blank")]
    [InlineData("lfapp://download/abc")]
    [InlineData("lfapp://other/1")]
    [InlineData("lfapp://session/1")]
    [InlineData("not a url")]
    [InlineData("")]
    [InlineData(null)]
    public void Everything_else_is_blocked(string? url)
    {
        Assert.Equal(NavigationDecision.Block, NavigationPolicy.Decide(Prod, url));
    }

    [Fact]
    public void Download_signal_carries_a_numeric_id()
    {
        Assert.Equal(NavigationDecision.Download, NavigationPolicy.Decide(Prod, "lfapp://download/12"));
        Assert.Equal("12", NavigationPolicy.DownloadId(new Uri("lfapp://download/12")));
        Assert.Null(NavigationPolicy.DownloadId(new Uri("lfapp://download/1');alert(1);//")));
    }

    [Fact]
    public void Session_signal_takes_only_the_token()
    {
        Assert.Equal(NavigationDecision.Session, NavigationPolicy.Decide(Prod, "lfapp://session?t=abc"));
        Assert.Equal(NavigationDecision.Session, NavigationPolicy.Decide(Prod, "lfapp://session/"));
        Assert.Equal("abc", NavigationPolicy.DownloadToken(new Uri("lfapp://session?t=abc")));
    }

    [Fact]
    public void A_test_build_sends_production_links_outside()
    {
        Assert.Equal(NavigationDecision.Load, NavigationPolicy.Decide(Dev, "https://lf.outsmartis.dev/x"));
        Assert.Equal(NavigationDecision.OpenExternally, NavigationPolicy.Decide(Dev, "https://lfimovida.pt/x"));
    }

    [Theory]
    [InlineData("https://lfimovida.pt/documents/1/view", true)]
    [InlineData("https://td.doubleclick.net/td/rul/1", true)]
    [InlineData("about:blank", true)]
    [InlineData("blob:https://lfimovida.pt/1234", true)]
    [InlineData("http://example.com", false)]
    [InlineData("lfapp://download/1", false)]
    [InlineData("mailto:x@y.pt", false)]
    [InlineData("intent://x#Intent;end", false)]
    [InlineData("file:///etc/hosts", false)]
    [InlineData(null, false)]
    public void Subframes_load_https_and_in_page_documents_only(string? url, bool allowed)
    {
        Assert.Equal(allowed, NavigationPolicy.AllowsSubframe(url));
    }
}

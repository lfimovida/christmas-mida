using LFImovida.Mobile.Core;
using Xunit;

namespace LFImovida.Mobile.Tests;

/// <summary>
/// MAUI evaluates the script inside eval('...'), escaping little more than
/// the quotes: a newline, a // comment or a backslash would break or change it.
/// </summary>
public class PageScriptTests
{
    private static readonly string Token = PageScript.NewToken();

    [Fact]
    public void Is_one_line_without_backslashes_or_line_comments()
    {
        var js = PageScript.For(Token);
        Assert.DoesNotContain('\n', js);
        Assert.DoesNotContain('\r', js);
        Assert.DoesNotContain('\\', js);
        Assert.DoesNotContain("//", js.Replace("lfapp://", "").Replace("https://", ""));
    }

    [Fact]
    public void Signals_the_scheme_the_policy_accepts_with_the_session_token()
    {
        var js = PageScript.For(Token);
        Assert.Contains($"'{NavigationPolicy.BridgeScheme}://download/' + id + '?t=' + TOKEN", js);
        Assert.Contains($"TOKEN = '{Token}'", js);
        Assert.DoesNotContain("__LF_TOKEN__", js);

        var signal = new Uri($"lfapp://download/3?t={Token}");
        Assert.Equal(NavigationDecision.Download, NavigationPolicy.Decide(AppConfig.Create(AppConfig.ProductionUrl), signal.ToString()));
        Assert.Equal("3", NavigationPolicy.DownloadId(signal));
        Assert.Equal(Token, NavigationPolicy.DownloadToken(signal));
        Assert.Null(NavigationPolicy.DownloadToken(new Uri("lfapp://download/3")));
    }

    [Fact]
    public void Tokens_are_random_and_checked()
    {
        Assert.NotEqual(PageScript.NewToken(), PageScript.NewToken());
        Assert.Throws<ArgumentException>(() => PageScript.For("x';alert(1);'"));
        Assert.Throws<ArgumentException>(() => PageScript.For(""));
    }

    [Fact]
    public void Is_idempotent_on_reinjection()
    {
        Assert.StartsWith("(function () { if (window.__lfApp) { return; }", PageScript.For(Token));
    }

    [Fact]
    public void Reports_the_signed_in_user_from_the_authUserId_prop()
    {
        var js = PageScript.For(Token);
        Assert.Contains($"'{NavigationPolicy.BridgeScheme}://session?t=' + TOKEN", js);
        Assert.Contains("'authUserId' in props", js);
        Assert.Contains($"'{PushUser.GuestValue}'", js);
        Assert.DoesNotContain("auth.user", js);
        Assert.Contains("'inertia:navigate'", js);
        Assert.Contains("'inertia:success'", js);
        Assert.Contains("user: function () { return user; }", js);
    }

    [Fact]
    public void Leaves_data_links_alone()
    {
        Assert.DoesNotContain("'data:'", PageScript.For(Token));
    }
}

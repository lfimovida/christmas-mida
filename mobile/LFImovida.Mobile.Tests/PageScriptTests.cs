using LFImovida.Mobile.Core;
using Xunit;

namespace LFImovida.Mobile.Tests;

/// <summary>
/// MAUI evaluates the script inside eval('...'), escaping little more than
/// the quotes: a newline, a // comment or a backslash would break or change it.
/// </summary>
public class PageScriptTests
{
    [Fact]
    public void Is_one_line_without_backslashes_or_line_comments()
    {
        var js = PageScript.Source;
        Assert.DoesNotContain('\n', js);
        Assert.DoesNotContain('\r', js);
        Assert.DoesNotContain('\\', js);
        Assert.DoesNotContain("//", js.Replace("lfapp://", "").Replace("https://", ""));
    }

    [Fact]
    public void Signals_the_scheme_the_policy_accepts()
    {
        Assert.Contains($"'{NavigationPolicy.BridgeScheme}://download/' + id", PageScript.Source);
    }

    [Fact]
    public void Is_idempotent_on_reinjection()
    {
        Assert.StartsWith("(function () { if (window.__lfApp) { return; }", PageScript.Source);
    }
}

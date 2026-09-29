using LFImovida.Mobile.Core;
using Xunit;

namespace LFImovida.Mobile.Tests;

public class DownloadNamesTests
{
    [Theory]
    [InlineData("recibo-2026-09.pdf", "application/pdf", "recibo-2026-09.pdf")]
    [InlineData("recibo", "application/pdf", "recibo.pdf")]
    [InlineData("recibo", "application/pdf; charset=binary", "recibo.pdf")]
    [InlineData("../../shared_prefs/x.xml", "text/xml", "x.xml")]
    [InlineData("..\\..\\x.pdf", null, "x.pdf")]
    [InlineData("/etc/passwd", null, "passwd")]
    [InlineData(".hidden.pdf", null, "hidden.pdf")]
    [InlineData("a:b*c?d\"e<f>g|h.pdf", null, "abcdefgh.pdf")]
    [InlineData("", "image/jpeg", "documento.jpg")]
    [InlineData(null, null, "documento")]
    [InlineData("...", "application/pdf", "documento.pdf")]
    [InlineData("Proposta Crédito Habitação.pdf", null, "Proposta Crédito Habitação.pdf")]
    public void Keeps_a_plain_file_name(string? suggested, string? type, string expected)
    {
        Assert.Equal(expected, DownloadNames.Sanitize(suggested, type));
    }

    [Fact]
    public void Caps_the_length_and_keeps_the_extension()
    {
        var name = DownloadNames.Sanitize(new string('a', 300) + ".pdf", null);
        Assert.Equal(100, name.Length);
        Assert.EndsWith(".pdf", name);
    }

    [Fact]
    public void Control_characters_are_dropped()
    {
        Assert.Equal("ab.pdf", DownloadNames.Sanitize("a\u0000b\n.pdf", null));
    }
}

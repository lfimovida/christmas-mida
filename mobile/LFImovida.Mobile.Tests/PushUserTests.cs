using LFImovida.Mobile.Core;
using Xunit;

namespace LFImovida.Mobile.Tests;

public class PushUserTests
{
    [Theory]
    [InlineData("1")]
    [InlineData("42")]
    [InlineData("9223372036854775807")]
    public void Valid_ids_are_users_ids(string id)
    {
        Assert.True(PushUser.IsValidId(id));
    }

    [Theory]
    [InlineData(null)]
    [InlineData("")]
    [InlineData("0")]
    [InlineData("007")]
    [InlineData("-1")]
    [InlineData("1.5")]
    [InlineData(" 1")]
    [InlineData("1e3")]
    [InlineData("12345678901234567890")]
    [InlineData("１２")]
    [InlineData("abc")]
    [InlineData("1');alert(1);//")]
    public void Anything_else_is_not(string? id)
    {
        Assert.False(PushUser.IsValidId(id));
    }

    [Fact]
    public void Signing_in_links_the_device_once()
    {
        var user = new PushUser(linked: null, linkUsers: true);

        Assert.Equal(PushAction.Login, user.Observe("\"42\""));
        Assert.Equal("42", user.Linked);
        Assert.True(user.SignedIn);
        Assert.Equal(PushAction.None, user.Observe("42"));
    }

    [Fact]
    public void Another_user_relinks_and_signing_out_unlinks()
    {
        var user = new PushUser(linked: "42", linkUsers: true);

        Assert.Equal(PushAction.None, user.Observe("42"));
        Assert.Equal(PushAction.Login, user.Observe("7"));
        Assert.Equal("7", user.Linked);
        Assert.Equal(PushAction.Logout, user.Observe("\"-\""));
        Assert.Null(user.Linked);
        Assert.False(user.SignedIn);
        Assert.Equal(PushAction.None, user.Observe("-"));
    }

    [Fact]
    public void A_guest_unlinks_whoever_an_earlier_run_linked()
    {
        Assert.Equal(PushAction.Logout, new PushUser(linked: "42", linkUsers: true).Observe("-"));
        Assert.Equal(PushAction.None, new PushUser(linked: null, linkUsers: true).Observe("-"));
    }

    [Theory]
    [InlineData(null)]
    [InlineData("")]
    [InlineData("\"\"")]
    [InlineData("null")]
    [InlineData("0")]
    [InlineData("abc")]
    public void A_page_that_does_not_say_changes_nothing(string? reported)
    {
        var user = new PushUser(linked: "42", linkUsers: true);
        user.Observe("42");

        Assert.Equal(PushAction.None, user.Observe(reported));
        Assert.Equal("42", user.Linked);
        Assert.True(user.SignedIn);
    }

    [Fact]
    public void A_test_build_never_links_and_unlinks_an_earlier_link()
    {
        var user = new PushUser(linked: "42", linkUsers: false);

        Assert.Equal(PushAction.Logout, user.Observe("42"));
        Assert.Null(user.Linked);
        Assert.True(user.SignedIn);
        Assert.Equal(PushAction.None, user.Observe("7"));
        Assert.Null(user.Linked);
    }

    [Fact]
    public void A_tap_opens_the_url_of_the_additional_data()
    {
        Assert.Equal("https://lfimovida.pt/x", PushUser.LinkFrom(new Dictionary<string, object> { ["url"] = "https://lfimovida.pt/x" }));
        Assert.Null(PushUser.LinkFrom(new Dictionary<string, object> { ["url"] = "" }));
        Assert.Null(PushUser.LinkFrom(new Dictionary<string, object> { ["other"] = "https://lfimovida.pt/x" }));
        Assert.Null(PushUser.LinkFrom(null));
    }
}

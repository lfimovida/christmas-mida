namespace LFImovida.Mobile.Core;

public enum PushAction
{
    None,
    /// <summary>OneSignal.Login(id): this device receives that user's notifications.</summary>
    Login,
    /// <summary>OneSignal.Logout(): the device no longer belongs to anyone.</summary>
    Logout,
}

/// <summary>
/// Which platform user (users.id) this device receives notifications for.
/// The page script reports the authUserId shared prop of the current page:
/// "" when the page does not carry the shared props (it says nothing about
/// the session), "-" for a guest, otherwise the id.
/// </summary>
public sealed class PushUser
{
    /// <summary>users.id is a bigint: at most 19 digits.</summary>
    public const int MaxIdLength = 19;

    public const string GuestValue = "-";

    private readonly bool _linkUsers;

    /// <param name="linked">The id OneSignal already holds for this device (its external id), if any.</param>
    /// <param name="linkUsers">
    /// Production builds only. A test build signs in to a test platform whose
    /// users.id would name a production user in the shared OneSignal app, so
    /// it never links anyone, and unlinks whoever an earlier build linked.
    /// </param>
    public PushUser(string? linked, bool linkUsers)
    {
        Linked = string.IsNullOrEmpty(linked) ? null : linked;
        _linkUsers = linkUsers;
    }

    /// <summary>The user this device is linked to, or null.</summary>
    public string? Linked { get; private set; }

    /// <summary>Whether the last page that said so had someone signed in (in a test build too).</summary>
    public bool SignedIn { get; private set; }

    /// <summary>A users.id: digits only, no leading zero, at most <see cref="MaxIdLength"/> digits.</summary>
    public static bool IsValidId(string? id) =>
        id is { Length: > 0 and <= MaxIdLength } && id[0] != '0' && id.All(char.IsAsciiDigit);

    /// <summary>
    /// What to do with what the page reported. Anything that is neither a
    /// guest nor a valid id changes nothing.
    /// </summary>
    public PushAction Observe(string? reported)
    {
        // The value comes back through JSON.stringify: drop the quoting.
        var value = (reported ?? "").Trim().Trim('"');

        if (value == GuestValue)
            SignedIn = false;
        else if (IsValidId(value))
            SignedIn = true;
        else
            return PushAction.None;

        if (!_linkUsers || !SignedIn)
            return Unlink();

        if (value == Linked)
            return PushAction.None;

        Linked = value;
        return PushAction.Login;
    }

    private PushAction Unlink()
    {
        if (Linked is null)
            return PushAction.None;
        Linked = null;
        return PushAction.Logout;
    }

    /// <summary>
    /// The page a tapped notification opens: the "url" of its additional
    /// data, or null. The caller still holds it to <see cref="NavigationPolicy"/>.
    /// </summary>
    public static string? LinkFrom(IDictionary<string, object>? additionalData) =>
        additionalData is not null && additionalData.TryGetValue("url", out var url)
            && url?.ToString() is { Length: > 0 } text
            ? text
            : null;
}

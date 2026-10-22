using LFImovida.Mobile.Core;
using OneSignalSDK.DotNet;

namespace LFImovida.Mobile.Services;

/// <summary>
/// Push notifications through OneSignal (account of the L&amp;F, see
/// docs/mobile/README.md). The app only receives: it links the device to the
/// signed-in platform user (OneSignal external id = users.id) and opens the
/// page a tapped notification points to. Sending is the platform's job; no
/// REST key ever lives in the app.
/// </summary>
public static class PushNotifications
{
    /// <summary>The OneSignal app id (public).</summary>
    public const string AppId = "c5dac825-5bd0-4508-bcc1-859820e3d54e";

    private static PushUser? _user;
    private static bool _permissionAsked;

    /// <summary>
    /// From the platform entry point (MainApplication.OnCreate, AppDelegate.
    /// FinishedLaunching), before any page exists: a tap that launched the app
    /// waits in <see cref="DeepLinks"/> until the page attaches.
    /// </summary>
    public static void Initialize(AppConfig config)
    {
        try
        {
            OneSignal.Initialize(AppId);
            // A tap opens the app; its "url" goes the way of an App Link, so
            // the page loads it only if NavigationPolicy allows it.
            OneSignal.Notifications.Clicked += (_, e) =>
                DeepLinks.Receive(PushUser.LinkFrom(e.Notification?.AdditionalData));
            _user = new PushUser(OneSignal.User.ExternalId, linkUsers: config.IsProduction);
        }
        catch (Exception)
        {
            // Without OneSignal the app works, only without notifications.
            _user = null;
        }
    }

    /// <summary>
    /// Reads who is signed in from the page script and links or unlinks the
    /// device. Runs after every page load and on the script's lfapp://session
    /// signal (an Inertia visit that changed the user).
    /// </summary>
    public static async Task SyncUserAsync(WebView webView)
    {
        if (_user is null)
            return;

        var reported = await webView.EvaluateJavaScriptAsync("window.__lfApp ? window.__lfApp.user() : ''");
        switch (_user.Observe(reported))
        {
            case PushAction.Login:
                OneSignal.Login(_user.Linked!);
                break;
            case PushAction.Logout:
                OneSignal.Logout();
                break;
        }
        // In a test build too, which links no one: a tester's device can
        // still receive a message sent to it from the OneSignal dashboard.
        if (_user.SignedIn)
            await AskPermissionAsync();
    }

    /// <summary>
    /// Asked once per app run, when a user is first seen signed in: the login
    /// page is no place to ask, and a visitor gets no notifications. Never
    /// sends anyone to Settings: a refusal stands (Android shows the prompt at
    /// most twice, iOS once, either way).
    /// </summary>
    private static async Task AskPermissionAsync()
    {
        if (_permissionAsked)
            return;
        _permissionAsked = true;
        try
        {
            if (!OneSignal.Notifications.Permission)
                await OneSignal.Notifications.RequestPermissionAsync(false);
        }
        catch (Exception)
        {
            // No prompt this run; the next run asks again.
        }
    }
}

using Foundation;
using LFImovida.Mobile.Core;
using LFImovida.Mobile.Services;
using UIKit;

namespace LFImovida.Mobile;

[Register("AppDelegate")]
public class AppDelegate : MauiUIApplicationDelegate
{
	protected override MauiApp CreateMauiApp() => MauiProgram.CreateMauiApp();

	public override bool FinishedLaunching(UIApplication application, NSDictionary? launchOptions)
	{
		// The app exists already: MAUI builds it in WillFinishLaunching.
		PushNotifications.Initialize(IPlatformApplication.Current!.Services.GetRequiredService<AppConfig>());
		return base.FinishedLaunching(application, launchOptions);
	}
}

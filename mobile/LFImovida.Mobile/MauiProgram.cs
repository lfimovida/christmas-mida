using LFImovida.Mobile.Core;
using LFImovida.Mobile.Services;
using Microsoft.Maui.LifecycleEvents;

namespace LFImovida.Mobile;

public static class MauiProgram
{
	public static MauiApp CreateMauiApp()
	{
		var config = AppConfig.FromAssembly(typeof(MauiProgram).Assembly);

		// Files opened in an earlier session (ID cards, FINEs) do not outlive it.
		DownloadBridge.ClearDownloads();
		WebViewPlatform.Configure(config);

		var builder = MauiApp.CreateBuilder();
		builder
			.UseMauiApp<App>()
			.ConfigureLifecycleEvents(events =>
			{
#if IOS
				// Universal Links (apple-app-site-association on the site).
				events.AddiOS(ios => ios.ContinueUserActivity((application, activity, completion) =>
				{
					if (activity.ActivityType != Foundation.NSUserActivityType.BrowsingWeb)
						return false;
					DeepLinks.Receive(activity.WebPageUrl?.AbsoluteString);
					return true;
				}));
#endif
			});

		builder.Services.AddSingleton(config);
		return builder.Build();
	}
}

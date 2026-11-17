using Android.App;
using Android.Content;
using Android.Content.PM;
using Android.OS;
using LFImovida.Mobile.Services;

namespace LFImovida.Mobile;

// SingleTask: a link opened from another app reuses the running web view
// instead of stacking a second one on the caller's task. Empty task affinity:
// no other app can place its activity in our task (task hijacking, Android < 11).
[Activity(Theme = "@style/Maui.SplashTheme", MainLauncher = true, LaunchMode = LaunchMode.SingleTask, TaskAffinity = "",
	ConfigurationChanges = ConfigChanges.ScreenSize | ConfigChanges.Orientation | ConfigChanges.UiMode
		| ConfigChanges.ScreenLayout | ConfigChanges.SmallestScreenSize | ConfigChanges.Density)]
// App Links: verified against https://lfimovida.pt/.well-known/assetlinks.json.
[IntentFilter(new[] { Intent.ActionView },
	Categories = new[] { Intent.CategoryDefault, Intent.CategoryBrowsable },
	DataScheme = "https", DataHost = "lfimovida.pt", AutoVerify = true)]
public class MainActivity : MauiAppCompatActivity
{
	protected override void OnCreate(Bundle? savedInstanceState)
	{
		base.OnCreate(savedInstanceState);
		Receive(Intent);
	}

	protected override void OnNewIntent(Intent? intent)
	{
		base.OnNewIntent(intent);
		Receive(intent);
	}

	private static void Receive(Intent? intent)
	{
		if (intent?.Action == Intent.ActionView)
			DeepLinks.Receive(intent.DataString);
	}
}

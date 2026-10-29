using Android.App;
using Android.Runtime;
using LFImovida.Mobile.Core;
using LFImovida.Mobile.Services;

namespace LFImovida.Mobile;

[Application]
public class MainApplication : MauiApplication
{
	public MainApplication(IntPtr handle, JniHandleOwnership ownership)
		: base(handle, ownership)
	{
	}

	protected override MauiApp CreateMauiApp() => MauiProgram.CreateMauiApp();

	public override void OnCreate()
	{
		base.OnCreate();
		PushNotifications.Initialize(IPlatformApplication.Current!.Services.GetRequiredService<AppConfig>());
	}
}

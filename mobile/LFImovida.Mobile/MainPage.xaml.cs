using LFImovida.Mobile.Core;
using LFImovida.Mobile.Services;

namespace LFImovida.Mobile;

public partial class MainPage : ContentPage
{
	private readonly AppConfig _config;
	private readonly DownloadBridge _downloads = new();
	private string _lastUrl;

	public MainPage(AppConfig config)
	{
		InitializeComponent();
		_config = config;
		_lastUrl = config.StartUri.ToString();

		Browser.Navigating += OnNavigating;
		Browser.Navigated += OnNavigated;
		WebViewPlatform.FileRequested += url =>
			MainThread.BeginInvokeOnMainThread(() => _ = _downloads.RequestAsync(Browser, url));

		var pending = DeepLinks.Attach(url => MainThread.BeginInvokeOnMainThread(() => OpenDeepLink(url)));
		Load(pending is not null && NavigationPolicy.Decide(_config, pending) == NavigationDecision.Load
			? pending
			: _lastUrl);
	}

	private void Load(string url)
	{
		_lastUrl = url;
		Failure.IsVisible = false;
		Loading.IsVisible = true;
		Browser.Source = url;
	}

	/// <summary>
	/// A link to our own site loads in the app. Anything else is ignored:
	/// handing it to the OS could route it straight back here (a test build
	/// receiving a production link would loop).
	/// </summary>
	private void OpenDeepLink(string url)
	{
		if (NavigationPolicy.Decide(_config, url) == NavigationDecision.Load)
			Load(url);
	}

	private void OnNavigating(object? sender, WebNavigatingEventArgs e)
	{
		switch (NavigationPolicy.Decide(_config, e.Url))
		{
			case NavigationDecision.Load:
				return;

			case NavigationDecision.Download:
				e.Cancel = true;
				var signal = new Uri(e.Url);
				if (_downloads.IsOwnSignal(signal) && NavigationPolicy.DownloadId(signal) is { } id)
					_ = ReceiveAsync(id);
				return;

			case NavigationDecision.Session:
				e.Cancel = true;
				if (_downloads.IsOwnSignal(new Uri(e.Url)))
					_ = SyncPushUserAsync();
				return;

			case NavigationDecision.OpenExternally:
				e.Cancel = true;
				_ = OpenExternallyAsync(e.Url);
				return;

			default:
				e.Cancel = true;
				return;
		}
	}

	private async void OnNavigated(object? sender, WebNavigatedEventArgs e)
	{
		switch (e.Result)
		{
			case WebNavigationResult.Success:
				Loading.IsVisible = false;
				Failure.IsVisible = false;
				try
				{
					await _downloads.InjectAsync(Browser);
				}
				catch (Exception)
				{
					// Without the script only in-page downloads and the
					// push sign-in stop working.
				}
				await SyncPushUserAsync();
				break;

			case WebNavigationResult.Failure or WebNavigationResult.Timeout
				when NavigationPolicy.Decide(_config, e.Url) == NavigationDecision.Load:
				_lastUrl = e.Url;
				Loading.IsVisible = false;
				Failure.IsVisible = true;
				break;

			default:
				// Cancelled (external link, download signal) or a failing
				// resource of another site: the page stays as it is.
				Loading.IsVisible = false;
				break;
		}
	}

	private async Task ReceiveAsync(string id)
	{
		try
		{
			await _downloads.ReceiveAsync(Browser, id);
		}
		catch (Exception)
		{
			await DisplayAlertAsync("Grupo L&F", "Não foi possível abrir o ficheiro.", "OK");
		}
	}

	private async Task SyncPushUserAsync()
	{
		try
		{
			await PushNotifications.SyncUserAsync(Browser);
		}
		catch (Exception)
		{
			// The next page load or sign-in tries again.
		}
	}

	private static async Task OpenExternallyAsync(string url)
	{
		try
		{
			await Launcher.Default.OpenAsync(new Uri(url));
		}
		catch (Exception)
		{
			// No app for this link (e.g. no e-mail client): nothing to do.
		}
	}

	private void OnRetryClicked(object? sender, EventArgs e) => Load(_lastUrl);

	protected override bool OnBackButtonPressed()
	{
		if (Browser.CanGoBack)
		{
			Browser.GoBack();
			return true;
		}
		return base.OnBackButtonPressed();
	}
}

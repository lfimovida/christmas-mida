using Android.Webkit;
using LFImovida.Mobile.Core;
using Microsoft.Maui.Handlers;
using Microsoft.Maui.Platform;
using AWebView = Android.Webkit.WebView;

namespace LFImovida.Mobile;

public static partial class WebViewPlatform
{
	static partial void ConfigurePlatform(AppConfig config)
	{
#if !DEBUG
		AWebView.SetWebContentsDebuggingEnabled(false);
#endif
		WebViewHandler.Mapper.ModifyMapping("WebViewClient", (handler, view, _) =>
			handler.PlatformView.SetWebViewClient(new LfWebViewClient((WebViewHandler)handler)));

		WebViewHandler.Mapper.ModifyMapping("WebChromeClient", (handler, view, _) =>
			handler.PlatformView.SetWebChromeClient(new LfWebChromeClient(handler, config)));

		WebViewHandler.Mapper.AppendToMapping("LfHardening", (handler, view) =>
		{
			var settings = handler.PlatformView.Settings;
			// No local files: a page can never read the app's storage.
			settings.AllowFileAccess = false;
			settings.AllowContentAccess = false;
#pragma warning disable CA1422, CS0618 // obsolete, still honoured below API 30
			settings.AllowFileAccessFromFileURLs = false;
			settings.AllowUniversalAccessFromFileURLs = false;
#pragma warning restore CA1422, CS0618
			settings.MixedContentMode = MixedContentHandling.NeverAllow;
			settings.SetGeolocationEnabled(false);
			// target=_blank / window.open load in this web view, through the
			// same navigation rules, instead of opening a second window.
			settings.SetSupportMultipleWindows(false);
			settings.JavaScriptCanOpenWindowsAutomatically = false;
			if (OperatingSystem.IsAndroidVersionAtLeast(26))
				settings.SafeBrowsingEnabled = true;

			handler.PlatformView.SetDownloadListener(new LfDownloadListener(config));
		});
	}

	/// <summary>
	/// Top-level navigations go through MAUI's Navigating event (MainPage).
	/// Sub-frames are held here to <see cref="NavigationPolicy.AllowsSubframe"/>.
	/// </summary>
	private sealed class LfWebViewClient(WebViewHandler handler) : MauiWebViewClient(handler)
	{
		public override bool ShouldOverrideUrlLoading(AWebView? view, IWebResourceRequest? request)
		{
			if (request is { IsForMainFrame: false })
				return !NavigationPolicy.AllowsSubframe(request.Url?.ToString());
			return base.ShouldOverrideUrlLoading(view, request);
		}
	}

	/// <summary>
	/// A navigation the web view cannot display (a PDF, a file) ends here,
	/// from any frame (Android does not say which). Only our own https URLs
	/// and blobs our own origin created are fetched, by the page, and the
	/// same URL at most once every few seconds.
	/// </summary>
	private sealed class LfDownloadListener(AppConfig config) : Java.Lang.Object, IDownloadListener
	{
		private string? _last;
		private DateTime _lastAt;

		public void OnDownloadStart(string? url, string? userAgent, string? contentDisposition, string? mimetype, long contentLength)
		{
			if (url is null)
				return;
			var own = url.StartsWith("blob:", StringComparison.Ordinal)
				? NavigationPolicy.Decide(config, url[5..]) == NavigationDecision.Load
				: NavigationPolicy.Decide(config, url) == NavigationDecision.Load;
			if (!own || (url == _last && DateTime.UtcNow - _lastAt < TimeSpan.FromSeconds(5)))
				return;
			_last = url;
			_lastAt = DateTime.UtcNow;
			RaiseFileRequested(url);
		}
	}

	private sealed class LfWebChromeClient(IWebViewHandler handler, AppConfig config) : MauiWebChromeClient(handler)
	{
		private const string TakePhotoOption = "Tirar fotografia";
		private const string ChooseFileOption = "Escolher ficheiro";

		private static readonly string[] ImageExtensions = [".jpg", ".jpeg", ".png", ".webp", ".gif", ".heic"];

		/// <summary>
		/// MAUI opens the file picker. When the field takes images, offer the
		/// camera first (CC, property photos); capture="..." goes straight to it.
		/// </summary>
		public override bool OnShowFileChooser(AWebView? webView, IValueCallback? filePathCallback, FileChooserParams? fileChooserParams)
		{
			if (filePathCallback is null || fileChooserParams is null
				|| !AcceptsImages(fileChooserParams.GetAcceptTypes()) || !MediaPicker.Default.IsCaptureSupported)
				return base.OnShowFileChooser(webView, filePathCallback, fileChooserParams);

			MainThread.BeginInvokeOnMainThread(() => _ = ChooseAsync(webView, filePathCallback, fileChooserParams));
			return true;
		}

		// The callback must be answered exactly once (null = cancelled), or the
		// page's file inputs stop opening until it reloads.
		private async Task ChooseAsync(AWebView? webView, IValueCallback callback, FileChooserParams parameters)
		{
			try
			{
				var page = Application.Current?.Windows.FirstOrDefault()?.Page;
				var choice = parameters.IsCaptureEnabled ? TakePhotoOption
					: page is null ? ChooseFileOption
					: await page.DisplayActionSheetAsync("Anexar", "Cancelar", null, TakePhotoOption, ChooseFileOption);

				if (choice == ChooseFileOption)
				{
					if (!base.OnShowFileChooser(webView, callback, parameters))
						callback.OnReceiveValue(null);
					return;
				}
				if (choice != TakePhotoOption)
				{
					callback.OnReceiveValue(null);
					return;
				}

				var photo = await MediaPicker.Default.CapturePhotoAsync();
				if (photo is null)
				{
					callback.OnReceiveValue(null);
					return;
				}
				// Into our own folder, which the next app start empties
				// (MediaPicker's own folder is never cleaned).
				Directory.CreateDirectory(Services.DownloadBridge.CapturesDirectory);
				var path = Path.Combine(Services.DownloadBridge.CapturesDirectory, Path.GetFileName(photo.FullPath));
				File.Move(photo.FullPath, path, overwrite: true);
				callback.OnReceiveValue(new Android.Net.Uri[] { Android.Net.Uri.FromFile(new Java.IO.File(path))! });
			}
			catch (Exception)
			{
				callback.OnReceiveValue(null);
			}
		}

		private static bool AcceptsImages(string[]? accept)
		{
			var types = (accept ?? []).SelectMany(a => a.Split(','))
				.Select(a => a.Trim().ToLowerInvariant()).Where(a => a.Length > 0).ToList();
			return types.Count == 0
				|| types.Any(t => t.StartsWith("image/", StringComparison.Ordinal) || ImageExtensions.Contains(t));
		}

		/// <summary>
		/// getUserMedia (Mida's voice): the microphone only, only for our own
		/// origin, and only after the user grants the Android permission.
		/// </summary>
		public override void OnPermissionRequest(PermissionRequest? request)
		{
			if (request is null)
				return;

			var resources = request.GetResources() ?? [];
			if (resources.Length == 0
				|| resources.Any(r => r != PermissionRequest.ResourceAudioCapture)
				|| NavigationPolicy.Decide(config, request.Origin?.ToString()) != NavigationDecision.Load)
			{
				request.Deny();
				return;
			}

			MainThread.BeginInvokeOnMainThread(async () =>
			{
				try
				{
					var status = await Permissions.RequestAsync<Permissions.Microphone>();
					if (status == PermissionStatus.Granted)
						request.Grant([PermissionRequest.ResourceAudioCapture]);
					else
						request.Deny();
				}
				catch (Exception)
				{
					request.Deny();
				}
			});
		}

		public override void OnGeolocationPermissionsShowPrompt(string? origin, GeolocationPermissions.ICallback? callback) =>
			callback?.Invoke(origin, false, false);
	}
}

using LFImovida.Mobile.Core;

namespace LFImovida.Mobile;

/// <summary>
/// Web view settings that MAUI does not expose: navigation rules for
/// sub-frames and new windows, file uploads with the camera, downloads, and
/// the hardening of the platform web view. Each platform implements
/// <see cref="ConfigurePlatform"/> in Platforms/&lt;platform&gt;/.
/// </summary>
public static partial class WebViewPlatform
{
	/// <summary>
	/// Raised when the platform web view turns a navigation into a download
	/// (Android: a PDF opened in the main frame or a preview frame). The page
	/// fetches the file itself; see <see cref="Services.DownloadBridge"/>.
	/// </summary>
	public static event Action<string>? FileRequested;

	public static void Configure(AppConfig config) => ConfigurePlatform(config);

	internal static void RaiseFileRequested(string url) => FileRequested?.Invoke(url);

	static partial void ConfigurePlatform(AppConfig config);
}

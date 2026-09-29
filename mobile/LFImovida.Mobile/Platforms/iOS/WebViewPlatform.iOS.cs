using LFImovida.Mobile.Core;
using Microsoft.Maui.Handlers;
using Microsoft.Maui.Platform;
using WebKit;

namespace LFImovida.Mobile;

public static partial class WebViewPlatform
{
	static partial void ConfigurePlatform(AppConfig config)
	{
		// Runs after MAUI's own mappings, so these delegates replace MAUI's
		// (they subclass them and keep their behaviour).
		WebViewHandler.Mapper.AppendToMapping("LfNavigation", (handler, view) =>
		{
			var webView = handler.PlatformView;
			webView.NavigationDelegate = new LfNavigationDelegate(handler, config);
			webView.UIDelegate = new LfUIDelegate(handler, config);
			// iOS has no back button: swipe from the edge goes back.
			webView.AllowsBackForwardNavigationGestures = true;
		});
	}

	/// <summary>
	/// Top-level navigations go through MAUI's Navigating event (MainPage).
	/// WebKit also asks about every sub-frame, which MAUI would pass on as if
	/// it were the page: a hidden third-party frame would open Safari. Hold
	/// sub-frames to <see cref="NavigationPolicy.AllowsSubframe"/> here instead,
	/// and let a sub-frame move the page (target=_top, _blank) only to our own
	/// site, never outside the app.
	/// </summary>
	private sealed class LfNavigationDelegate(IWebViewHandler handler, AppConfig config) : MauiWebViewNavigationDelegate(handler)
	{
		public override void DecidePolicy(WKWebView webView, WKNavigationAction navigationAction, Action<WKNavigationActionPolicy> decisionHandler)
		{
			var url = navigationAction.Request.Url?.AbsoluteString;
			var target = navigationAction.TargetFrame;
			if (target is not null && !target.MainFrame)
			{
				decisionHandler(NavigationPolicy.AllowsSubframe(url) ? WKNavigationActionPolicy.Allow : WKNavigationActionPolicy.Cancel);
				return;
			}
			if (FromSubframe(navigationAction) && NavigationPolicy.Decide(config, url) != NavigationDecision.Load)
			{
				decisionHandler(WKNavigationActionPolicy.Cancel);
				return;
			}
			base.DecidePolicy(webView, navigationAction, decisionHandler);
		}
	}

	private static bool FromSubframe(WKNavigationAction action) => action.SourceFrame is { MainFrame: false };

	/// <summary>
	/// target=_blank / window.open: WKWebView does nothing unless the UI
	/// delegate creates a window. Our own pages load in this web view (PDFs
	/// display inline; swipe back returns); another site opens in the
	/// browser, unless a sub-frame asked for it.
	/// </summary>
	private sealed class LfUIDelegate(IWebViewHandler handler, AppConfig config) : MauiWebViewUIDelegate(handler)
	{
		public override WKWebView? CreateWebView(WKWebView webView, WKWebViewConfiguration configuration,
			WKNavigationAction navigationAction, WKWindowFeatures windowFeatures)
		{
			var url = navigationAction.Request.Url?.AbsoluteString;
			switch (NavigationPolicy.Decide(config, url))
			{
				case NavigationDecision.Load:
					webView.LoadRequest(navigationAction.Request);
					break;
				case NavigationDecision.OpenExternally when !FromSubframe(navigationAction):
					_ = Launcher.Default.OpenAsync(new Uri(url!));
					break;
			}
			return null;
		}
	}
}

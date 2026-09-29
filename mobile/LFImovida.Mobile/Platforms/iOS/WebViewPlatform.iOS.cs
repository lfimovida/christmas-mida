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
			webView.NavigationDelegate = new LfNavigationDelegate(handler);
			webView.UIDelegate = new LfUIDelegate(handler, config);
			// iOS has no back button: swipe from the edge goes back.
			webView.AllowsBackForwardNavigationGestures = true;
		});
	}

	/// <summary>
	/// Top-level navigations go through MAUI's Navigating event (MainPage).
	/// WebKit also asks about every sub-frame, which MAUI would pass on as if
	/// it were the page: a hidden third-party frame would open Safari. Hold
	/// sub-frames to <see cref="NavigationPolicy.AllowsSubframe"/> here instead.
	/// </summary>
	private sealed class LfNavigationDelegate(IWebViewHandler handler) : MauiWebViewNavigationDelegate(handler)
	{
		public override void DecidePolicy(WKWebView webView, WKNavigationAction navigationAction, Action<WKNavigationActionPolicy> decisionHandler)
		{
			var frame = navigationAction.TargetFrame;
			if (frame is not null && !frame.MainFrame)
			{
				decisionHandler(NavigationPolicy.AllowsSubframe(navigationAction.Request.Url?.AbsoluteString)
					? WKNavigationActionPolicy.Allow
					: WKNavigationActionPolicy.Cancel);
				return;
			}
			base.DecidePolicy(webView, navigationAction, decisionHandler);
		}
	}

	/// <summary>
	/// target=_blank / window.open: WKWebView does nothing unless the UI
	/// delegate creates a window. Our own pages load in this web view (PDFs
	/// display inline; swipe back returns), other sites were already sent to
	/// the browser by the Navigating event.
	/// </summary>
	private sealed class LfUIDelegate(IWebViewHandler handler, AppConfig config) : MauiWebViewUIDelegate(handler)
	{
		public override WKWebView? CreateWebView(WKWebView webView, WKWebViewConfiguration configuration,
			WKNavigationAction navigationAction, WKWindowFeatures windowFeatures)
		{
			if (NavigationPolicy.Decide(config, navigationAction.Request.Url?.AbsoluteString) == NavigationDecision.Load)
				webView.LoadRequest(navigationAction.Request);
			return null;
		}
	}
}

using LFImovida.Mobile.Core;

namespace LFImovida.Mobile;

public partial class App : Application
{
	private readonly AppConfig _config;

	public App(AppConfig config)
	{
		InitializeComponent();
		_config = config;
	}

	protected override Window CreateWindow(IActivationState? activationState) => new(new MainPage(_config));
}

<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Anular subscrição - LF Seguros</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; margin: 0; padding: 30px;">
    <div style="max-width: 560px; margin: 60px auto; background: #fff; border-radius: 12px; padding: 40px; text-align: center;">
        <div style="margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="LF Seguros" style="height: 48px;">
        </div>
        <h1 style="color: #1d4ed8; font-size: 22px; margin-bottom: 12px;">Anular subscrição</h1>
        <p style="color: #333; font-size: 15px;">
            Carregue no botão para deixar de receber as nossas comunicações de
            marketing no endereço <strong>{{ $email ?? '' }}</strong>.
        </p>
        <form method="POST" action="{{ route('marketing.unsubscribe', ['token' => $token]) }}" style="margin-top: 28px;">
            {{ csrf_field() }}
            <button type="submit"
                    style="background-color: #b91c1c; color: #fff; border: none; padding: 14px 28px; border-radius: 9999px; font-weight: bold; font-size: 15px; cursor: pointer;">
                Anular subscrição
            </button>
        </form>
    </div>
</body>
</html>

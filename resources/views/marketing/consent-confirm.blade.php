<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Confirmar subscrição - LF Seguros</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; margin: 0; padding: 30px;">
    <div style="max-width: 560px; margin: 60px auto; background: #fff; border-radius: 12px; padding: 40px; text-align: center;">
        <div style="margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="LF Seguros" style="height: 48px;">
        </div>
        <h1 style="color: #1d4ed8; font-size: 22px; margin-bottom: 12px;">Confirmar subscrição</h1>
        <p style="color: #333; font-size: 15px;">
            Carregue no botão para confirmar que <strong>{{ $email ?? '' }}</strong> quer
            receber as nossas comunicações de marketing. A subscrição só fica ativa
            depois desta confirmação.
        </p>
        <form method="POST" action="{{ route('marketing.confirm', ['token' => $token]) }}" style="margin-top: 28px;">
            {{ csrf_field() }}
            <button type="submit"
                    style="background-color: #1d4ed8; color: #fff; border: none; padding: 14px 28px; border-radius: 9999px; font-weight: bold; font-size: 15px; cursor: pointer;">
                Confirmar subscrição
            </button>
        </form>
        <p style="color: #888; font-size: 12px; margin-top: 24px;">
            Se não foi o próprio a pedir esta subscrição, ignore esta página — sem
            a confirmação, não enviaremos qualquer comunicação de marketing.
        </p>
    </div>
</body>
</html>

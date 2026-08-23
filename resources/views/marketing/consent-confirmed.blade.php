<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Subscrição confirmada - LF Seguros</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; margin: 0; padding: 30px;">
    <div style="max-width: 560px; margin: 60px auto; background: #fff; border-radius: 12px; padding: 40px; text-align: center;">
        <div style="margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="LF Seguros" style="height: 48px;">
        </div>
        <h1 style="color: #16a34a; font-size: 22px; margin-bottom: 12px;">Subscrição confirmada</h1>
        <p style="color: #333; font-size: 15px;">
            Obrigado. O endereço <strong>{{ $email ?? '' }}</strong> está agora
            subscrito para receber as nossas comunicações de marketing.
        </p>
        <p style="color: #666; font-size: 13px; margin-top: 24px;">
            Pode retirar o consentimento a qualquer momento
            @if(!empty($unsubscribe_url))
                através <a href="{{ $unsubscribe_url }}" style="color: #1d4ed8;">deste link</a>
            @endif
            ou em qualquer comunicação que lhe enviemos.
        </p>
    </div>
</body>
</html>

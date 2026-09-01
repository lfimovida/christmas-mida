<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Ligação inválida - LF Seguros</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; margin: 0; padding: 30px;">
    <div style="max-width: 560px; margin: 60px auto; background: #fff; border-radius: 12px; padding: 40px; text-align: center;">
        <div style="margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="LF Seguros" style="height: 48px;">
        </div>
        <h1 style="color: #b91c1c; font-size: 22px; margin-bottom: 12px;">Ligação inválida</h1>
        @if(($reason ?? null) === 'withdrawn')
            <p style="color: #333; font-size: 15px;">
                Este endereço já tinha anulado a subscrição, por isso a
                confirmação não foi aplicada. Não receberá comunicações de
                marketing.
            </p>
        @elseif(($reason ?? null) === 'expired')
            <p style="color: #333; font-size: 15px;">
                Esta ligação de confirmação expirou. Se ainda pretende subscrever
                as nossas comunicações, volte a submeter o formulário no nosso
                website para receber uma nova confirmação.
            </p>
        @else
            <p style="color: #333; font-size: 15px;">
                Esta ligação não é válida ou já expirou. Se pretende gerir as suas
                comunicações, utilize o link presente numa mensagem que lhe tenhamos
                enviado.
            </p>
        @endif
    </div>
</body>
</html>

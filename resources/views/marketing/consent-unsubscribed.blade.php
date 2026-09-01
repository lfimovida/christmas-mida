<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Subscrição anulada - LF Seguros</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; margin: 0; padding: 30px;">
    <div style="max-width: 560px; margin: 60px auto; background: #fff; border-radius: 12px; padding: 40px; text-align: center;">
        <div style="margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="LF Seguros" style="height: 48px;">
        </div>
        <h1 style="color: #1d4ed8; font-size: 22px; margin-bottom: 12px;">Subscrição anulada</h1>
        <p style="color: #333; font-size: 15px;">
            O endereço <strong>{{ $email ?? '' }}</strong> foi removido das nossas
            comunicações de marketing. Não voltará a receber estas mensagens.
        </p>
        <p style="color: #666; font-size: 13px; margin-top: 24px;">
            Se mudar de ideias e quiser voltar a receber as nossas comunicações,
            escreva-nos para <a href="mailto:geral@lfimovida.pt" style="color: #1d4ed8;">geral@lfimovida.pt</a>.
        </p>
    </div>
</body>
</html>

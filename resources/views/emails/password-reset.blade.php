<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Redefinir Password</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Olá {{ $user->name ?? 'there' }},</h2>

        <p>Recebemos um pedido para dar reset à sua password.</p>

        <p style="text-align: center; margin: 30px 0;">
            <a href="{{ $url }}" style="background-color: #00A4DF; color: white; padding: 12px 20px; text-decoration: none; border-radius: 5px;">Redefinir Password</a>
        </p>

        <p style="margin-top: 40px; color: #333">Este link irá expirar em 60 minutos.
        </p>

        <p>Se você não solicitou a redefinição de senha, nenhuma ação adicional é necessária.</p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">Se você estiver com dificuldade para clicar no botão 'Redefinir Senha', copie e cole a URL abaixo no seu navegador: <a target="_blank" href={{ $url }}>{{ $url }}</a></p>
    </div>
</body>
</html>


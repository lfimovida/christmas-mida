<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Bem-vindo(a) à Academia</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Bem-vindo(a) à Academia!</h2>

        <p>Olá {{ $data['user_name'] ?? 'Formando' }},</p>

        <p>A sua inscrição na Academia foi concluída com sucesso. A partir de agora pode aceder à plataforma para acompanhar a sua formação, os seus testes de avaliação e o seu calendário.</p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ route('academy.trainee.progress') }}"
               style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                Aceder à Academia
            </a>
        </div>

        <p style="margin-top: 20px; color: #333;">
            Bons estudos!<br>
            A Equipa da Academia
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Novo Utilizador Registado</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Novo Utilizador Registado</h2>

        <p>Foi registado um novo membro da equipa no sistema.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(isset($data['user_name']))
            <p style="margin: 10px 0;"><strong>Nome:</strong> {{ $data['user_name'] }}</p>
            @endif
            @if(isset($data['user_email']))
            <p style="margin: 10px 0;"><strong>Email:</strong> {{ $data['user_email'] }}</p>
            @endif
            @if(isset($data['role']))
            <p style="margin: 10px 0;"><strong>Função:</strong> {{ $data['role'] }}</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de gestão de utilizadores.
        </p>
    </div>
</body>
</html>






<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Nova Mensagem de Contacto</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Nova Mensagem de Contacto</h2>

        <p>Recebeu uma nova mensagem através do formulário de contacto da página "Sobre Nós".</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Dados do Contacto:</h3>
            <p style="margin: 10px 0;"><strong>Nome:</strong> {{ $data['name'] ?? 'N/A' }}</p>
            <p style="margin: 10px 0;"><strong>Email:</strong> {{ $data['email'] ?? 'N/A' }}</p>
            <p style="margin: 10px 0;"><strong>Contacto Telefónico:</strong> {{ $data['phone'] ?? 'N/A' }}</p>
            <p style="margin: 10px 0;"><strong>Mensagem:</strong></p>
            <p style="margin: 10px 0; padding: 10px; background-color: #fff; border-left: 3px solid #00A4DF; white-space: pre-wrap;">{{ $data['message'] ?? 'N/A' }}</p>
        </div>

        <p style="margin-top: 30px; color: #333;">
            Por favor, entre em contacto com esta pessoa o mais breve possível.
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de contacto.
        </p>
    </div>
</body>
</html>






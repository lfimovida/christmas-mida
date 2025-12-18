<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Candidatura Recebida - LF Imovida</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">A sua candidatura foi recebida!</h2>

        <p>Olá <strong>{{ $data['nomeCompleto'] ?? '' }}</strong>,</p>

        <p>Obrigado pelo seu interesse em fazer parte da nossa equipa.</p>

        <p>A sua candidatura foi recebida com sucesso e será analisada pela nossa equipa da Academia. 
        Iremos entrar em contacto consigo brevemente para dar seguimento ao processo.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes da Candidatura:</h3>
            <p style="margin: 10px 0;"><strong>Nome:</strong> {{ $data['nomeCompleto'] ?? 'N/A' }}</p>
            <p style="margin: 10px 0;"><strong>Email:</strong> {{ $data['email'] ?? 'N/A' }}</p>
            <p style="margin: 10px 0;"><strong>Contacto:</strong> {{ $data['contacto'] ?? 'N/A' }}</p>
            <p style="margin: 10px 0;"><strong>Data de Submissão:</strong> {{ $data['submitted_at'] ?? now()->format('d/m/Y H:i') }}</p>
        </div>

        <p style="margin-top: 30px; color: #333;">
            Enquanto aguarda o nosso contacto, fique à vontade para visitar o nosso website e conhecer mais sobre a nossa empresa.
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor não responda a este email.
        </p>
    </div>
</body>
</html>





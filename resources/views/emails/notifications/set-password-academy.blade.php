<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Bem-vindo à Academia - Defina a sua Password</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Bem-vindo(a) à Academia LF Seguros, {{ $user->name ?? '' }}!</h2>

        <p>Parabéns! A sua candidatura foi aprovada e agora faz parte da nossa Academia de Formação.</p>

        <p>Para aceder à plataforma e começar a sua formação, precisa de definir a sua password de acesso. Clique no botão abaixo:</p>

        <p style="text-align: center; margin: 30px 0;">
            <a href="{{ $url }}" style="background-color: #00A4DF; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">Definir Password</a>
        </p>

        <div style="background-color: #f0f7ff; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
            <p style="margin: 0; color: #1e40af; font-size: 14px;">
                <strong>Email de acesso:</strong> {{ $user->email }}
            </p>
        </div>

        <div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
            <p style="margin: 0 0 10px 0; color: #065f46; font-weight: bold;">O que esperar:</p>
            <ul style="margin: 0; padding-left: 20px; color: #065f46; font-size: 14px;">
                <li>Acesso ao seu calendário de formação</li>
                <li>Materiais e documentos de apoio</li>
                <li>Testes de avaliação e avaliações</li>
                <li>Acompanhamento do seu progresso</li>
            </ul>
        </div>

        <p style="margin-top: 30px; color: #666; font-size: 14px;">
            Este link irá expirar em <strong>60 minutos</strong>. Após esse período, poderá utilizar a funcionalidade "Esqueci a Password" na página de login.
        </p>

        <p style="color: #333;">
            Desejamos-lhe uma excelente formação!<br>
            A Equipa da Academia
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Se estiver com dificuldade para clicar no botão, copie e cole a URL abaixo no seu navegador:<br>
            <a target="_blank" href="{{ $url }}" style="color: #00A4DF; word-break: break-all;">{{ $url }}</a>
        </p>

        <p style="font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>


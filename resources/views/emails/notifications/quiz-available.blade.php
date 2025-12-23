<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Novo Teste de Avaliação Disponível</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Novo Teste de Avaliação Disponível!</h2>

        <p>Olá {{ $data['trainee_name'] ?? 'Formando' }},</p>

        <p>Temos um novo teste de avaliação disponível para si na Academia:</p>

        <div style="background-color: #f0f7ff; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
            <h3 style="color: #1e40af; margin-top: 0;">{{ $data['quiz_title'] ?? 'Teste de avaliação' }}</h3>
            @if(!empty($data['quiz_description']))
                <p style="color: #374151; margin: 10px 0;">{{ $data['quiz_description'] }}</p>
            @endif
            <p style="color: #6b7280; margin: 5px 0; font-size: 14px;">
                <strong>Módulo:</strong> {{ $data['module_name'] ?? 'N/A' }}
            </p>
        </div>

        <div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0;">
            <p style="margin: 5px 0;"><strong>Disponível a partir de:</strong> {{ $data['available_from'] ?? 'Agora' }}</p>
            <p style="margin: 5px 0;"><strong>Prazo:</strong> {{ $data['available_until'] ?? 'Sem prazo definido' }}</p>
        </div>

        <p style="margin-top: 30px;">
            Aceda à plataforma para realizar o teste de avaliação:
        </p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['quiz_url'] ?? route('academy.trainee.quizzes') }}" 
               style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                Ver Meus Testes de Avaliação
            </a>
        </div>

        <p style="margin-top: 20px; color: #333;">
            Boa sorte!<br>
            A Equipa da Academia
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>


<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Formando submeteu o teste</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Um formando submeteu o teste</h2>

        <p>Olá,</p>

        <p><strong>{{ $data['trainee_name'] ?? 'Um formando' }}</strong> acabou de submeter o teste de avaliação:</p>

        <div style="background-color: #f0f7ff; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
            <h3 style="color: #1e40af; margin-top: 0;">{{ $data['quiz_title'] ?? 'Teste de avaliação' }}</h3>
            <p style="color: #6b7280; margin: 5px 0; font-size: 14px;">
                <strong>Módulo:</strong> {{ $data['module_name'] ?? 'N/A' }}
            </p>
            <p style="color: #6b7280; margin: 5px 0; font-size: 14px;">
                <strong>Submetido em:</strong> {{ $data['date'] ?? now()->format('d/m/Y') }}
            </p>
        </div>

        @if(!empty($data['attempt_url']))
            <div style="text-align: center; margin: 30px 0;">
                <a href="{{ $data['attempt_url'] }}"
                   style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                    Ver o teste submetido
                </a>
            </div>
        @endif

        <p style="margin-top: 20px; color: #333;">
            A Equipa da Academia
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>

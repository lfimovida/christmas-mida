<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Movido para a próxima formação</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Foi movido para a próxima formação</h2>

        <p>Olá {{ $data['trainee_name'] ?? 'Formando' }},</p>

        <p>
            Registámos a sua falta justificada à formação
            <strong>{{ $data['missed_title'] ?? 'agendada' }}</strong>
            @if(!empty($data['module_name'])) (módulo {{ $data['module_name'] }}) @endif.
            Para não perder este conteúdo, foi automaticamente movido para a próxima formação:
        </p>

        <div style="background-color: #f0f7ff; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
            <h3 style="color: #1e40af; margin-top: 0;">{{ $data['next_title'] ?? 'Próxima formação' }}</h3>
            <p style="color: #6b7280; margin: 5px 0; font-size: 14px;">
                <strong>Data:</strong> {{ $data['next_date'] ?? 'a agendar' }}
            </p>
        </div>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['schedule_url'] ?? route('academy.trainee.schedule') }}"
               style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                Ver o meu calendário
            </a>
        </div>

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

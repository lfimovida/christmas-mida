<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Apólice em Risco</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Apólice em Risco de Cancelamento</h2>

        <p>Uma apólice da sua carteira tem pagamentos pendentes e está em risco de cancelamento.</p>

        <div style="background-color: #fff4f4; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #e57373;">
            <p style="margin: 10px 0;"><strong>Apólice:</strong> {{ $data['policy_number'] ?? 'N/A' }}</p>
            @if(!empty($data['holder_name']))
            <p style="margin: 10px 0;"><strong>Cliente:</strong> {{ $data['holder_name'] }}</p>
            @endif
            @if(!empty($data['status_label']))
            <p style="margin: 10px 0;"><strong>Situação:</strong> {{ $data['status_label'] }}</p>
            @endif
            @if(($data['days_overdue'] ?? 0) > 0)
            <p style="margin: 10px 0;"><strong>Dias em atraso:</strong> {{ $data['days_overdue'] }}</p>
            @endif
            @if(!empty($data['due_date']))
            <p style="margin: 10px 0;"><strong>Vencimento:</strong> {{ $data['due_date'] }}</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de lembretes.
        </p>
    </div>
</body>
</html>

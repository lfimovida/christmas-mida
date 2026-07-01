<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Aniversário de Cliente</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Aniversário de Cliente</h2>

        @if(($data['lead_days'] ?? 0) > 0)
            <p>Faltam <strong>{{ $data['lead_days'] }} dia(s)</strong> para o aniversário de um cliente da sua carteira.</p>
        @else
            <p>Hoje é o aniversário de um cliente da sua carteira. Um bom momento para um contacto de proximidade.</p>
        @endif

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <p style="margin: 10px 0;"><strong>Cliente:</strong> {{ $data['client_name'] ?? 'N/A' }}</p>
            @if(!empty($data['birthday']))
            <p style="margin: 10px 0;"><strong>Aniversário:</strong> {{ $data['birthday'] }}</p>
            @endif
            @if(!empty($data['observed_date']) && ($data['observed_date'] !== ($data['birthday'] ?? null)))
            <p style="margin: 10px 0;"><strong>Lembrete (dia útil):</strong> {{ $data['observed_date'] }}</p>
            @endif
            @if(!empty($data['turning_age']))
            <p style="margin: 10px 0;"><strong>Faz:</strong> {{ $data['turning_age'] }} anos</p>
            @endif
            @if(!empty($data['policies_count']))
            <p style="margin: 10px 0;"><strong>Apólices:</strong> {{ $data['policies_count'] }}</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de lembretes.
        </p>
    </div>
</body>
</html>

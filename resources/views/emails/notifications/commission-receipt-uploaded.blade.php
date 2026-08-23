<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Novo Recibo de Comissão Inserido</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Novo Recibo de Comissão Inserido</h2>

        <p>
            O consultor <strong>{{ $data['consultant_name'] ?? 'N/A' }}</strong>
            @if(!empty($data['agent_code'])) (código {{ $data['agent_code'] }}) @endif
            inseriu o recibo da sua comissão@if(!empty($data['period'])) de <strong>{{ $data['period'] }}</strong>@endif.
        </p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            <p style="margin: 10px 0;"><strong>Consultor:</strong> {{ $data['consultant_name'] ?? 'N/A' }}</p>
            @if(!empty($data['agent_code']))
            <p style="margin: 10px 0;"><strong>Código de agente:</strong> {{ $data['agent_code'] }}</p>
            @endif
            @if(!empty($data['period']))
            <p style="margin: 10px 0;"><strong>Período:</strong> {{ $data['period'] }}</p>
            @endif
            @if(!empty($data['file_name']))
            <p style="margin: 10px 0;"><strong>Ficheiro:</strong> {{ $data['file_name'] }}</p>
            @endif
        </div>

        <div style="text-align: center; margin: 30px 0 10px;">
            <a href="{{ route('commissions.financial') }}" style="display: inline-block; padding: 12px 30px; background-color: #00A4DF; color: #ffffff; font-weight: bold; text-decoration: none; border-radius: 25px;">Ver Comissões</a>
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de comissões.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Financiamento Escriturado</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Financiamento Escriturado</h2>

        <p>Foi criado um novo registo de financiamento após escrituração.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes do Financiamento:</h3>
            @if(isset($data['funding_number']))
            <p style="margin: 10px 0;"><strong>Número do Financiamento:</strong> {{ $data['funding_number'] }}</p>
            @endif
            @if(isset($data['deed_date']))
            <p style="margin: 10px 0;"><strong>Data da Escritura:</strong> {{ \Carbon\Carbon::parse($data['deed_date'])->format('d/m/Y') }}</p>
            @endif
            @if(isset($data['deed_amount']))
            <p style="margin: 10px 0;"><strong>Valor da Escritura:</strong> {{ number_format($data['deed_amount'], 2, ',', '.') }} €</p>
            @endif
            @if(isset($data['proposal_id']))
            <p style="margin: 10px 0;"><strong>ID da Proposta:</strong> #{{ $data['proposal_id'] }}</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de financiamentos.
        </p>
    </div>
</body>
</html>






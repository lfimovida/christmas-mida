<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Comissão Gerada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Comissão Gerada</h2>

        <p>Foram geradas comissões para o período indicado.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(isset($data['month']) && isset($data['year']))
            <p style="margin: 10px 0;"><strong>Período:</strong> {{ $data['month'] }}/{{ $data['year'] }}</p>
            @endif
            @if(isset($data['net_amount']))
            <p style="margin: 10px 0;"><strong>Valor Líquido:</strong> {{ number_format($data['net_amount'], 2, ',', '.') }} €</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de comissões.
        </p>
    </div>
</body>
</html>






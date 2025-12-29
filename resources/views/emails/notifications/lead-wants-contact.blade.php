<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Nova Lead - Cliente Quer Ser Contactado</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Nova Lead - Cliente Quer Ser Contactado</h2>

        <p>Um cliente marcou a opção "Quero ser contactado" numa simulação.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes da Simulação:</h3>
            <p style="margin: 10px 0;"><strong>Tipo:</strong> {{ ucfirst($data['simulation_type'] ?? 'N/A') }}</p>
            @if(isset($data['email']))
            <p style="margin: 10px 0;"><strong>Email:</strong> {{ $data['email'] }}</p>
            @endif
            @if(isset($data['phone']))
            <p style="margin: 10px 0;"><strong>Telefone:</strong> {{ $data['phone'] }}</p>
            @endif
            @if(isset($data['premium_total']))
            <p style="margin: 10px 0;"><strong>Prémio Total:</strong> {{ number_format($data['premium_total'], 2, ',', '.') }} €</p>
            @endif
            @if(isset($data['capital']))
            <p style="margin: 10px 0;"><strong>Capital:</strong> {{ $data['capital'] }}</p>
            @endif
        </div>

        <p style="margin-top: 30px; color: #333; font-weight: bold;">
            ⚠️ Este cliente quer ser contactado! Por favor, entre em contacto o mais breve possível.
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de simulações.
        </p>
    </div>
</body>
</html>






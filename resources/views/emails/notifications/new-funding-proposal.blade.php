<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Nova Proposta de Financiamento</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Nova Proposta de Financiamento</h2>

        <p>Foi criada uma nova proposta de financiamento.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes da Proposta:</h3>
            @if(isset($data['proposal_id']))
            <p style="margin: 10px 0;"><strong>ID da Proposta:</strong> #{{ $data['proposal_id'] }}</p>
            @endif
            @if(isset($data['client_name']))
            <p style="margin: 10px 0;"><strong>Nome do Cliente:</strong> {{ $data['client_name'] }}</p>
            @endif
            @if(isset($data['client_email']))
            <p style="margin: 10px 0;"><strong>Email:</strong> {{ $data['client_email'] }}</p>
            @endif
            @if(isset($data['client_phone']))
            <p style="margin: 10px 0;"><strong>Telefone:</strong> {{ $data['client_phone'] }}</p>
            @endif
            @if(isset($data['requested_capital']))
            <p style="margin: 10px 0;"><strong>Capital Solicitado:</strong> {{ number_format($data['requested_capital'], 2, ',', '.') }} €</p>
            @endif
            @if(isset($data['priority']))
            <p style="margin: 10px 0;"><strong>Prioridade:</strong> {{ ucfirst($data['priority']) }}</p>
            @endif
        </div>

        <p style="margin-top: 30px; color: #333;">
            Por favor, reveja esta proposta no sistema.
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de propostas.
        </p>
    </div>
</body>
</html>






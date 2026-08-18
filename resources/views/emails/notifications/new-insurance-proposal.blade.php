<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Nova Proposta de Seguro</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Nova Proposta de Seguro</h2>

        <p>Foi criada uma nova proposta de seguro.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes da Proposta:</h3>
            @if(!empty($data['proposal_number']) || isset($data['proposal_id']))
            <p style="margin: 10px 0;"><strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}</p>
            @endif
            @if(isset($data['insurance_type']))
            <p style="margin: 10px 0;"><strong>Tipo de Seguro:</strong> {{ $data['insurance_type'] }}</p>
            @endif
            @include('emails.partials.consultant-info', ['paragraph' => true])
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






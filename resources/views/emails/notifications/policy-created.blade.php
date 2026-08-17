<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Nova Apólice Criada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Nova Apólice Criada</h2>

        <p>Foi criada uma nova apólice a partir de uma proposta aprovada.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes da Apólice:</h3>
            @if(isset($data['policy_number']))
            <p style="margin: 10px 0;"><strong>Número da Apólice:</strong> {{ $data['policy_number'] }}</p>
            @endif
            @if(isset($data['base_api']))
            <p style="margin: 10px 0;"><strong>API Base:</strong> {{ number_format($data['base_api'], 2, ',', '.') }} €</p>
            @endif
            @if(isset($data['complementary_api']))
            <p style="margin: 10px 0;"><strong>API Complementar:</strong> {{ number_format($data['complementary_api'], 2, ',', '.') }} €</p>
            @endif
            @if(!empty($data['proposal_number']) || isset($data['proposal_id']))
            <p style="margin: 10px 0;"><strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de apólices.
        </p>
    </div>
</body>
</html>






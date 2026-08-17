<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Estado da Proposta Alterado</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Estado da Proposta Alterado</h2>

        <p>O estado de uma proposta foi alterado.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(!empty($data['proposal_number']) || isset($data['proposal_id']))
            <p style="margin: 10px 0;"><strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}</p>
            @endif
            @if(isset($data['proposal_number']))
            <p style="margin: 10px 0;"><strong>Número da Proposta:</strong> {{ $data['proposal_number'] }}</p>
            @endif
            @if(!empty($data['client_name']))
            <p style="margin: 10px 0;"><strong>Cliente:</strong> {{ $data['client_name'] }}</p>
            @endif
            @if(!empty($data['agent_name']))
            <p style="margin: 10px 0;"><strong>Agente:</strong> {{ $data['agent_name'] }}</p>
            @endif
            @if(isset($data['old_status']))
            <p style="margin: 10px 0;"><strong>Estado Anterior:</strong> {{ $data['old_status'] }}</p>
            @endif
            <p style="margin: 10px 0;"><strong>Novo Estado:</strong> <span style="color: #00A4DF; font-weight: bold;">{{ $data['new_status'] ?? 'N/A' }}</span></p>
            @if(isset($data['notes']) && $data['notes'])
            <p style="margin: 10px 0;"><strong>Notas:</strong></p>
            <p style="margin: 10px 0; padding: 10px; background-color: #fff; border-left: 3px solid #00A4DF; white-space: pre-wrap;">{{ $data['notes'] }}</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de propostas.
        </p>
    </div>
</body>
</html>






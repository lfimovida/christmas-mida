<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Proposta Recusada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Proposta Recusada</h2>

        <p>A proposta @if(!empty($data['proposal_number'])) <strong>{{ $data['proposal_number'] }}</strong> @endif foi <strong style="color: #D0342C;">recusada</strong>.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(!empty($data['proposal_number']) || isset($data['proposal_id']))
            <p style="margin: 10px 0;"><strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}</p>
            @endif
            @if(!empty($data['proposal_number']))
            <p style="margin: 10px 0;"><strong>Número da Proposta:</strong> {{ $data['proposal_number'] }}</p>
            @endif
            @if(!empty($data['agent_name']))
            <p style="margin: 10px 0;"><strong>Agente:</strong> {{ $data['agent_name'] }}</p>
            @endif
            @if(!empty($data['status']))
            <p style="margin: 10px 0;"><strong>Estado:</strong> <span style="color: #D0342C; font-weight: bold;">{{ $data['status'] }}</span></p>
            @endif
            @if(!empty($data['notes']))
            <p style="margin: 10px 0;"><strong>Motivo / Notas:</strong></p>
            <p style="margin: 10px 0; padding: 10px; background-color: #fff; border-left: 3px solid #D0342C; white-space: pre-wrap;">{{ $data['notes'] }}</p>
            @endif
        </div>

        <p>Consulta o detalhe na plataforma para veres o motivo completo e decidires os próximos passos com o cliente.</p>

        @if(isset($data['proposal_id']))
        <div style="text-align: center; margin: 30px 0 10px;">
            <a href="{{ route('proposal.review-insurance-specific', ['id' => $data['proposal_id']]) }}" style="display: inline-block; padding: 12px 30px; background-color: #00A4DF; color: #ffffff; font-weight: bold; text-decoration: none; border-radius: 25px;">Ver Proposta</a>
        </div>
        @endif

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de propostas.
        </p>
    </div>
</body>
</html>

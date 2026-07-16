<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Nova Nota em Processo de Financiamento</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Nova Nota em Processo de Financiamento</h2>

        <p>Foi adicionada uma nova nota num processo de financiamento.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(isset($data['proposal_id']))
            <p style="margin: 10px 0;"><strong>ID do Processo:</strong> #{{ $data['proposal_id'] }}</p>
            @endif
            @if(!empty($data['proposal_number']))
            <p style="margin: 10px 0;"><strong>Número do Processo:</strong> {{ $data['proposal_number'] }}</p>
            @endif
            @if(!empty($data['client_name']))
            <p style="margin: 10px 0;"><strong>Cliente:</strong> {{ $data['client_name'] }}</p>
            @endif
            @include('emails.partials.consultant-info', ['paragraph' => true])
            @if(!empty($data['author_name']))
            <p style="margin: 10px 0;"><strong>Adicionada por:</strong> {{ $data['author_name'] }}</p>
            @endif
        </div>

        @if(!empty($data['note']))
        <div style="background-color: #ffffff; border-left: 4px solid #00A4DF; padding: 15px 20px; margin: 20px 0;">
            <p style="margin: 0 0 8px 0; color: #666; font-size: 13px; text-transform: uppercase; letter-spacing: 0.5px;"><strong>Nota</strong></p>
            <p style="margin: 0; color: #333; white-space: pre-wrap; line-height: 1.5;">{{ $data['note'] }}</p>
        </div>
        @endif

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de processos.
        </p>
    </div>
</body>
</html>

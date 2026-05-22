<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Cliente submeteu documentos</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo-black.svg') }}" alt="Grupo L&amp;F" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Documentos para validação</h2>

        <p>
            O cliente
            @if(!empty($data['client_name']))
                <strong>{{ $data['client_name'] }}</strong>
            @endif
            submeteu a documentação e está a aguardar a vossa validação. Revejam os
            ficheiros no detalhe da proposta e aprovem (ou rejeitem com uma nota explicando
            o que o cliente precisa de corrigir).
        </p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            @if(!empty($data['proposal_id']))
                <p style="margin: 10px 0;"><strong>ID da Proposta:</strong> #{{ $data['proposal_id'] }}</p>
            @endif
            @if(!empty($data['financing_type']))
                <p style="margin: 10px 0;"><strong>Tipo:</strong> {{ $data['financing_type'] }}</p>
            @endif
            @if(!empty($data['submitted_at_formatted']))
                <p style="margin: 10px 0;"><strong>Submetido em:</strong> {{ $data['submitted_at_formatted'] }}</p>
            @endif
            @if(!empty($data['documents_count']))
                <p style="margin: 10px 0;"><strong>Total de ficheiros:</strong> {{ $data['documents_count'] }}</p>
            @endif
        </div>

        <p style="margin-top: 30px;">
            O processo está em <strong>Documentos requisitados</strong> até confirmarem a
            validação no detalhe da proposta. Após a aprovação, o estado passará a
            <strong>Documentos Submetidos</strong> e o cliente será notificado automaticamente.
        </p>

        @if(!empty($data['proposal_detail_url']))
            <div style="text-align: center; margin: 30px 0;">
                <a href="{{ $data['proposal_detail_url'] }}"
                   style="background-color: #1E88E5; color: white; padding: 12px 28px;
                          text-decoration: none; border-radius: 6px; font-weight: bold;
                          display: inline-block;">
                    Ver detalhe da proposta
                </a>
            </div>
        @endif

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente.
        </p>
    </div>
</body>
</html>

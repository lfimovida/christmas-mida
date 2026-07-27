<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Gestor(a) de Crédito do teu processo</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        @if(!empty($data['previous_gc_name']))
            <h2 style="color: #333; font-weight: bold;">O teu processo mudou de Gestor(a) de Crédito</h2>
            <p>
                O processo de crédito abaixo passou a ser acompanhado por
                <strong>{{ $data['gc_name'] ?? 'N/A' }}</strong>. Passa a ser com ela que deves falar sobre este processo.
            </p>
        @else
            <h2 style="color: #333; font-weight: bold;">Já há Gestor(a) de Crédito para o teu processo</h2>
            <p>
                O processo de crédito abaixo já tem Gestor(a) de Crédito atribuída e vai avançar.
                É com ela que deves falar sobre este processo.
            </p>
        @endif

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(!empty($data['proposal_number']))
            <p style="margin: 10px 0;"><strong>Número:</strong> {{ $data['proposal_number'] }}</p>
            @endif
            @if(!empty($data['client_name']))
            <p style="margin: 10px 0;"><strong>Cliente:</strong> {{ $data['client_name'] }}</p>
            @endif
            <p style="margin: 10px 0;"><strong>Gestor(a) de Crédito:</strong> <span style="color: #00A4DF; font-weight: bold;">{{ $data['gc_name'] ?? 'N/A' }}</span></p>
            @if(!empty($data['previous_gc_name']))
            <p style="margin: 10px 0;"><strong>Anterior Gestor(a) de Crédito:</strong> {{ $data['previous_gc_name'] }}</p>
            @endif
            @if(!empty($data['detail_url']))
            <p style="margin: 20px 0 0;">
                <a href="{{ $data['detail_url'] }}" style="background-color: #00A4DF; color: #fff; padding: 10px 18px; border-radius: 6px; text-decoration: none; font-weight: bold;">Abrir processo</a>
            </p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de processos.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Processo à espera de Gestor(a) de Crédito</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Há um processo à espera de Gestor(a) de Crédito</h2>

        <p>
            Entrou um processo de crédito que ainda <strong>não tem Gestor(a) de Crédito atribuída</strong>.
            Podes atribuí-la a partir da página do processo.
        </p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(!empty($data['proposal_number']))
            <p style="margin: 10px 0;"><strong>Número:</strong> {{ $data['proposal_number'] }}</p>
            @endif
            @if(!empty($data['client_name']))
            <p style="margin: 10px 0;"><strong>Cliente:</strong> {{ $data['client_name'] }}</p>
            @endif
            @if(!empty($data['submitted_by_name']))
            <p style="margin: 10px 0;"><strong>Submetido por:</strong> {{ $data['submitted_by_name'] }}</p>
            @endif
            @if(!empty($data['detail_url']))
            <p style="margin: 20px 0 0;">
                <a href="{{ $data['detail_url'] }}" style="background-color: #00A4DF; color: #fff; padding: 10px 18px; border-radius: 6px; text-decoration: none; font-weight: bold;">Atribuir Gestor(a)</a>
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

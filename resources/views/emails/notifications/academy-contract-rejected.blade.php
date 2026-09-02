<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Entrega do contrato rejeitada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Precisamos de uma nova entrega</h2>

        <p>Olá {{ $data['trainee_name'] ?? 'Formando' }},</p>

        <p>A Academia não conseguiu validar a entrega do seu contrato de consultor (contrato assinado + cópia do BI/CC). Motivo:</p>

        <div style="background-color: #fef2f2; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #dc2626;">
            <p style="margin: 0; color: #991b1b;">{{ $data['reason'] ?? 'Sem motivo indicado.' }}</p>
        </div>

        <p>Pode voltar a submeter os documentos na sua área de formando.</p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['contract_url'] ?? route('academy.trainee.contract') }}"
               style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                Voltar a submeter
            </a>
        </div>

        <p style="margin-top: 20px; color: #333;">A Equipa da Academia</p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Contrato pronto para assinar</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Parabéns — concluiu a Academia!</h2>

        <p>Olá {{ $data['trainee_name'] ?? 'Formando' }},</p>

        <p>Concluiu os testes de avaliação com aproveitamento. O próximo passo é o contrato de {{ $data['cargo'] ?? 'Consultor' }}: já está preparado com os dados da sua inscrição.</p>

        <div style="background-color: #f0f7ff; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
            <p style="margin: 0 0 8px 0; font-weight: bold; color: #1e40af;">O que fazer agora</p>
            <ol style="margin: 0; padding-left: 20px; color: #374151; font-size: 14px;">
                <li>Descarregue o contrato na sua área de formando e confira os seus dados.</li>
                <li>Assine-o e digitalize-o em PDF.</li>
                <li>Devolva o contrato assinado juntamente com uma cópia do seu BI/CC na mesma página.</li>
            </ol>
        </div>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['contract_url'] ?? route('academy.trainee.contract') }}"
               style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                Ver o meu contrato
            </a>
        </div>

        <p style="color: #6b7280; font-size: 14px;">O acesso à plataforma é atribuído depois de a Academia validar a assinatura.</p>

        <p style="margin-top: 20px; color: #333;">A Equipa da Academia</p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>

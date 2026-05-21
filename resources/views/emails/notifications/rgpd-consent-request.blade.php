<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Pedido de consentimento RGPD</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Pedido de consentimento RGPD</h2>

        @if(!empty($data['client_name']))
            <p>Olá {{ $data['client_name'] }},</p>
        @else
            <p>Olá,</p>
        @endif

        <p>
            No âmbito da sua proposta de financiamento submetida pelo Grupo L&amp;F,
            necessitamos do seu consentimento expresso para o tratamento dos seus dados
            pessoais nos termos do Regulamento Geral de Proteção de Dados (RGPD).
        </p>

        <p>
            Por favor confirme o seu consentimento clicando no botão abaixo.
            <strong>Sem este consentimento</strong> não podemos prosseguir com a análise
            do seu processo, e a proposta será automaticamente recusada
            <strong>após 7 dias</strong>.
        </p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['signing_url'] ?? '#' }}"
               style="background-color: #1E88E5; color: white; padding: 12px 28px;
                      text-decoration: none; border-radius: 6px; font-weight: bold;
                      display: inline-block;">
                Aceito o RGPD
            </a>
        </div>

        <p style="font-size: 12px; color: #666;">
            Se o botão não funcionar, copie e cole este endereço no seu navegador:<br>
            <a href="{{ $data['signing_url'] ?? '#' }}">{{ $data['signing_url'] ?? '' }}</a>
        </p>

        <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">

        <p style="font-size: 12px; color: #999;">
            Este pedido foi gerado automaticamente.
            Se recebeu este email por engano, por favor ignore-o ou contacte o seu consultor.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Proposta recusada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Proposta recusada</h2>

        @if(!empty($data['client_name']))
            <p>Olá {{ $data['client_name'] }},</p>
        @else
            <p>Olá,</p>
        @endif

        @if(($data['reason'] ?? null) === 'client_explicit')
            <p>
                Confirmamos que recusou o pedido de consentimento RGPD. A sua proposta
                de financiamento foi, por isso, <strong>recusada</strong>.
            </p>

            <p>
                Se mudou de ideias e ainda pretende prosseguir, contacte o seu
                consultor para que seja iniciado um novo processo.
            </p>
        @else
            <p>
                Não recebemos o seu consentimento RGPD nos 7 dias seguintes ao envio do
                pedido, pelo que a sua proposta de financiamento foi automaticamente
                <strong>recusada</strong>.
            </p>

            <p>
                Se ainda pretende prosseguir, contacte o seu consultor para que seja
                iniciado um novo processo.
            </p>
        @endif

        <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">

        <p style="font-size: 12px; color: #999;">
            Este aviso foi gerado automaticamente. Se já tinha respondido,
            por favor ignore esta mensagem.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>{{ ($data['reason'] ?? null) === 'client_explicit' ? 'Cliente recusou o RGPD' : 'Consentimento RGPD expirado' }}</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        @php($isExplicit = ($data['reason'] ?? null) === 'client_explicit')

        <h2 style="color: #333; font-weight: bold;">
            {{ $isExplicit ? 'Cliente recusou o consentimento RGPD' : 'Consentimento RGPD expirado' }}
        </h2>

        <p>
            O cliente
            @if(!empty($data['client_name']))
                <strong>{{ $data['client_name'] }}</strong>
            @endif
            @if(!empty($data['client_email']))
                ({{ $data['client_email'] }})
            @endif
            @if($isExplicit)
                recusou explicitamente o consentimento RGPD através do link enviado.
            @else
                não confirmou o consentimento RGPD nos 7 dias após a emissão da proposta.
            @endif
        </p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            @if(!empty($data['proposal_id']))
                <p style="margin: 10px 0;"><strong>ID da Proposta:</strong> #{{ $data['proposal_id'] }}</p>
            @endif
            @if(!empty($data['sent_at']))
                <p style="margin: 10px 0;"><strong>Pedido enviado em:</strong> {{ $data['sent_at'] }}</p>
            @endif
            @if(!empty($data['rejected_at']))
                <p style="margin: 10px 0;"><strong>Recusada em:</strong> {{ $data['rejected_at'] }}</p>
            @endif
        </div>

        <p>
            A proposta foi automaticamente marcada como
            <strong>Recusada (RGPD não aceite)</strong>.
            Pode alterar manualmente o estado no detalhe da proposta caso pretenda
            iniciar um novo processo com o cliente.
        </p>
    </div>
</body>
</html>

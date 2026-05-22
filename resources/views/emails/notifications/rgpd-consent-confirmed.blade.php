<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Consentimento registado</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo-black.svg') }}" alt="Grupo L&amp;F" style="height: 50px;">
        </div>

        <h2 style="color: #111; font-weight: bold; text-align: center; margin-bottom: 24px;">
            Consentimento registado
        </h2>

        @if(!empty($data['client_name']))
            <h3 style="text-align: center; color: #111; font-weight: bold; margin-bottom: 24px;">
                Obrigado, {{ $data['client_name'] }}!
            </h3>
        @else
            <h3 style="text-align: center; color: #111; font-weight: bold; margin-bottom: 24px;">
                Obrigado!
            </h3>
        @endif

        <p style="text-align: center; color: #333; line-height: 1.5;">
            O teu consentimento RGPD foi registado com sucesso e fica como prova
            de que autorizaste o tratamento dos teus dados pessoais para este processo.
        </p>

        {{-- Detalhes do processo --}}
        <div style="background: #f7f7f7; border-radius: 8px; padding: 18px 22px; margin: 24px 0;">
            @if(!empty($data['proposal_number']))
                <p style="margin: 0 0 6px; font-size: 13px; color: #666;">
                    <strong style="color: #111;">Processo:</strong> {{ $data['proposal_number'] }}
                </p>
            @elseif(!empty($data['proposal_id']))
                <p style="margin: 0 0 6px; font-size: 13px; color: #666;">
                    <strong style="color: #111;">Processo:</strong> #{{ $data['proposal_id'] }}
                </p>
            @endif
            @if(!empty($data['financing_type']))
                <p style="margin: 0 0 6px; font-size: 13px; color: #666;">
                    <strong style="color: #111;">Tipo de financiamento:</strong> {{ $data['financing_type'] }}
                </p>
            @endif
            @if(!empty($data['signed_at_formatted']))
                <p style="margin: 0; font-size: 13px; color: #666;">
                    <strong style="color: #111;">Registado em:</strong> {{ $data['signed_at_formatted'] }}
                </p>
            @endif
        </div>

        {{-- Próximo passo (varia se há mais titulares por assinar) --}}
        @if(!empty($data['remaining_signatures']) && $data['remaining_signatures'] > 0)
            <p style="text-align: center; color: #333; line-height: 1.5; margin: 24px 0;">
                Ainda falta o consentimento dos restantes titulares para avançarmos
                com a análise. Vamos avisar-te quando o processo passar à fase seguinte.
            </p>
        @else
            <p style="text-align: center; color: #333; line-height: 1.5; margin: 24px 0;">
                Em breve receberás um novo email com o pedido de documentos
                necessários para a análise do teu financiamento.
            </p>
        @endif

        {{-- Bloco destacado da retirada do consentimento (RGPD Art. 7.3) --}}
        <div style="border: 2px solid #C5933A; border-radius: 8px; padding: 16px 20px; margin: 28px 0;">
            <p style="margin: 0; color: #111; font-size: 14px; line-height: 1.5;">
                <strong style="color: #C5933A;">Direito de retirada:</strong>
                podes retirar o teu consentimento a qualquer momento, contactando o consultor
                responsável pelo teu processo. A retirada não afeta a licitude do tratamento
                já efetuado com base no consentimento anteriormente dado.
            </p>
        </div>

        <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">

        <p style="font-size: 12px; color: #999; text-align: center;">
            Este aviso foi gerado automaticamente.
        </p>
    </div>
</body>
</html>

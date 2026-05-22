<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Documentos necessários</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo-black.svg') }}" alt="Grupo L&amp;F" style="height: 50px;">
        </div>

        <h2 style="color: #111; font-weight: bold; text-align: center; margin-bottom: 8px;">
            Documentos necessários
        </h2>

        @if(!empty($data['financing_type']))
            <p style="text-align: center; color: #C5933A; font-weight: bold; margin: 0 0 24px; font-size: 14px;">
                #{{ $data['financing_type'] }}
            </p>
        @endif

        @if(!empty($data['client_name']))
            <h3 style="text-align: center; color: #111; font-weight: bold; margin-bottom: 24px;">
                Olá, {{ $data['client_name'] }}!
            </h3>
        @else
            <h3 style="text-align: center; color: #111; font-weight: bold; margin-bottom: 24px;">
                Olá!
            </h3>
        @endif

        <p style="text-align: center; color: #333; line-height: 1.5;">
            Para avançarmos com a análise e simulações do teu financiamento,
            solicitamos o envio dos seguintes documentos.
        </p>

        @if(!empty($data['has_second_holder']) && !empty($data['second_holder_name']))
            <div style="background: #FFF3CD; border-left: 4px solid #C5933A; padding: 12px 16px; margin: 20px 0; border-radius: 4px;">
                <p style="margin: 0; color: #333; font-size: 14px;">
                    ⚠️ Esta proposta tem 2 titulares. Vais precisar de carregar os
                    documentos do <strong>1º titular</strong> e do
                    <strong>2º titular ({{ $data['second_holder_name'] }})</strong>.
                </p>
            </div>
        @endif

        @if(!empty($data['documents']) && is_array($data['documents']))
            <ol style="color: #333; line-height: 1.6; padding-left: 20px;">
                @foreach($data['documents'] as $doc)
                    <li style="margin-bottom: 8px;">
                        <strong>{{ $doc['title'] ?? '' }}</strong>
                        @if(!empty($doc['subtitle']))
                            <br><span style="color: #666; font-size: 13px;">{{ $doc['subtitle'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif

        <div style="text-align: center; margin: 32px 0 16px;">
            <a href="{{ $data['upload_url'] ?? '#' }}"
               style="background-color: #C5933A; color: #111; padding: 14px 32px;
                      text-decoration: none; border-radius: 30px; font-weight: bold;
                      display: inline-block;">
                Enviar documentos
            </a>
        </div>

        <p style="text-align: center; color: #666; font-size: 13px; line-height: 1.5;">
            Sem este passo o teu pedido fica parado.
            Caso tenhas alguma dúvida na obtenção dos documentos, a nossa equipa pode ajudar.
        </p>

        <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">

        <p style="font-size: 12px; color: #999; text-align: center;">
            Este pedido foi gerado automaticamente.
            Se recebeste este email por engano, ignora-o ou contacta o teu consultor.
        </p>
    </div>
</body>
</html>

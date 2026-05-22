<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Documentação validada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo-black.svg') }}" alt="Grupo L&amp;F" style="height: 50px;">
        </div>

        <h2 style="color: #111; font-weight: bold; text-align: center; margin-bottom: 8px;">
            ✅ Documentação validada
        </h2>

        @if(!empty($data['financing_type']))
            <p style="text-align: center; color: #C5933A; font-weight: bold; margin: 0 0 24px; font-size: 14px;">
                #{{ $data['financing_type'] }}
            </p>
        @endif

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
            A documentação que submeteste foi validada com sucesso pela nossa equipa.
            O teu processo avançou para a próxima fase de análise.
        </p>

        <p style="text-align: center; color: #333; line-height: 1.5;">
            Vamos manter-te informado nos próximos passos. Se tens dúvidas, contacta o
            consultor responsável pelo teu processo.
        </p>

        @if(!empty($data['approved_at_formatted']))
            <p style="text-align: center; color: #999; font-size: 13px; margin-top: 30px;">
                Validada em {{ $data['approved_at_formatted'] }}
            </p>
        @endif

        <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">

        <p style="font-size: 12px; color: #999; text-align: center;">
            Este aviso foi gerado automaticamente.
        </p>
    </div>
</body>
</html>

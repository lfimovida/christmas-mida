<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Documentos a corrigir</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo-black.svg') }}" alt="Grupo L&amp;F" style="height: 50px;">
        </div>

        <h2 style="color: #111; font-weight: bold; text-align: center; margin-bottom: 8px;">
            Documentação devolvida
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
            A nossa equipa reviu a documentação que submeteste e identificou algo
            que precisa de ser corrigido antes de continuarmos.
        </p>

        @if(!empty($data['rejection_note']))
            <div style="background: #FFF3CD; border-left: 4px solid #C5933A; padding: 16px; margin: 24px 0; border-radius: 4px;">
                <p style="margin: 0 0 8px; font-size: 13px; color: #666; font-weight: bold; text-transform: uppercase;">
                    Nota da nossa equipa
                </p>
                <p style="margin: 0; color: #333; line-height: 1.5; white-space: pre-line;">{{ $data['rejection_note'] }}</p>
            </div>
        @endif

        <p style="text-align: center; color: #333; line-height: 1.5;">
            Acede novamente à página de documentos, substitui os ficheiros necessários
            e clica em <strong>"Submeter documentos"</strong>.
        </p>

        <div style="text-align: center; margin: 32px 0 16px;">
            <a href="{{ $data['upload_url'] ?? '#' }}"
               style="background-color: #C5933A; color: #111; padding: 14px 32px;
                      text-decoration: none; border-radius: 30px; font-weight: bold;
                      display: inline-block;">
                Corrigir documentos
            </a>
        </div>

        <p style="text-align: center; color: #666; font-size: 13px;">
            Se tens dúvidas, contacta o consultor responsável pelo teu processo.
        </p>

        <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">

        <p style="font-size: 12px; color: #999; text-align: center;">
            Este aviso foi gerado automaticamente.
        </p>
    </div>
</body>
</html>

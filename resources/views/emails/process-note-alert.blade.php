<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nova nota no processo {{ $processNumber }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
    <div style="max-width:600px;margin:0 auto;padding:24px;">
        <div style="background:#ffffff;border-radius:12px;padding:28px;">
            <h1 style="font-size:18px;color:#0b1f3a;margin:0 0 4px;">Grupo L&amp;F — Gestão de Crédito</h1>
            <p style="font-size:13px;color:#6b7280;margin:0 0 20px;">
                Processo de crédito <strong>{{ $processNumber }}</strong>
            </p>

            <p style="font-size:14px;margin:0 0 12px;">Exmo(a). Sr(a).{!! $recipientName ? ' <strong>'.e($recipientName).'</strong>' : '' !!},</p>

            <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">
                Foi adicionada uma nova nota ao processo{!! $authorLabel ? ' por <strong>'.e($authorLabel).'</strong>' : '' !!}:
            </p>

            <div style="font-size:14px;line-height:1.6;white-space:pre-wrap;background:#f9fafb;border:1px solid #eef0f2;border-radius:8px;padding:16px;margin:0 0 20px;">{{ $noteText }}</div>

            <hr style="border:none;border-top:1px solid #eef0f2;margin:24px 0;">
            <p style="font-size:12px;color:#9ca3af;margin:0;">
                GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA
            </p>
        </div>
    </div>
</body>
</html>

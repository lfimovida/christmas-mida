<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Contrato assinado recebido</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Contrato assinado recebido</h2>

        <p>O formando <strong>{{ $data['trainee_name'] ?? 'Formando' }}</strong> devolveu o contrato de consultor assinado e a cópia do BI/CC em {{ $data['date'] ?? now()->format('d/m/Y') }}.</p>

        <p>Falta conferir a assinatura contra o documento de identificação e <strong>Validar</strong> (o que dá o acesso à plataforma) ou <strong>Rejeitar</strong> com motivo.</p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['review_url'] ?? route('academy.trainees.index') }}"
               style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                Ver o formando
            </a>
        </div>

        <p style="margin-top: 20px; color: #333;">A Plataforma L&F</p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>

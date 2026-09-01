<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Confirme a sua subscrição - LF Seguros</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Falta só um passo</h2>

        <p>Olá{{ !empty($data['name']) ? ' ' : '' }}<strong>{{ $data['name'] ?? '' }}</strong>,</p>

        <p>Recebemos um pedido para subscrever, com o endereço
            <strong>{{ $data['email'] ?? '' }}</strong>, as nossas comunicações de
            marketing e ofertas comerciais.</p>

        <p>Para proteger o seu endereço, esta subscrição só fica ativa depois de a
            confirmar aqui:</p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['confirm_url'] ?? '#' }}"
               style="background-color: #1d4ed8; color: #ffffff; text-decoration: none; padding: 14px 28px; border-radius: 9999px; font-weight: bold; display: inline-block;">
                Confirmar subscrição
            </a>
        </div>

        <p style="font-size: 13px; color: #666;">Se não foi o próprio a pedir esta
            subscrição, não precisa de fazer nada — sem esta confirmação, não
            enviaremos qualquer comunicação de marketing para este endereço.</p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        {{-- No unsubscribe link here on purpose: this is the PENDING confirmation,
             there is nothing to unsubscribe from yet, and a one-click unsubscribe
             next to the confirm link is exactly what an email-link scanner would
             trip. The unsubscribe link belongs in the actual marketing sends. --}}
        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Poderá retirar o consentimento a qualquer momento, através do link
            presente em qualquer comunicação de marketing que lhe enviemos.
        </p>
        <p style="font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor não responda a este email.
        </p>
    </div>
</body>
</html>

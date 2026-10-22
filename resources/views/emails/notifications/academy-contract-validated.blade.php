<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Contrato validado</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Bem-vindo(a) à L&F!</h2>

        <p>Olá {{ $data['trainee_name'] ?? 'Formando' }},</p>

        <p>A assinatura do seu contrato foi validada em {{ $data['date'] ?? now()->format('d/m/Y') }}. A partir de agora tem acesso à plataforma da empresa com o seu novo cargo.</p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $data['login_url'] ?? route('login') }}"
               style="background-color: #16a34a; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                Entrar na plataforma
            </a>
        </div>

        <p style="color: #6b7280; font-size: 14px;">Use o mesmo email e palavra-passe com que acedia à Academia.</p>

        @if (!empty($toTheDataSubject) && !empty($data['id_document_purged_on']))
            {{-- LF-1161 — confirmação ao titular de que a cópia do BI/CC foi eliminada. --}}
            <p style="color: #374151; font-size: 14px;">
                A cópia do seu BI/CC foi eliminada em {{ $data['id_document_purged_on'] }}: só era guardada para conferir a assinatura do contrato.
                Fica registado que foi conferida, não o documento. O seu contrato assinado continua disponível em
                <a href="{{ $data['contract_url'] ?? route('academy.trainee.contract') }}" style="color: #2563eb;">O Meu Contrato</a>.
            </p>
        @endif

        <p style="margin-top: 20px; color: #333;">A Equipa L&F</p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Função Atualizada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Função Atualizada</h2>

        <p>A função associada à conta @if(!empty($data['user_name'])) de <strong>{{ $data['user_name'] }}</strong> @endif na plataforma foi atualizada.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(!empty($data['user_name']))
            <p style="margin: 10px 0;"><strong>Utilizador:</strong> {{ $data['user_name'] }}</p>
            @endif
            @if(!empty($data['old_role']))
            <p style="margin: 10px 0;"><strong>Função Anterior:</strong> {{ $data['old_role'] }}</p>
            @endif
            <p style="margin: 10px 0;"><strong>Nova Função:</strong> <span style="color: #00A4DF; font-weight: bold;">{{ $data['new_role'] ?? 'N/A' }}</span></p>
        </div>

        <p>Esta alteração pode dar acesso a novas áreas e funcionalidades — ao entrares na plataforma, o menu já reflete a nova função. Se esta alteração não era esperada, contacta a equipa de operações.</p>

        <div style="text-align: center; margin: 30px 0 10px;">
            <a href="{{ route('homepage') }}" style="display: inline-block; padding: 12px 30px; background-color: #00A4DF; color: #ffffff; font-weight: bold; text-decoration: none; border-radius: 25px;">Entrar na Plataforma</a>
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de gestão de equipa.
        </p>
    </div>
</body>
</html>

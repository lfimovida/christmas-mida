<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Consultor Elegível para PDEADS</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Consultor Elegível para PDEADS</h2>
        <p>Um consultor atingiu as 5 apólices ativas e está elegível para participar no curso PDEADS.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(isset($data['consultant_name']))
            <p style="margin: 10px 0;"><strong>Consultor(a):</strong> {{ $data['consultant_name'] }}</p>
            @endif
            @if(isset($data['active_policies_count']))
            <p style="margin: 10px 0;"><strong>Apólices Ativas:</strong> {{ $data['active_policies_count'] }}</p>
            @endif
            @if(isset($data['eligible_since']))
            <p style="margin: 10px 0;"><strong>Data de Elegibilidade:</strong> {{ $data['eligible_since'] }}</p>
            @endif
        </div>

        <p style="color: #333;">
            Por favor, tome as devidas ações para inscrever este consultor no curso PDEADS.
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">
        <p style="font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de gestão de apólices.<br>
            GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA &mdash; NIF 515326720
        </p>
    </div>
</body>
</html>

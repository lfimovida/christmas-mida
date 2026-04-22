<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Formando Reprovado</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Formando Reprovado</h2>
        <p>Um formando foi reprovado num teste de avaliação da academia.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Detalhes:</h3>
            @if(isset($data['trainee_name']))
            <p style="margin: 10px 0;"><strong>Formando(a):</strong> {{ $data['trainee_name'] }}</p>
            @endif
            @if(isset($data['quiz_name']))
            <p style="margin: 10px 0;"><strong>Teste:</strong> {{ $data['quiz_name'] }}</p>
            @endif
            @if(isset($data['score']) && isset($data['max_score']))
            <p style="margin: 10px 0;"><strong>Pontuação:</strong> {{ $data['score'] }} / {{ $data['max_score'] }}</p>
            @endif
            @if(isset($data['date']))
            <p style="margin: 10px 0;"><strong>Data:</strong> {{ $data['date'] }}</p>
            @endif
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">
        <p style="font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de gestão da academia.<br>
            GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA &mdash; NIF 515326720
        </p>
    </div>
</body>
</html>

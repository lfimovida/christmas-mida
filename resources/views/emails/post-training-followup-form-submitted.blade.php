<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Formulário de Acompanhamento Pós-Formação Submetido</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Formulário de Acompanhamento Pós-Formação Submetido</h2>

        @php
            $type = $data['question_set_type'] ?? 'academia';
            $typeLabel = $type === 'academy' ? 'Academia' : 'Marketing';
            $userName = $data['user_name'] ?? 'Utilizador';
        @endphp

        <p>O formulário de acompanhamento pós-formação da área de <strong>{{ $typeLabel }}</strong> foi submetido por <strong>{{ $userName }}</strong>.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Informações:</h3>
            <p style="margin: 10px 0;"><strong>Utilizador:</strong> {{ $userName }}</p>
            <p style="margin: 10px 0;"><strong>Área:</strong> {{ $typeLabel }}</p>
            @if(isset($relatedModel) && $relatedModel)
            <p style="margin: 10px 0;"><strong>Data de Submissão:</strong> {{ $relatedModel->submitted_at ? $relatedModel->submitted_at->format('d-m-Y H:i') : 'N/A' }}</p>
            @endif
        </div>

        <p style="margin-top: 30px; color: #333;">
            Por favor, aceda à plataforma para revisar as respostas.
        </p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ route('post-training-followup.index') }}" style="background-color: #007bff; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; display: inline-block;">
                Ver Submissões
            </a>
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de Acompanhamento Pós-Formação.
        </p>
    </div>
</body>
</html>


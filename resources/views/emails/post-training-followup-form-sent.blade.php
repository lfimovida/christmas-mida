<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Novo Formulário de Acompanhamento Pós-Formação</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Novo Formulário de Acompanhamento Pós-Formação</h2>

        @php
            $type = $data['question_set_type'] ?? 'academia';
            $typeLabel = $type === 'academy' ? 'Academia' : 'Marketing';
        @endphp

        <p>Foi-lhe enviado um novo formulário de acompanhamento pós-formação da área de <strong>{{ $typeLabel }}</strong>.</p>

        <div style="background-color: #f5f5f5; padding: 20px; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #333; margin-top: 0;">Informações:</h3>
            <p style="margin: 10px 0;"><strong>Área:</strong> {{ $typeLabel }}</p>
            @if(isset($relatedModel) && $relatedModel)
            <p style="margin: 10px 0;"><strong>Data de Envio:</strong> {{ $relatedModel->sent_at ? $relatedModel->sent_at->format('d-m-Y H:i') : 'N/A' }}</p>
            @endif
        </div>

        <p style="margin-top: 30px; color: #333;">
            Por favor, aceda à plataforma para preencher o formulário.
        </p>

        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ route('my-post-training-followup.index') }}" style="background-color: #007bff; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; display: inline-block;">
                Ver Formulários
            </a>
        </div>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente pelo sistema de Acompanhamento Pós-Formação.
        </p>
    </div>
</body>
</html>


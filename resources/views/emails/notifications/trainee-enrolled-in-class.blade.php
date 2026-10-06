<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Tens formação marcada</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Tens formação marcada!</h2>

        <p>Olá {{ $data['trainee_name'] ?? 'Formando' }},</p>

        <p>Foste inscrito(a) numa turma da Academia.
            @if(!empty($data['start_date']) && !empty($data['already_started']))
                A tua formação começou em <strong>{{ $data['start_date'] }}</strong>.
            @elseif(!empty($data['start_date']))
                A tua formação está marcada e vai começar em <strong>{{ $data['start_date'] }}</strong>.
            @else
                A tua formação está marcada.
            @endif
        </p>

        <div style="background-color: #f0f7ff; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
            <h3 style="color: #1e40af; margin-top: 0;">{{ $data['class_name'] ?? 'A tua turma' }}</h3>
            @if(!empty($data['start_date']))
                <p style="color: #6b7280; margin: 5px 0; font-size: 14px;">
                    <strong>Início:</strong> {{ $data['start_date'] }}
                </p>
            @endif
            @if(!empty($data['end_date']))
                <p style="color: #6b7280; margin: 5px 0; font-size: 14px;">
                    <strong>Fim:</strong> {{ $data['end_date'] }}
                </p>
            @endif
            @if(!empty($data['trainer_name']))
                <p style="color: #6b7280; margin: 5px 0; font-size: 14px;">
                    <strong>Formador(a):</strong> {{ $data['trainer_name'] }}
                </p>
            @endif
        </div>

        <p style="color: #333;">Prepara-te: em breve podes começar a tua formação na plataforma.</p>

        @if(!empty($data['url']))
            <div style="text-align: center; margin: 30px 0;">
                <a href="{{ $data['url'] }}"
                   style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                    Aceder à minha formação
                </a>
            </div>
        @endif

        <p style="margin-top: 20px; color: #333;">
            A Equipa da Academia
        </p>
    </div>
</body>
</html>

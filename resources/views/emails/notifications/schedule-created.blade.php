<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Novo Agendamento</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo.png') }}" alt="Logo" style="height: 50px;">
        </div>

        <h2 style="color: #333; font-weight: bold;">Novo Agendamento na Academia!</h2>

        <p>Olá {{ $data['recipient_name'] ?? 'Caro(a)' }},</p>

        <p>Foi criado um novo agendamento que lhe diz respeito:</p>

        <div style="background-color: #f0f7ff; padding: 20px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
            <h3 style="color: #1e40af; margin-top: 0;">{{ $data['schedule_title'] ?? 'Agendamento' }}</h3>
            @if(!empty($data['schedule_description']))
                <p style="color: #374151; margin: 10px 0;">{{ $data['schedule_description'] }}</p>
            @endif
        </div>

        <table style="width: 100%; border-collapse: collapse; margin: 20px 0;">
            @php($sessions = $data['sessions'] ?? [])
            <tr>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb; font-weight: bold; width: 40%; vertical-align: top;">
                    {{ count($sessions) > 1 ? 'Sessões:' : 'Data/Hora:' }}
                </td>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb;">
                    @if(count($sessions) === 0)
                        -
                    @else
                        @foreach($sessions as $i => $session)
                            <div>
                                @if(count($sessions) > 1)
                                    <strong>{{ $i + 1 }}.</strong>
                                @endif
                                {{ $session['start_time'] }}@if(!empty($session['end_time']) && $session['end_time'] !== '-') — {{ $session['end_time'] }}@endif
                            </div>
                        @endforeach
                    @endif
                </td>
            </tr>
            <tr>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb; font-weight: bold;">Local:</td>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb;">{{ $data['location'] ?? 'Não especificado' }}</td>
            </tr>
            <tr>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb; font-weight: bold;">Tipo:</td>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb;">{{ $data['schedule_type'] ?? '-' }}</td>
            </tr>
            @if(!empty($data['module_name']) && $data['module_name'] !== '-')
            <tr>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb; font-weight: bold;">Módulo:</td>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb;">{{ $data['module_name'] }}</td>
            </tr>
            @endif
            @if(!empty($data['class_name']) && $data['class_name'] !== '-')
            <tr>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb; font-weight: bold;">Turma:</td>
                <td style="padding: 10px; border-bottom: 1px solid #e5e7eb;">{{ $data['class_name'] }}</td>
            </tr>
            @endif
        </table>

        <p style="margin-top: 20px; color: #333;">
            Não falte!<br>
            A Equipa da Academia
        </p>

        <hr style="border: none; border-top: 1px solid #e0e0e0; margin: 20px 0;">

        <p style="margin-top: 10px; font-size: 12px; color: #888;">
            Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.
        </p>
    </div>
</body>
</html>


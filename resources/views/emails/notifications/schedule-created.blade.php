@extends('emails.layouts.gold-email')

@section('title', 'Novo Agendamento')
@section('preheader', 'Foi criado um novo agendamento que lhe diz respeito.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Academia</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Novo Agendamento na Academia!</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Agendamento</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO ============ --}}
    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá {{ $data['recipient_name'] ?? 'Caro(a)' }},</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Foi criado um novo agendamento que lhe diz respeito:</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES DO AGENDAMENTO ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.6;">
                        <p style="margin: 0 0 8px; font-size: 16px; font-weight: 900;">{{ $data['schedule_title'] ?? 'Agendamento' }}</p>
                        @if(!empty($data['schedule_description']))
                            <p style="margin: 0;">{{ $data['schedule_description'] }}</p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ TABELA DE SESSÕES ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" style="width: 100%; border-collapse: collapse;">
                @php($sessions = $data['sessions'] ?? [])
                <tr>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; font-weight: bold; width: 40%; vertical-align: top; color: #000000; font-size: 14px;">
                        {{ count($sessions) > 1 ? 'Sessões:' : 'Data/Hora:' }}
                    </td>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; color: #000000; font-size: 14px;">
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
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; font-weight: bold; color: #000000; font-size: 14px;">Local:</td>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; color: #000000; font-size: 14px;">{{ $data['location'] ?? 'Não especificado' }}</td>
                </tr>
                <tr>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; font-weight: bold; color: #000000; font-size: 14px;">Tipo:</td>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; color: #000000; font-size: 14px;">{{ $data['schedule_type'] ?? '-' }}</td>
                </tr>
                @if(!empty($data['module_name']) && $data['module_name'] !== '-')
                <tr>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; font-weight: bold; color: #000000; font-size: 14px;">Módulo:</td>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; color: #000000; font-size: 14px;">{{ $data['module_name'] }}</td>
                </tr>
                @endif
                @if(!empty($data['class_name']) && $data['class_name'] !== '-')
                <tr>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; font-weight: bold; color: #000000; font-size: 14px;">Turma:</td>
                    <td style="padding: 10px; border-bottom: 1px solid #E6E6E6; color: #000000; font-size: 14px;">{{ $data['class_name'] }}</td>
                </tr>
                @endif
            </table>
        </td>
    </tr>

    {{-- ============ DESPEDIDA ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Não falte!<br>A Equipa da Academia</p>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.</p>
        </td>
    </tr>
@endsection

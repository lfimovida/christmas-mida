@extends('emails.layouts.gold-email')

@section('title', 'Nova candidatura pelo seu microsite')
@section('preheader', 'Recebeu uma candidatura para a sua equipa através do seu microsite.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Recrutamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Nova candidatura pelo seu microsite</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Junta-te à minha equipa</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Olá {{ $data['director_name'] ?? '' }}, recebeu uma candidatura para a sua equipa através do seu microsite. O candidato já está no funil de recrutamento, em seu nome.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DADOS DO CANDIDATO ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Dados do Candidato</p>
                        <strong>Nome Completo:</strong> {{ $data['nomeCompleto'] ?? 'N/A' }}<br>
                        <strong>Email:</strong> {{ $data['email'] ?? 'N/A' }}<br>
                        <strong>Contacto:</strong> {{ $data['contacto'] ?? 'N/A' }}<br>
                        <strong>Localidade:</strong> {{ $data['localidade'] ?? 'N/A' }}<br>
                        {{-- O currículo nunca segue no email; fica na ficha do candidato. --}}
                        <strong>Currículo:</strong> {{ !empty($data['curriculo_recebido']) ? 'disponível na ficha do candidato' : 'N/A' }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if (!empty($data['candidate_url']))
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                    <tr>
                        <td style="background-color: #000000; border-radius: 30px; padding: 12px 32px;">
                            <a href="{{ $data['candidate_url'] }}" style="color: #FFFFFF; font-size: 14px; font-weight: 700; text-decoration: none;">Abrir a ficha do candidato</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de recrutamento.</p>
        </td>
    </tr>
@endsection

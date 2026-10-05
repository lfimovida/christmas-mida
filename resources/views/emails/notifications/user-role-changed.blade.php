@extends('emails.layouts.gold-email')

@section('title', 'Função Atualizada')
@section('preheader', 'A função associada à conta na plataforma foi atualizada.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Equipa</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Função Atualizada</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $data['new_role'] ?? 'Atualizada' }}</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">A função associada à conta @if(!empty($data['user_name'])) de <strong>{{ $data['user_name'] }}</strong> @endif na plataforma foi atualizada.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Detalhes</p>
                        @if(!empty($data['user_name']))
                        <strong>Utilizador:</strong> {{ $data['user_name'] }}<br>
                        @endif
                        @if(!empty($data['old_role']))
                        <strong>Função Anterior:</strong> {{ $data['old_role'] }}<br>
                        @endif
                        <strong>Nova Função:</strong> <span style="color: #E2A90C; font-weight: bold;">{{ $data['new_role'] ?? 'N/A' }}</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            {{-- A desativação usa a mesma notificação, e convidar a entrar na plataforma
                 quem acabou de ser arquivado não faz sentido. --}}
            @if(!empty($data['is_deactivation']))
                <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">O acesso à plataforma foi desativado. Se esta alteração não era esperada, contacta a equipa de operações.</p>
            @else
                <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Esta alteração pode dar acesso a novas áreas e funcionalidades — ao entrares na plataforma, o menu já reflete a nova função. Se esta alteração não era esperada, contacta a equipa de operações.</p>
            @endif
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    @if(empty($data['is_deactivation']))
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ route('homepage') }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Entrar na Plataforma</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de gestão de equipa.</p>
        </td>
    </tr>
@endsection

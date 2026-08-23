@extends('emails.layouts.gold-email')

@section('title', 'Formulário de Acompanhamento Pós-Formação Submetido')
@section('preheader', 'O formulário de acompanhamento pós-formação foi submetido.')

@section('content')
    @php
        $userName = $data['user_name'] ?? 'Utilizador';
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Academia</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Formulário de Acompanhamento Pós-Formação Submetido</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Pós-Formação</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">O formulário de acompanhamento pós-formação foi submetido por <strong>{{ $userName }}</strong>.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ INFORMAÇÕES ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Informações</p>
                        <strong>Utilizador:</strong> {{ $userName }}<br>
                        @if(isset($relatedModel) && $relatedModel)
                        <strong>Data de Submissão:</strong> {{ $relatedModel->submitted_at ? $relatedModel->submitted_at->format('d-m-Y H:i') : 'N/A' }}
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Por favor, aceda à plataforma para revisar as respostas.</p>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ route('post-training-followup.index') }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver Submissões</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de Acompanhamento Pós-Formação.</p>
        </td>
    </tr>
@endsection

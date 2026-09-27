@extends('emails.layouts.gold-email')

@section('title', 'Bem-vindo à Academia - Defina a sua Password')
@section('preheader', 'A sua candidatura foi aprovada. Defina a sua password de acesso à Academia.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Academia</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Bem-vindo(a) à Academia LF Seguros, {{ $user->name ?? '' }}!</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Definir Password</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 14px; line-height: 1.6;">Parabéns! A sua candidatura foi aprovada e agora faz parte da nossa Academia de Formação.</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Para aceder à plataforma e começar a sua formação, precisa de definir a sua password de acesso. Clique no botão abaixo:</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $url }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Definir Password</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ EMAIL DE ACESSO ============ --}}
    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E2A90C; border-radius: 12px;">
                <tr>
                    <td style="padding: 14px 18px; color: #000000; font-size: 14px;">
                        <strong>Email de acesso:</strong> {{ $user->email }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ O QUE ESPERAR ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.6;">
                        <p style="margin: 0 0 10px; font-weight: bold;">O que esperar:</p>
                        <ul style="margin: 0; padding-left: 20px;">
                            <li>Acesso ao seu calendário de formação</li>
                            <li>Materiais e documentos de apoio</li>
                            <li>Testes de avaliação e avaliações</li>
                            <li>Acompanhamento do seu progresso</li>
                        </ul>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTAS ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0 0 12px; color: #000000; font-size: 14px; line-height: 1.6;">Este link irá expirar em <strong>60 minutos</strong>. Após esse período, poderá utilizar a funcionalidade "Esqueci a Password" na página de login.</p>
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Desejamos-lhe uma excelente formação!<br>A Equipa da Academia</p>
        </td>
    </tr>

    {{-- ============ LINK DE FALLBACK ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0 0 8px; color: #888888; font-size: 12px; line-height: 1.5;">Se estiver com dificuldade para clicar no botão, copie e cole a URL abaixo no seu navegador:<br><a target="_blank" href="{{ $url }}" style="color: #555555; word-break: break-all;">{{ $url }}</a></p>
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.</p>
        </td>
    </tr>
@endsection

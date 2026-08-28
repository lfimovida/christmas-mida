@extends('emails.layouts.gold-email')

@section('title', 'Novo Teste de Avaliação Disponível')
@section('preheader', 'Temos um novo teste de avaliação disponível para si na Academia.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Academia</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Novo Teste de Avaliação Disponível!</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Avaliação</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá {{ $data['trainee_name'] ?? 'Formando' }},</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Temos um novo teste de avaliação disponível para si na Academia:</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES DO TESTE ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.6;">
                        <p style="margin: 0 0 8px; font-size: 16px; font-weight: 900;">{{ $data['quiz_title'] ?? 'Teste de avaliação' }}</p>
                        @if(!empty($data['quiz_description']))
                            <p style="margin: 0 0 8px;">{{ $data['quiz_description'] }}</p>
                        @endif
                        <p style="margin: 0; font-size: 13px;"><strong>Módulo:</strong> {{ $data['module_name'] ?? 'N/A' }}</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DISPONIBILIDADE ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E2A90C; border-radius: 12px;">
                <tr>
                    <td style="padding: 14px 18px; color: #000000; font-size: 14px; line-height: 1.7;">
                        <strong>Disponível a partir de:</strong> {{ $data['available_from'] ?? 'Agora' }}<br>
                        <strong>Prazo:</strong> {{ $data['available_until'] ?? 'Sem prazo definido' }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CHAMADA À AÇÃO ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Aceda à plataforma para realizar o teste de avaliação:</p>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['quiz_url'] ?? route('academy.trainee.quizzes') }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver Meus Testes de Avaliação</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DESPEDIDA ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Boa sorte!<br>A Equipa da Academia</p>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente. Por favor, não responda a este email.</p>
        </td>
    </tr>
@endsection

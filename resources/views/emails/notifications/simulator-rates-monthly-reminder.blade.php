@extends('emails.layouts.gold-email')

@section('title', 'Atualizar as taxas dos simuladores')
@section('preheader', 'Reveja a Euribor, a TAEG e o Imposto do Selo usados pelos simuladores.')

@section('content')
    @php
        $notDefined = 'não definido';
        // As duas páginas só abrem para CEO/SuperAdmin. A quem não as pode
        // abrir (a Direção Financeira, por defeito) o email não mostra os
        // botões: diz onde estão e quem os atualiza. Um endereço solto
        // (recipient_emails) não tem papel conhecido e recebe os links.
        $canOpen = ! ($notifiable instanceof \App\Models\User)
            || $notifiable->hasAnyRole(['CEO', 'SuperAdmin']);
        // «Testar Email» in Email Settings renders this view with placeholder
        // data only: show the values in force instead of «não definido».
        if (! empty($data['test']) && ! array_key_exists('euribor', $data)) {
            $data = \App\Console\Commands\SendSimulatorRatesReminder::currentValues() + $data;
        }
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Simuladores</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Lembrete mensal</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Atualizar taxas</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Está na altura de confirmar os valores usados pelos simuladores{{ !empty($data['month']) ? ' em ' . $data['month'] : '' }}:
                            a <strong>Euribor</strong>, a <strong>TAEG</strong> e o <strong>Imposto do Selo</strong>.
                            Se algum mudou, atualize-o para que as simulações continuem certas.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ VALORES ATUAIS ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <strong>Configurações Gerais — simulador Vida Habitação</strong><br>
                        <strong>Euribor padrão:</strong> {{ $data['euribor'] ?? $notDefined }}
                    </td>
                </tr>
                <tr>
                    <td style="padding: 0 20px 16px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <strong>Simulador de Crédito — Valores</strong><br>
                        <strong>Imposto do Selo — aquisição (verba 1.1):</strong> {{ $data['selo_aquisicao'] ?? $notDefined }}<br>
                        <strong>Imposto do Selo — crédito a menos de 5 anos (verba 17.1.2):</strong> {{ $data['selo_credito_ate_5_anos'] ?? $notDefined }}<br>
                        <strong>Imposto do Selo — crédito a 5 anos ou mais (verba 17.1.3):</strong> {{ $data['selo_credito_5_ou_mais_anos'] ?? $notDefined }}<br>
                        <strong>TAEG no simulador:</strong> {{ !empty($data['taeg_enabled']) ? 'mostrada' : 'desligada' }}
                        — exemplo representativo {{ !empty($data['taeg_has_example']) ? 'preenchido' : 'por preencher' }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ SIMULADOR DE CRÉDITO (sem página) ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <strong>Simulador de crédito — taxas de mercado</strong><br>
                        <strong>Euribor 6 meses:</strong> {{ $data['credito_euribor_6m'] ?? $notDefined }}<br>
                        <strong>Euribor 12 meses:</strong> {{ $data['credito_euribor_12m'] ?? $notDefined }}<br>
                        <strong>Spread:</strong> {{ $data['credito_spread'] ?? $notDefined }}<br>
                        <strong>TAN fixa:</strong> {{ $data['credito_tan_fixa'] ?? $notDefined }}<br>
                        <strong>TAN mista (período fixo{{ !empty($data['credito_mista_anos']) ? ' de ' . $data['credito_mista_anos'] . ' anos' : '' }}):</strong> {{ $data['credito_tan_mista'] ?? $notDefined }}<br>
                        <span style="color: #555555;">Estes valores não têm página de edição: são alterados pela equipa técnica no servidor. Se algum mudou, peça à equipa técnica que o atualize.</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if($canOpen)
        {{-- ============ BOTÕES ============ --}}
        <tr>
            <td align="center" style="padding: 24px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ route('admin.general-settings.index') }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Atualizar a Euribor (Vida Habitação)</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
        <tr>
            <td align="center" style="padding: 12px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ route('admin.credit-simulator-settings.index') }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Atualizar a TAEG e o Imposto do Selo</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @else
        <tr>
            <td style="padding: 14px 32px 0;">
                <p style="margin: 0; color: #000000; font-size: 13px; line-height: 1.6;">
                    A Euribor do simulador Vida Habitação está em <strong>Configurações Gerais</strong> e a TAEG e o
                    Imposto do Selo em <strong>Simulador de Crédito — Valores</strong>; estas páginas são atualizadas pelo CEO.
                    Se algum valor mudou, comunique-o ao CEO.
                </p>
            </td>
        </tr>
    @endif
@endsection

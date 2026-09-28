@extends('emails.layouts.gold-email')

@section('title', 'A sua simulação de crédito')
@section('preheader', 'Os cenários da simulação de crédito que fez no site da Liberdade Financeira.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Simulador de Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">A sua</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Simulação</span>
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
                        <p style="margin: 0 0 10px; color: #000000; font-size: 14px; line-height: 1.6;">
                            Olá{{ !empty($data['client_name']) ? ' ' . $data['client_name'] : '' }},
                        </p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Conforme pediu, aqui ficam os cenários da simulação que fez no nosso site para um
                            empréstimo de <strong>{{ number_format((float) ($data['loan_amount'] ?? 0), 2, ',', '.') }} €</strong>
                            a <strong>{{ $data['term_years'] ?? '' }} anos</strong>@if(!empty($data['acquisition_value'])),
                            para um imóvel de <strong>{{ number_format((float) $data['acquisition_value'], 2, ',', '.') }} €</strong>@endif.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CENÁRIOS ============ --}}
    @foreach(($data['scenarios'] ?? []) as $scenario)
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 14px 20px 6px; color: #000000; font-size: 15px; font-weight: 900; border-bottom: 1px solid #E6E6E6;">
                        {{ $scenario['label'] }}
                    </td>
                </tr>
                <tr>
                    <td style="padding: 12px 20px 16px; color: #000000; font-size: 13px; line-height: 1.8;">
                        <strong>Prestação mensal (período inicial):</strong> {{ $scenario['prestacao'] }} €<br>
                        <strong>TAN:</strong> {{ $scenario['tan'] }}@if(!empty($scenario['spread'])) · <strong>Spread:</strong> {{ $scenario['spread'] }}@endif<br>
                        <strong>Estrutura da taxa:</strong> {{ $scenario['estrutura'] }}<br>
                        <strong>Seguro de vida (mensal, indicativo):</strong> {{ $scenario['seguro_vida'] !== '' ? $scenario['seguro_vida'] . ' €' : 'indicativo indisponível' }}<br>
                        <strong>Impostos de escritura (IMT + Selo):</strong> {{ $scenario['impostos_escritura'] }} €<br>
                        <strong>Custos contratuais (comissões bancárias):</strong> {{ $scenario['custos_contratuais'] }} €<br>
                        <strong>DPA / escritura:</strong> {{ $scenario['dpa'] }} €
                        @if(!empty($data['taeg_enabled']))
                            <br><strong>TAEG:</strong> {{ $scenario['taeg'] !== null ? $scenario['taeg'] : ($scenario['taeg_note'] ?: 'n/d') }}
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endforeach

    {{-- ============ BOTÃO ============ --}}
    @if(!empty($data['financing_url']))
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                Quer transformar esta simulação numa proposta real? A nossa equipa de crédito compara as
                propostas de vários bancos por si, sem custos.
            </p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['financing_url'] }}" style="display: inline-block; padding: 13px 34px; color: #000000; font-size: 14px; font-weight: 900; text-decoration: none;">Falar com a L&amp;F</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    {{-- ============ NOTA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">
                Valores indicativos, calculados com os pressupostos do simulador à data do envio; não constituem
                uma proposta de crédito nem substituem a informação oficial (FINE) do banco.
                A prestação apresentada é a do período inicial de cada cenário — numa taxa variável, a prestação
                futura depende da evolução do indexante e não é projetada.
                @if(empty($data['imt_confirmed']))
                    Os impostos de escritura são estimativas.
                @endif
                @if(!empty($data['insurance_unavailable']))
                    O seguro de vida não pôde ser cotado neste momento e não está incluído nos valores.
                @endif
            </p>
        </td>
    </tr>
@endsection

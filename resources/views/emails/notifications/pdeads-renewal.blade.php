@extends('emails.layouts.gold-email')

@section('title', 'Renovação do Curso PDEADS')
@section('preheader', 'Há cursos PDEADS a renovar.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Equipa</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Renovação do Curso PDEADS</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">PDEADS</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">O curso PDEADS é válido durante {{ $data['validity_months'] ?? 12 }} meses a contar da data do curso. As pessoas abaixo precisam de o renovar.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @foreach ([
        'expired' => 'Curso expirado',
        'entering' => 'Expira nos próximos ' . ($data['warning_days'] ?? 60) . ' dias',
    ] as $listKey => $listTitle)
        @if (!empty($data[$listKey]))
        <tr>
            <td style="padding: 18px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">{{ $listTitle }}</p>
                            @foreach ($data[$listKey] as $person)
                                <strong>{{ $person['name'] ?? '' }}</strong>@if (!empty($person['role'])) ({{ $person['role'] }})@endif
                                — curso a {{ $person['course_on'] ?? '' }}, {{ $listKey === 'expired' ? 'expirou a' : 'expira a' }} {{ $person['expires_on'] ?? '' }}<br>
                            @endforeach
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
        @endif
    @endforeach

    @if (!empty($data['url']))
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                <tr>
                    <td style="background-color: #000000; border-radius: 30px; padding: 12px 28px;">
                        <a href="{{ $data['url'] }}" style="color: #FFFFFF; font-size: 14px; font-weight: 700; text-decoration: none;">Ver a lista de renovações</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Cada pessoa é avisada uma vez por data de validade. Quando a pessoa renovar o curso, grave a nova data na ficha dela: na lista de renovação, «Abrir ficha» leva ao campo Curso PDEADS. A partir daí os avisos voltam a contar.</p>
        </td>
    </tr>
@endsection

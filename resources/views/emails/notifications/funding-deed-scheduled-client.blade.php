@extends('emails.layouts.gold-email')

@section('title', 'Escritura agendada')
@section('preheader', 'A tua escritura está agendada. Aqui tens os contactos do teu gestor no banco.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Escritura</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">A tua escritura está</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Agendada</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                            A escritura do teu processo
                            @if(!empty($data['proposal_number']))<strong>N° GC {{ $data['proposal_number'] }}</strong>@endif
                            está agendada.
                        </p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Para tudo o que a escritura pede da parte do banco — documentos, valores, hora e local —
                            o teu contacto é o gestor do banco. Deixamos-te aqui os contactos dele.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @include('emails.partials.deed-bank-manager')

    {{-- ============ NOTA DE AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 13px; font-weight: bold; line-height: 1.5;">Caso tenhas alguma dúvida sobre o teu processo, a nossa equipa poderá ajudar.</p>
        </td>
    </tr>

    @include('emails.partials.contact-pills')

    @include('emails.partials.rgpd-withdraw-footer')
@endsection

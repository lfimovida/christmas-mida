@extends('emails.layouts.gold-email')

@section('title', 'Escritura agendada')
@section('preheader', 'Escritura agendada. O cliente recebeu os contactos do gestor do banco.')

@section('content')
    @php
        $proposalUrl = $data['proposal_detail_url'] ?? null;
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Escritura</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Escritura do cliente</p>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            A escritura
                            @if(!empty($data['client_name']))do cliente <strong>{{ $data['client_name'] }}</strong>@endif
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id'])) (processo <strong>{{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}</strong>)@endif
                            está agendada. O cliente recebeu estes contactos do gestor do banco: para o que a escritura pede da parte do banco, é com ele que se fala.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @include('emails.partials.deed-bank-manager')

    {{-- ============ BOTÃO ============ --}}
    @if($proposalUrl)
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $proposalUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver detalhe do processo</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection

@extends('emails.layouts.gold-email')

@section('title', 'Ata da Reunião')
@section('preheader', 'A ata da reunião a que enviou a Mida está pronta.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Mida</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Ata da Reunião</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 18px; font-weight: 900;">{{ $data['title'] ?? 'Reunião' }}</span>
                    </td>
                </tr>
            </table>
            @if(!empty($data['date']))
            <p style="margin: 10px 0 0; color: #555555; font-size: 13px;">{{ $data['date'] }}</p>
            @endif
        </td>
    </tr>

    {{-- ============ ATA ============ --}}
    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Ata</p>
                        {!! nl2br(e($data['minutes'] ?? '')) !!}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(!empty($data['url']))
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['url'] }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver a reunião na plataforma</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Ata gerada pela Mida a partir da transcrição da reunião. Reveja antes de a partilhar.</p>
        </td>
    </tr>
@endsection

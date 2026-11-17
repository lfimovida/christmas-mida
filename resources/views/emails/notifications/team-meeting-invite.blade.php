@extends('emails.layouts.gold-email')
{{-- LF-1772 (fatia 2): convite para reunião marcada nas Comunicações. --}}
@php
    $emailBrand = ($data['team'] ?? null) === 'imobiliario' ? 'real_estate' : null;
    $joinUrl = $data['join_url'] ?? null;
    $consentUrl = $data['consent_url'] ?? null;
@endphp

@section('title', 'Convite para reunião')
@section('preheader', 'Reunião marcada para ' . ($data['when'] ?? '') . '.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Convite para reunião</p>
        </td>
    </tr>

    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td style="padding: 26px 28px; color: #000000; font-size: 14px; line-height: 1.7;">
                        <p style="margin: 0 0 12px; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ' ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0 0 12px;">
                            Marcámos uma reunião consigo por <strong>{{ $data['platform_label'] ?? '' }}</strong>
                            para <strong>{{ $data['when'] ?? '' }}</strong> (hora de Portugal continental).
                        </p>
                        @if(!empty($data['consultant_name']))
                            <p style="margin: 0;">Quem o vai receber: <strong>{{ $data['consultant_name'] }}</strong>.</p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if($joinUrl)
        <tr>
            <td align="center" style="padding: 26px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $joinUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Entrar na Reunião</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- Só quando a Mida vai fazer a ata e o cliente ainda não deu o
         consentimento: pedido uma vez por registo (André, 15/11). --}}
    @if($consentUrl)
        <tr>
            <td style="padding: 22px 32px 0;">
                <p style="margin: 0 0 10px; color: #000000; font-size: 14px; line-height: 1.6;">
                    Gostaríamos que a Mida, a assistente da L&amp;F, participasse na reunião para a gravar, transcrever e fazer a ata.
                    Só o fará com a sua autorização, que pode retirar a qualquer momento na mesma página.
                </p>
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="border: 2px solid #E2A90C; border-radius: 30px;">
                            <a href="{{ $consentUrl }}" style="display: inline-block; padding: 12px 28px; color: #000000; font-size: 14px; font-weight: bold; text-decoration: none;">Autorizar ou Recusar a Gravação</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    @include('emails.partials.help-contacts', ['helpIntro' => 'Caso tenha alguma dúvida, a nossa equipa poderá ajudar.'])

    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. |</p>
        </td>
    </tr>
    @include('emails.partials.rgpd-withdraw-footer', ['formal' => true])
@endsection

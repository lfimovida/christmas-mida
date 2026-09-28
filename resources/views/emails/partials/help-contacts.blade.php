{{-- Bloco "precisa de ajuda" — contactos em destaque no corpo do email (espelha os designs). --}}
@php
    // LF-100134: nos emails de cliente de um processo de crédito, $footerContact
    // traz os contactos da GC atribuída (por campo); em todos os outros emails a
    // variável não vem e ficam os contactos genéricos da empresa.
    $footerContact = ($footerContact ?? []) + config('mail.footer_contacts');
    $helpAddress = 'Rua João Pinto Delgado, Lote 17, 6º 9.D, 8500-326 Portimão';

    // Real-estate emails ($emailBrand = 'real_estate') point the owner to the
    // real-estate team, not to the credit one.
    if (($emailBrand ?? null) === 'real_estate') {
        $footerContact = ['phone' => config('real_estate_mediator.phone'), 'email' => config('real_estate_mediator.email')];
        $helpAddress = config('real_estate_mediator.address');
    }
@endphp
<tr>
    <td align="center" style="padding: 26px 32px 0;">
        <p style="margin: 0 0 16px; color: #000000; font-size: 14px; line-height: 1.6;">{{ $helpIntro ?? 'Caso tenhas alguma dúvida na obtenção dos documentos, a nossa equipa poderá ajudar.' }}</p>

        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
            <tr>
                <td style="padding: 0 6px;">
                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                        <tr>
                            <td style="padding: 11px 16px; vertical-align: middle;"><img src="{{ asset('img/email/phone.png') }}" alt="Tel" width="16" style="vertical-align: middle; border: 0;">&nbsp;<span style="color: #000000; font-size: 13px;">{{ $footerContact['phone'] }}</span></td>
                        </tr>
                    </table>
                </td>
                <td style="padding: 0 6px;">
                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                        <tr>
                            <td style="padding: 11px 16px; vertical-align: middle;"><img src="{{ asset('img/email/email.png') }}" alt="Email" width="16" style="vertical-align: middle; border: 0;">&nbsp;<span style="color: #000000; font-size: 13px;">{{ $footerContact['email'] }}</span></td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 10px auto 0;">
            <tr>
                <td style="background-color: #E6E6E6; border-radius: 12px; padding: 11px 16px; vertical-align: middle;">
                    <img src="{{ asset('img/email/location.png') }}" alt="Morada" width="16" style="vertical-align: middle; border: 0;">&nbsp;<span style="color: #000000; font-size: 13px;">{{ $helpAddress }}</span>
                </td>
            </tr>
        </table>
    </td>
</tr>

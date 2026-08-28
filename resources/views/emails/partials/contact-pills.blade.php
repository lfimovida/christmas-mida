{{-- ============ CONTACTOS (pills com ícone circular dourado, design XD) ============ --}}
@php
    // LF-100134: nos emails de cliente de um processo de crédito, $footerContact
    // traz os contactos da GC atribuída (por campo); em todos os outros emails a
    // variável não vem e ficam os contactos genéricos da empresa.
    $footerContact = ($footerContact ?? []) + config('mail.footer_contacts');
@endphp
<tr>
    <td align="center" style="padding: 24px 32px 0;">
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
            <tr>
                <td align="center" style="padding: 0 8px;">
                    <img src="{{ asset('img/email/contact-phone-gold.png') }}" alt="Tel" width="28" style="display: block; margin: 0 auto; width: 28px; height: auto; border: 0;">
                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: -14px auto 0;">
                        <tr>
                            <td style="background-color: #E6E6E6; border-radius: 12px; padding: 20px 18px 11px;">
                                <span style="color: #000000; font-size: 13px;">{{ $footerContact['phone'] }}</span>
                            </td>
                        </tr>
                    </table>
                </td>
                <td align="center" style="padding: 0 8px;">
                    <img src="{{ asset('img/email/contact-email-gold.png') }}" alt="Email" width="28" style="display: block; margin: 0 auto; width: 28px; height: auto; border: 0;">
                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: -14px auto 0;">
                        <tr>
                            <td style="background-color: #E6E6E6; border-radius: 12px; padding: 20px 18px 11px;">
                                <span style="color: #000000; font-size: 13px;">{{ $footerContact['email'] }}</span>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 16px 0 0;">
            <tr>
                <td align="center">
                    <img src="{{ asset('img/email/contact-location-gold.png') }}" alt="Morada" width="28" style="display: block; margin: 0 auto; width: 28px; height: auto; border: 0;">
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: -14px 0 0;">
                        <tr>
                            <td align="center" style="background-color: #E6E6E6; border-radius: 12px; padding: 20px 18px 11px;">
                                <span style="color: #000000; font-size: 13px; line-height: 1.5;">Rua João Pinto Delgado, Lote 17, 6º 9.D, caixa 609 - Urbanização Encosta do Vau da Rocha, 8500-326 Portimão</span>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </td>
</tr>

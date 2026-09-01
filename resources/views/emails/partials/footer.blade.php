{{-- ============ RODAPÉ — CONTACTOS ============ --}}
@php
    // LF-100134: nos emails de cliente de um processo de crédito, $footerContact
    // traz os contactos da GC atribuída (por campo); em todos os outros emails a
    // variável não vem e ficam os contactos genéricos da empresa.
    $footerContact = ($footerContact ?? []) + config('mail.footer_contacts');
@endphp
<tr>
    <td style="padding: 24px 32px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
            <tr>
                <td style="vertical-align: top;">
                    <p style="margin: 0 0 12px; color: #000000; font-size: 14px; font-weight: bold;">Liberdade Financeira, Lda.</p>

                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 8px;">
                        <tr>
                            <td style="padding-right: 8px; vertical-align: middle;"><img src="{{ asset('img/email/phone.png') }}" alt="Tel" width="18" style="display: block; width: 18px; height: auto; border: 0;"></td>
                            <td style="padding-right: 18px; vertical-align: middle; color: #000000; font-size: 12px;">{{ $footerContact['phone'] }}</td>
                            <td style="padding-right: 8px; vertical-align: middle;"><img src="{{ asset('img/email/email.png') }}" alt="Email" width="18" style="display: block; width: 18px; height: auto; border: 0;"></td>
                            <td style="vertical-align: middle; color: #000000; font-size: 12px;">{{ $footerContact['email'] }}</td>
                        </tr>
                    </table>

                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 14px;">
                        <tr>
                            <td style="padding-right: 8px; vertical-align: middle;"><img src="{{ asset('img/email/location.png') }}" alt="Morada" width="18" style="display: block; width: 18px; height: auto; border: 0;"></td>
                            <td style="vertical-align: middle; color: #000000; font-size: 12px;">Rua João Pinto Delgado, 8500-326 Portimão</td>
                        </tr>
                    </table>

                    <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                        <tr>
                            <td style="padding-right: 10px;"><a href="https://www.facebook.com/seguroslf" target="_blank" rel="noopener noreferrer"><img src="{{ asset('img/email/facebook.png') }}" alt="Facebook" width="26" style="display: block; width: 26px; height: auto; border: 0;"></a></td>
                            <td style="padding-right: 10px;"><a href="https://www.instagram.com/lf_seguros_financiamentos/" target="_blank" rel="noopener noreferrer"><img src="{{ asset('img/email/instagram.png') }}" alt="Instagram" width="26" style="display: block; width: 26px; height: auto; border: 0;"></a></td>
                            <td style="padding-right: 10px;"><a href="https://wa.me/351912653866" target="_blank" rel="noopener noreferrer"><img src="{{ asset('img/email/whatsapp.png') }}" alt="WhatsApp" width="26" style="display: block; width: 26px; height: auto; border: 0;"></a></td>
                            <td><a href="https://pt.linkedin.com/company/grupolf" target="_blank" rel="noopener noreferrer"><img src="{{ asset('img/email/linkedin.png') }}" alt="LinkedIn" width="26" style="display: block; width: 26px; height: auto; border: 0;"></a></td>
                        </tr>
                    </table>
                </td>
                <td width="110" style="vertical-align: bottom; text-align: right;">
                    <img src="{{ asset('img/email/footer_logo.png') }}" alt="" width="86" style="display: inline-block; width: 86px; height: auto; border: 0;">
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ============ RODAPÉ — BARRA LEGAL ============ --}}
<tr>
    <td style="padding: 16px 0 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#000000" style="background-color: #000000;">
            <tr>
                <td style="padding: 20px 32px; color: #FFFFFF; font-size: 10px; line-height: 1.6;">
                    Intermediação de Crédito: Serviços prestados por LIBERDADE FINANCEIRA, LDA (NIF 517750201), pertencente ao GRUPO LIBERDADE FINANCEIRA. Registo BdP n.º 0007611. Sede: Rua João Pinto Delgado, Lote 17, 6º 9.D, 8500-326 Portimão. Mutuantes: Caixa Geral de Depósitos, S.A.; Banco BPI, S.A.; Banco Santander Totta, S.A.; Unión de Créditos Inmobiliarios, Sucursal em Portugal; Caixa Central – Caixa Central de Crédito Agrícola Mútuo, C.R.L.; Bankinter, S.A. - Sucursal em Portugal; Novo Banco, S.A. É proibida a receção ou entrega de valores aos consumidores no âmbito desta atividade. Supervisão: Banco de Portugal.
                </td>
            </tr>
        </table>
    </td>
</tr>

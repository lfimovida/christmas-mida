{{-- ============ CORPO PARTILHADO — FINANCIAMENTO TERMINADO ============
     Layout do XD "Email - Financiamento Descontinuado/Recusado/Cancelado".
     Usado por funding-documents-expired (Cancelado automático) e
     funding-cancelled-client (Cancelado/Descontinuado manual + RGPD).
     Espera: $status ('Descontinuado'|'Recusado'|'Cancelado'), $reason (opcional). --}}

{{-- ============ TÍTULO ============ --}}
<tr>
    <td align="center" style="padding: 4px 32px 0;">
        <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
        <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">O teu financiamento foi</p>
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
            <tr>
                <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                    <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $status }}</span>
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ============ CARD DE INTRO + RGPD ============ --}}
<tr>
    <td style="padding: 28px 32px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
            <tr>
                <td align="center" style="padding: 26px 28px;">
                    <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                    <p style="margin: 0 0 16px; color: #000000; font-size: 14px; line-height: 1.6;">
                        No seguimento do teu pedido de análise de crédito, informamos que o teu processo foi formalmente <strong>{{ mb_strtolower($status) }}</strong> e arquivado no nosso sistema.@if(!empty($reason)) Esta ação deveu-se a <strong>{{ $reason }}</strong>.@endif
                    </p>
                    <p style="margin: 0 0 6px; color: #000000; font-size: 14px; font-weight: bold;">O que acontece aos teus dados agora?</p>
                    <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                        A tua privacidade é a nossa prioridade. Em total conformidade com o Regulamento Geral sobre a Proteção de Dados (RGPD), todos os documentos que nos enviaste anteriormente foram eliminados de forma permanente e segura do nosso sistema ativo. O registo digital do teu consentimento inicial será mantido apenas em arquivo interno para segurança e histórico legal, assegurando totalmente o teu direito ao esquecimento.
                    </p>
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ============ CARD "CONTINUAR A POUPAR" + SIMULADORES ============ --}}
<tr>
    <td style="padding: 18px 32px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
            <tr>
                <td align="center" style="padding: 26px 22px 22px;">
                    <p style="margin: 0 0 12px; color: #000000; font-size: 15px; font-weight: bold;">Sabias que podes continuar a poupar connosco?</p>
                    <p style="margin: 0 0 18px; color: #000000; font-size: 14px; line-height: 1.6;">
                        Mesmo que o teu financiamento tenha parado, a nossa equipa de especialistas pode ajudar-te a proteger o que mais importa e a reduzir as tuas faturas mensais. No Grupo L&amp;F, temos vários seguros para te ajudar a encontrar as melhores coberturas aos preços mais baixos.
                    </p>
                    <p style="margin: 0 0 14px; color: #000000; font-size: 14px; font-weight: bold;">Faz a tua simulação:</p>

                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                        <tr>
                            <td width="50%" style="padding: 0 6px 12px 0;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFFFFF; border-radius: 12px;">
                                    <tr>
                                        <td align="center" style="padding: 20px 12px;">
                                            <a href="{{ url('/publico/simular/vida-habitacao') }}" target="_blank" rel="noopener noreferrer" style="text-decoration: none;">
                                                <img src="{{ asset('img/email/seguro-vida-habitacao.png') }}" alt="" width="40" style="display: block; margin: 0 auto 10px; width: 40px; height: auto; border: 0;">
                                                <span style="color: #000000; font-size: 13px; line-height: 1.4;">Seguro de<br>Vida Habitação</span>
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                            <td width="50%" style="padding: 0 0 12px 6px;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFFFFF; border-radius: 12px;">
                                    <tr>
                                        <td align="center" style="padding: 20px 12px;">
                                            <a href="{{ url('/publico/simular/vida-pleno') }}" target="_blank" rel="noopener noreferrer" style="text-decoration: none;">
                                                <img src="{{ asset('img/email/seguro-vida-pleno.png') }}" alt="" width="40" style="display: block; margin: 0 auto 10px; width: 40px; height: auto; border: 0;">
                                                <span style="color: #000000; font-size: 13px; line-height: 1.4;">Seguro de<br>Vida Pleno</span>
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        <tr>
                            <td width="50%" style="padding: 0 6px 0 0;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFFFFF; border-radius: 12px;">
                                    <tr>
                                        <td align="center" style="padding: 20px 12px;">
                                            <a href="{{ url('/publico/simular/saude-rvs') }}" target="_blank" rel="noopener noreferrer" style="text-decoration: none;">
                                                <img src="{{ asset('img/email/seguro-saude.png') }}" alt="" width="40" style="display: block; margin: 0 auto 10px; width: 40px; height: auto; border: 0;">
                                                <span style="color: #000000; font-size: 13px; line-height: 1.4;">Seguro de<br>Saúde</span>
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                            <td width="50%" style="padding: 0 0 0 6px;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFFFFF; border-radius: 12px;">
                                    <tr>
                                        <td align="center" style="padding: 20px 12px;">
                                            <a href="{{ url('/publico/simular/acidentes-pessoais') }}" target="_blank" rel="noopener noreferrer" style="text-decoration: none;">
                                                <img src="{{ asset('img/email/seguro-acidentes.png') }}" alt="" width="40" style="display: block; margin: 0 auto 10px; width: 40px; height: auto; border: 0;">
                                                <span style="color: #000000; font-size: 13px; line-height: 1.4;">Seguro de<br>Acidentes Pessoais</span>
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ============ CTA SITE ============ --}}
<tr>
    <td align="center" style="padding: 22px 32px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E2A90C; border-radius: 16px;">
            <tr>
                <td align="center" style="padding: 18px 24px;">
                    <a href="https://www.lfimovida.pt" target="_blank" rel="noopener noreferrer" style="color: #FFFFFF; font-size: 14px; font-weight: bold; text-decoration: none;">Ou visita o nosso site para mais informações: <span style="text-decoration: underline;">www.lfimovida.pt</span></a>
                </td>
            </tr>
        </table>
    </td>
</tr>

@include('emails.partials.social-follow')

{{-- ============ CARD DE AJUDA ============ --}}
<tr>
    <td style="padding: 24px 32px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
            <tr>
                <td align="center" style="padding: 22px 28px;">
                    <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Caso tenhas alguma dúvida na obtenção dos documentos, a nossa equipa poderá ajudar.</p>
                    <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Com os melhores cumprimentos,<br>Equipa L&amp;F</p>
                </td>
            </tr>
        </table>
    </td>
</tr>

@include('emails.partials.contact-pills')

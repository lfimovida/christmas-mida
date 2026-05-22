<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>A tua privacidade é importante para nós</title>
</head>
<body style="font-family: sans-serif; background: #B8E6F5; padding: 30px;">
    <div style="max-width: 600px; margin: auto; background: white; border-radius: 8px; padding: 40px;">
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ asset('img/logo-black.svg') }}" alt="Grupo L&amp;F" style="height: 50px;">
        </div>

        <h2 style="color: #111; font-weight: bold; text-align: center; margin-bottom: 24px;">
            A tua privacidade é importante para nós
        </h2>

        @if(!empty($data['client_name']))
            <h3 style="text-align: center; color: #111; font-weight: bold; margin-bottom: 24px;">
                Olá, {{ $data['client_name'] }}!
            </h3>
        @else
            <h3 style="text-align: center; color: #111; font-weight: bold; margin-bottom: 24px;">
                Olá!
            </h3>
        @endif

        <p style="text-align: center; color: #333; line-height: 1.5;">
            Para podermos analisar e dar seguimento ao teu pedido de análise de crédito,
            precisamos da tua autorização para tratar os teus dados pessoais.
        </p>

        {{-- Lista de dados que serão tratados (transparência RGPD Art. 13) --}}
        <p style="text-align: center; color: #333; line-height: 1.5; margin-top: 24px; margin-bottom: 12px;">
            Lista de dados que vais consentir que tratemos:
        </p>
        <table cellspacing="8" cellpadding="0" style="margin: 0 auto;">
            <tr>
                <td>
                    <div style="background: #ECECEC; border-radius: 999px; padding: 10px 28px; text-align: center; color: #333; font-size: 14px; min-width: 180px;">
                        Nome
                    </div>
                </td>
                <td>
                    <div style="background: #ECECEC; border-radius: 999px; padding: 10px 28px; text-align: center; color: #333; font-size: 14px; min-width: 180px;">
                        Email
                    </div>
                </td>
            </tr>
            <tr>
                <td>
                    <div style="background: #ECECEC; border-radius: 999px; padding: 10px 28px; text-align: center; color: #333; font-size: 14px; min-width: 180px;">
                        NIF
                    </div>
                </td>
                <td>
                    <div style="background: #ECECEC; border-radius: 999px; padding: 10px 28px; text-align: center; color: #333; font-size: 14px; min-width: 180px;">
                        Contacto Telefónico
                    </div>
                </td>
            </tr>
        </table>

        <p style="text-align: center; color: #333; line-height: 1.5; margin-top: 24px;">
            Sem este consentimento não podemos prosseguir com a análise do teu processo,
            e a proposta será automaticamente recusada <strong>após 7 dias</strong>.
        </p>

        <div style="text-align: center; margin: 30px 0 16px;">
            <a href="{{ $data['signing_url'] ?? '#' }}"
               style="background-color: #C5933A; color: #111; padding: 14px 32px;
                      text-decoration: none; border-radius: 30px; font-weight: bold;
                      display: inline-block;">
                Autorizar e avançar
            </a>
        </div>

        <p style="text-align: center; color: #333; line-height: 1.5; font-size: 13px; margin-top: 24px;">
            Ao clicar em "Autorizar e avançar", permites que a
            <strong>Liberdade Financeira Lda.</strong> utilize as tuas informações
            exclusivamente para os fins desta proposta de crédito — incluindo a partilha
            com os mutuantes parceiros indicados no rodapé — de acordo com a nossa
            <a href="{{ route('privacy-policy') }}" target="_blank" rel="noopener noreferrer" style="color: #C5933A; font-weight: bold; text-decoration: underline;">Política de Privacidade</a>.
        </p>

        <p style="text-align: center; color: #333; line-height: 1.5; font-size: 13px;">
            Poderás <strong style="color: #C5933A;">retirar o teu consentimento</strong>
            através do email de confirmação ou contactando o consultor responsável pelo teu processo.
        </p>

        <div style="text-align: center; margin-top: 24px;">
            <a href="{{ $data['signing_url'] ?? '#' }}"
               style="color: #C5933A; text-decoration: underline; font-size: 14px;">
                Não autorizo
            </a>
        </div>

        <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">

        <p style="font-size: 12px; color: #999; text-align: center;">
            Este pedido foi gerado automaticamente.
            Se recebeste este email por engano, ignora-o ou contacta o teu consultor.
        </p>
    </div>
</body>
</html>

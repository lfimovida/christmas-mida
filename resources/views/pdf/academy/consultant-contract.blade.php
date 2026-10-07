<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Contrato de Consultor — Minuta</title>
    <style>
        @page { margin: 22mm 18mm 20mm 18mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10.5pt; color: #222; line-height: 1.45; }
        .minuta {
            border: 2px dashed #b45309; background: #fffbeb; color: #92400e;
            padding: 8px 12px; margin-bottom: 14px; font-weight: bold; font-size: 10pt; text-align: center;
        }
        h1 { font-size: 15pt; text-align: center; margin: 0 0 4px 0; letter-spacing: 0.5px; }
        .subtitle { text-align: center; font-size: 9.5pt; color: #555; margin-bottom: 16px; }
        h2 { font-size: 11pt; margin: 16px 0 6px 0; border-bottom: 1px solid #ccc; padding-bottom: 3px; }
        table.dados { width: 100%; border-collapse: collapse; margin-top: 4px; }
        table.dados td { padding: 4px 6px; border: 1px solid #ddd; vertical-align: top; }
        table.dados td.k { width: 34%; background: #f5f5f5; font-weight: bold; }
        .blank { color: #9a3412; font-style: italic; }
        .placeholder { background: #fef3c7; color: #92400e; padding: 1px 3px; }
        p { margin: 5px 0; text-align: justify; }
        .assinaturas { width: 100%; margin-top: 34px; border-collapse: collapse; }
        .assinaturas td { width: 50%; padding: 0 12px; text-align: center; vertical-align: bottom; }
        .linha { border-top: 1px solid #333; margin-top: 46px; padding-top: 4px; font-size: 9pt; }
        .rodape { margin-top: 18px; font-size: 8.5pt; color: #666; }
    </style>
</head>
<body>
@php
    $v = function ($value) {
        $value = trim((string) $value);
        return $value !== ''
            ? e($value)
            : '<span class="blank">____________________ (a preencher)</span>';
    };
@endphp

    <div class="minuta">MINUTA — texto a confirmar pela L&amp;F</div>

    <h1>CONTRATO DE PRESTAÇÃO DE SERVIÇOS DE CONSULTOR</h1>
    <div class="subtitle">Minuta gerada automaticamente pela plataforma em {{ $data_emissao }} — cargo: {{ $cargo }}</div>

    <h2>Primeira Outorgante</h2>
    <p>
        <span class="placeholder">[DENOMINAÇÃO SOCIAL DA L&amp;F — a confirmar]</span>, pessoa coletiva n.º
        <span class="placeholder">[NIPC — a confirmar]</span>, com sede em
        <span class="placeholder">[SEDE — a confirmar]</span>, neste ato representada por
        <span class="placeholder">[REPRESENTANTE LEGAL — a confirmar]</span>, adiante designada por «L&amp;F».
    </p>

    <h2>Segundo Outorgante (dados da inscrição)</h2>
    <table class="dados">
        <tr><td class="k">Nome completo</td><td>{!! $v($nome) !!}</td></tr>
        <tr><td class="k">Data de nascimento</td><td>{!! $v($data_nascimento) !!}</td></tr>
        <tr><td class="k">NIF</td><td>{!! $v($nif) !!}</td></tr>
        <tr><td class="k">Cartão de Cidadão n.º</td><td>{!! $v($numero_cc) !!}</td></tr>
        <tr><td class="k">Validade do CC</td><td>{!! $v($validade_cc) !!}</td></tr>
        <tr><td class="k">Morada</td><td>{!! $v($morada) !!}</td></tr>
        <tr><td class="k">Código postal / Localidade</td><td>{!! $v($codigo_postal_localidade) !!}</td></tr>
        <tr><td class="k">Email</td><td>{!! $v($email) !!}</td></tr>
        <tr><td class="k">Telemóvel</td><td>{!! $v($telemovel) !!}</td></tr>
        <tr><td class="k">IBAN</td><td>{!! $v($iban) !!}</td></tr>
    </table>

    <h2>Cláusula 1.ª — Objeto</h2>
    <p><span class="placeholder">[TEXTO A FORNECER PELA L&amp;F — objeto do contrato, natureza da colaboração como {{ $cargo }}, exclusividade / não exclusividade.]</span></p>

    <h2>Cláusula 2.ª — Remuneração e comissões</h2>
    <p><span class="placeholder">[TEXTO A FORNECER PELA L&amp;F — regime de comissões, prazos de pagamento, IBAN indicado acima.]</span></p>

    <h2>Cláusula 3.ª — Duração e cessação</h2>
    <p><span class="placeholder">[TEXTO A FORNECER PELA L&amp;F — data de início, duração, aviso prévio.]</span></p>

    <h2>Cláusula 4.ª — Confidencialidade e proteção de dados</h2>
    <p><span class="placeholder">[TEXTO A FORNECER PELA L&amp;F — dever de sigilo, RGPD, tratamento dos dados do Segundo Outorgante e dos clientes.]</span></p>

    <h2>Cláusula 5.ª — Disposições finais</h2>
    <p><span class="placeholder">[TEXTO A FORNECER PELA L&amp;F — lei aplicável, foro, número de exemplares.]</span></p>

    <p style="margin-top:14px;">Feito em <span class="placeholder">[LOCAL]</span>, aos {{ $data_emissao }}.</p>

    <table class="assinaturas">
        <tr>
            <td><div class="linha">Pela L&amp;F (Primeira Outorgante)</div></td>
            <td><div class="linha">O Segundo Outorgante<br>{{ $nome !== '' ? $nome : '' }}</div></td>
        </tr>
    </table>

    <div class="rodape">
        Depois de assinar, devolva este contrato em PDF juntamente com uma cópia do BI/CC na sua área de formando
        (Academia → O Meu Contrato). O acesso à plataforma é atribuído depois de a Academia validar a assinatura.
    </div>
</body>
</html>

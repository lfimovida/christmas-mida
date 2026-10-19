<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Contrato entre Agentes de Seguros e PDEADS</title>
    <style>
        @page { margin: 20mm 20mm 18mm 20mm; }
        body { font-family: "DejaVu Serif", serif; font-size: 12pt; color: #000; line-height: 1.28; }
        h1 { font-size: 13pt; text-align: center; font-weight: bold; margin: 0 0 14px 0; text-transform: uppercase; }
        .outorgantes-label { font-weight: bold; margin: 0 0 6px 0; }
        .clausula { text-align: center; font-weight: bold; margin: 11px 0 0 0; page-break-after: avoid; }
        .epigrafe { text-align: center; font-weight: bold; font-style: italic; margin: 0 0 4px 0; page-break-after: avoid; }
        p { margin: 3px 0; text-align: justify; }
        ol.alineas { margin: 3px 0 3px 0; padding-left: 28px; list-style: none; counter-reset: alinea; }
        ol.alineas > li { margin: 3px 0; text-align: justify; position: relative; counter-increment: alinea; }
        ol.alineas > li:before { content: counter(alinea, lower-alpha) ") "; position: absolute; left: -22px; }
        .blank { font-style: italic; }
        .assinaturas { margin-top: 24px; page-break-inside: avoid; }
        .assinaturas p { margin: 18px 0 0 0; }
        .sig-line { border-top: 1px solid #000; width: 90%; margin-top: 24px; }
    </style>
</head>
<body>
@php
    $v = function ($value) {
        $value = trim((string) $value);
        return $value !== '' ? e($value) : '<span class="blank">____________________</span>';
    };
    $residencia = trim(trim((string) $morada) . (trim((string) $codigo_postal_localidade) !== '' ? ', ' . trim((string) $codigo_postal_localidade) : ''));
@endphp

    <h1>Contrato entre Agentes de Seguros e PDEADS</h1>

    <p class="outorgantes-label">OUTORGANTES:</p>

    <p>Entre</p>

    <p><strong>PRIMEIRO:</strong> Grupo Liberdade Financeira, Lda, com sede na Rua Padre Américo n.º 300, 5000-761 Vila Real, titular do cartão de identificação de pessoa coletiva n.º 515326720, matriculada na Conservatória do Registo Comercial de Vila Real sob o n.º 515326720, com o capital social de € 5.000, mediador de seguros com a categoria de agente de seguros, nos termos da alínea a) do n.º 1 do artigo 9.º do regime jurídico da distribuição de seguros (RJDS) aprovado em anexo à Lei n.º 7/2019, de 16 de janeiro, vulgo &ldquo;Lei da Distribuição de Seguros (LDS), inscrito no registo da Autoridade de Supervisão de Seguros e Fundos de Pensões (ASF) sob o n.º. 419555048 e doravante designado por &ldquo;PRIMEIRO OUTORGANTE&rdquo;;</p>

    <p>e</p>

    <p><strong>SEGUNDO:</strong> {!! $v($nome) !!}, com residência fiscal sito em {!! $residencia !== '' ? e($residencia) : '<span class="blank">____________________</span>' !!}, portador do cartão de cidadão n.º {!! $v($numero_cc) !!}, válido até {!! $v($validade_cc) !!}, contribuinte n.º {!! $v($nif) !!} e doravante designado por &ldquo;SEGUNDO OUTORGANTE&rdquo;.</p>

    <p>Celebram entre si, livremente e de boa-fé, o presente Contrato, na modalidade de Pessoas Diretamente Envolvidas na Atividade de Distribuição de Seguros, doravante e abreviadamente &ldquo;PDEADS&rdquo;, o qual se fica a reger pelo regime jurídico da distribuição de seguros (RJDS) aprovado em anexo à Lei n.º 7/2019, de 16 de janeiro, vulgo &ldquo;Lei da Distribuição de Seguros (LDS), pela Norma Regulamentar n.º 13/2020-R, de 30 de dezembro, e nos termos e condições constantes das Cláusulas e Condições Gerais seguintes e das Condições Particulares, a cujo integral cumprimento reciprocamente se obrigam:</p>

    <p class="clausula">Cláusula 1.ª</p>
    <p class="epigrafe">Fim contratual</p>
    <p>1. O presente contrato tem por objeto a prestação da atividade de distribuição de seguros e de produtos relacionados com seguros do &ldquo;SEGUNDO OUTORGANTE&rdquo;, nos ramos &ldquo;Vida&rdquo; e &ldquo;Não Vida&rdquo;, conforme possua a qualificação adequada legalmente exigida.</p>
    <p>2. O &ldquo;SEGUNDO OUTORGANTE&rdquo; é uma «pessoa diretamente envolvida na atividade de distribuição de seguros ou de resseguros» do &ldquo;PRIMEIRO OUTORGANTE&rdquo; e a este ligada através do presente contrato enquanto trabalhador independente e não subordinado e que ao serviço do &ldquo;PRIMEIRO OUTORGANTE&rdquo; exerce ou participa no exercício da atividade de distribuição/mediação de seguros ou de resseguros, por conta do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, em qualquer caso, com interlocução direta com os clientes deste último.</p>
    <p>3. O &ldquo;SEGUNDO OUTORGANTE&rdquo; exercerá a sua atividade em regime de exclusividade, nos ramos Vida e não vida – Seguros Seguros de Saúde, Acidentes Pessoais, Vida Risco e Vida Habitação, nos termos do Anexo I ao presente contrato e do qual faz parte integrante, não podendo atuar em representação ou colaborar com quaisquer outros distribuidores/mediadores de seguros ou de resseguros.</p>
    <p>4. No exercício da sua atividade o &ldquo;SEGUNDO OUTORGANTE&rdquo; deverá agir, com as necessárias adaptações, em conformidade com as disposições legais e regulamentares que disciplinam a atividade seguradora, em sentido lato, e a atividade de distribuição/mediação de seguros, em sentido estrito, obrigando-se a exercer e a prestar a sua atividade de distribuição de seguros, em nome e por conta, do &quot;PRIMEIRO OUTORGANTE&quot;.</p>
    <p>5. Sem prejuízo do disposto no n.º 1 da presente cláusula, o &ldquo;SEGUNDO OUTORGANTE&rdquo; pode prestar os seus serviços em todas as modalidades ou produtos que o &ldquo;PRIMEIRO OUTORGANTE&rdquo; esteja autorizado pela Autoridade de Supervisão de Seguros e Fundos de Pensões a intermediar.</p>

    <p class="clausula">Cláusula 2.ª</p>
    <p class="epigrafe">Autonomia</p>
    <p>1. No cumprimento das suas obrigações, o &ldquo;SEGUNDO OUTORGANTE&rdquo; exercerá de modo livre, autónomo e independente, em termos estáveis e duradouros, a atividade de distribuição de seguros, não se estabelecendo nem se admitindo qualquer vínculo de subordinação jurídica ao &ldquo;PRIMEIRO OUTORGANTE&rdquo;.</p>
    <p>2. O &ldquo;SEGUNDO OUTORGANTE&rdquo; não é trabalhador nem integra a organização do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, não existindo, entre aquele e este, qualquer dependência laboral ou societária.</p>
    <p>3. O &ldquo;SEGUNDO OUTORGANTE&rdquo; não tem poderes de representação do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, não pode celebrar contratos em nome do &ldquo;PRIMEIRO OUTORGANTE&rdquo; e não pode emitir recibos de quitação em nome do &ldquo;PRIMEIRO OUTORGANTE&rdquo;.</p>
    <p>4. Ficam a cargo do &ldquo;SEGUNDO OUTORGANTE&rdquo; todas as despesas incorridas no exercício da sua atividade.</p>
    <p>5. As obrigações do &ldquo;SEGUNDO OUTORGANTE&rdquo; em relação ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; são apenas as que resultam do presente contrato e da legislação aplicável e, nomeadamente, com as necessárias adaptações, das disposições legais e regulamentares relativas ao acesso e exercício da atividade de distribuição/mediação de seguros.</p>

    <p class="clausula">Cláusula 3.ª</p>
    <p class="epigrafe">Âmbito temporal</p>
    <p>O presente contrato tem a duração de um ano, a contar desde a sua assinatura, sendo renovável por iguais períodos, exceto se qualquer das partes se opuser à renovação, mediante comunicação por escrito, por parte do SEGUNDO OUTORGANTE, através de carta registada com aviso de receção e, por parte do PRIMEIRO OUTORGANTE, através de e-mail, com a antecedência mínima de trinta dias.</p>

    <p class="clausula">Cláusula 4.ª</p>
    <p class="epigrafe">Âmbito territorial</p>
    <p>A atividade do &ldquo;SEGUNDO OUTORGANTE&rdquo; será exercida em todo o território português e no território dos Estados Membros da União Europeia onde o &ldquo;SEGUNDO OUTORGANTE&rdquo; e o &ldquo;PRIMEIRO OUTORGANTE&rdquo; estejam em condições de exercer as suas atividades.</p>

    <p class="clausula">Cláusula 5.ª</p>
    <p class="epigrafe">Objeto contratual a título principal</p>
    <p>1. Pelo presente contrato e a título principal, o &ldquo;SEGUNDO OUTORGANTE&rdquo; obriga-se, em nome e por conta do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, a praticar todos os atos necessários ou convenientes à prospeção de mercado, à apresentação, promoção ou proposta de contratos de seguros, bem como a praticar atos preparatórios da sua celebração, gestão e execução desses contratos, nomeadamente em caso de sinistro.</p>
    <p>2. O &ldquo;PRIMEIRO OUTORGANTE&rdquo; reserva-se o direito de não aceitar contratos de seguros ou clientes angariados pelo &ldquo;SEGUNDO OUTORGANTE&rdquo;.</p>

    <p class="clausula">Cláusula 6.ª</p>
    <p class="epigrafe">Obrigações</p>
    <p>No desempenho das atividades constantes da cláusula 5.ª, o &ldquo;SEGUNDO OUTORGANTE&rdquo; obriga-se a:</p>
    <ol class="alineas" type="a">
        <li>Colaborar de forma ativa na prospeção e captação de negócios de acordo com as instruções e diretrizes comunicadas pelos legais representantes do &ldquo;PRIMEIRO OUTORGANTE&rdquo; e funcionários que para isso tenham competência organizacional, informando-os da atividade desenvolvida;</li>
        <li>Angariação de novos clientes que não tenham ainda relacionamento com o &ldquo;PRIMEIRO OUTORGANTE&rdquo;;</li>
        <li>Respeitar as normas de comercialização e gestão do &ldquo;PRIMEIRO OUTORGANTE&rdquo;;</li>
        <li>Cooperar com o &ldquo;PRIMEIRO OUTORGANTE&rdquo; em ações de sensibilização e de captação de clientes, atuais e potenciais;</li>
        <li>Participar nas ações de formação promovidas ou indicadas pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo; para que seja convocado, através de e-mail profissional;</li>
        <li>Manter a dedicação integral que é pressuposto do presente contrato;</li>
        <li>Conservar em depósito gratuito a documentação que lhe seja entregue pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo; para o desenvolvimento da sua atividade, assim como os valores que receba por conta deste no desempenho da sua função;</li>
        <li>Prestar as informações que lhe forem solicitadas pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo; e submeter-se às comprovações e inspeções que aquele determine, colocando à sua disposição toda a documentação, registos, contas, listagens e informações relativas a tudo quanto fica estabelecido no presente contrato;</li>
        <li>Manter o registo dos contratos de seguros por si intervencionados, bem como dos elementos e informações necessários à prevenção do branqueamento de capitais;</li>
        <li>Manter em vigor, e durante a vigência do presente contrato, um seguro de responsabilidade civil profissional, nos termos e com o capital garantido exigível por lei aos corretores e agentes de seguros, exceto se a respetiva cobertura do risco estiver incluída em seguro adequado titulado pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;;</li>
        <li>Comunicar, de imediato, ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; quaisquer conflitos de interesse ou de deveres que sejam suscetíveis de comprometer ou afetar o cumprimento integral do disposto no presente contrato;</li>
        <li>Não exercer, nem procurar exercer, para quaisquer entidades distintas do &ldquo;PRIMEIRO OUTORGANTE&rdquo; e/ou por conta própria, qualquer atividade concorrente com a atividade por si desenvolvida, nos ramos Vida e Não Vida – Seguros: Seguros de Saúde, Acidentes Pessoais, Vida Risco e Vida Habitação, nos termos do Anexo I ao presente contrato e do qual faz parte integrante, ao abrigo do presente contrato;</li>
        <li>Informar o &ldquo;PRIMEIRO OUTORGANTE&rdquo;, de imediato e por escrito, sobre qualquer processo, ação e/ou litígio (de natureza cível, criminal, contraordenacional, administrativa ou qualquer outra) em que, a qualquer título, venha ou possa vir a ser parte e que afete ou possa afetar a execução do presente contrato;</li>
        <li>Assegurar e manter todas as demais condições de acesso e exercício da atividade de distribuição de seguros fixadas por lei ou por norma regulamentar, designadamente as relativas à qualificação adequada, idoneidade e incompatibilidade.</li>
    </ol>
    <p>2. Sempre que ao &ldquo;SEGUNDO OUTORGANTE&rdquo; sejam facultados os acessos à plataforma eletrónica, que deverá privilegiar, sob a mais absoluta confidencialidade, no relacionamento com o &ldquo;PRIMEIRO OUTORGANTE&rdquo;, aquele obriga-se a utilizar os mesmos, em exclusivo, não podendo ser facultados, utilizados, ou por qualquer outro modo, transmitidos a terceiros, sem o consentimento prévio e por escrito do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, em conformidade com as diretrizes e instruções transmitidas por este, ficando-lhe expressamente vedada a sua utilização para a realização de quaisquer operações que não se enquadrem no referido âmbito e cabendo-lhe a sua guarda e conservação em segurança e sendo totalmente responsável perante aquele pelo seu uso indevido e/ou abusivo.</p>

    <p class="clausula">Cláusula 7.ª</p>
    <p class="epigrafe">Conceito de subcomissões de seguros</p>
    <p>1. A atividade prestada pelo &ldquo;SEGUNDO OUTORGANTE&rdquo; determinar-lhe-á uma remuneração, a qual assumirá a forma de &ldquo;Subcomissão de Distribuição/Mediação&rdquo;, nas modalidades de Consultores Exclusivos, nos termos do Anexo ao presente contrato e do qual faz parte integrante..</p>
    <p>3. Em caso de cancelamento da apólice resultante dos contratos de seguro realizados durante o primeiro ano de vigência, o segundo outorgante obriga-se a devolver à primeira outorgante o montante da comissão recebida, referida no n.º 1 na presente cláusula, nas devidas proporções, numa base pro-rata.</p>
    <p>4. Os Outorgantes acordam em criar uma bolsa para fazer face às apólices canceladas, sendo retirado ao Segundo Outorgante a quantia correspondente a 5% do valor a que tiver direito em cada mês até ser atingido o valor de €1.000 (mil euros), sendo esse valor entregue ao Segundo Outorgante no termo do presente contrato, depois de realizadas as compensações eventualmente devidas.</p>
    <p>5. Todos os recibos respeitantes a cada ano civil deverão ser emitidos até ao fim do mesmo pelo Segundo Outorgante à Primeira Outorgante.</p>
    <p>1. O &ldquo;PRIMEIRO&rdquo; e &ldquo;SEGUNDO OUTORGANTES&rdquo; aceitam, de comum acordo, que o conceito de subcomissão de seguros consubstancia a remuneração do &ldquo;SEGUNDO OUTORGANTE&rdquo; no valor resultante da aplicação de uma percentagem sobre as comissões efetivamente pagas pela &ldquo;SEGURADORA&rdquo; ao &ldquo;PRIMEIRO OUTORGANTE&rdquo;, pelo exercício, com as necessárias adaptações, das mesmas funções.</p>
    <p>2. O &ldquo;PRIMEIRO&rdquo; e &ldquo;SEGUNDO OUTORGANTES&rdquo; igualmente aceitam, de comum acordo, que as subcomissões de seguros, enquanto remuneração a atribuir ao &ldquo;SEGUNDO OUTORGANTE&rdquo; como contrapartida dos serviços prestados, revestem a seguinte forma:</p>
    <p>«Subcomissão de Distribuição/Mediação»: Remuneração atribuída ao &ldquo;SEGUNDO OUTORGANTE&rdquo; pelo desempenho das funções a que se reporta a cláusula 5.ª, nas modalidades de Consultores Exclusivos, nos termos do Anexo I, II e III, respetivamente, anexado ao presente contrato.</p>
    <p>3. O &ldquo;PRIMEIRO&rdquo; e &ldquo;SEGUNDO OUTORGANTE&rdquo; também aceitam, de comum acordo, que as subcomissões de seguros suprarreferidas poderão ser atribuídas ao &ldquo;SEGUNDO OUTORGANTE&rdquo;, cumulativamente, no pressuposto e na medida em que as funções que lhes estão subjacentes e sejam efetivamente desempenhadas.</p>

    <p class="clausula">Cláusula 8.ª</p>
    <p class="epigrafe">Tabela de comissões</p>
    <p>1. Como remuneração pelas atividades desempenhadas constante da cláusula 5.ª, o &ldquo;SEGUNDO OUTORGANTE&rdquo; terá direito ao recebimento de subcomissões de distribuição/mediação e comissões extra, quando às mesmas tenha direito nos termos do presente contrato, de acordo com o Anexos I, que, depois de assinados e rubricados pelos Outorgantes, passarão a ser parte integrante deste.</p>
    <p>2. As percentagens dos valores de subcomissão de distribuição/mediação, constantes do Anexo I referido no número anterior, poderão ser alterados: (i) por mútuo acordo; (ii) quando a alteração seja favorável para o &ldquo;SEGUNDO OUTORGANTE&rdquo;, unilateralmente pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, devendo, no entanto e neste caso, informar o &ldquo;SEGUNDO OUTORGANTE&rdquo; com a antecedência mínima de trinta dias sobre a data da sua entrada em vigor, através do e-mail, ou (iii) na medida em que os percentuais de comissionamento pagos pela &ldquo;SEGURADORA&rdquo; ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; sejam também alterados.</p>
    <p>3. Os novos valores de subcomissionamento de distribuição/mediação, resultantes da alteração referida no número anterior, quando admissível, aplicar-se-ão automaticamente às comissões pagas pela &ldquo;SEGURADORA&rdquo; ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; após a data da entrada em vigor da nova tabela.</p>

    <p class="clausula">Cláusula 9.ª</p>
    <p class="epigrafe">Retribuição</p>
    <p>Como contrapartida dos serviços prestados pelo &ldquo;SEGUNDO OUTORGANTE&rdquo; em benefício do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, e identificados na cláusula primeira, a primeira outorgante pagará ao segundo outorgante a comissão discriminada no anexo, que é parte integrante deste contrato e sujeito aos respetivos impostos em vigor, contra a entrega do documento de faturação, válido fisicamente, para o IBAN {!! trim((string) $iban) !== '' ? e(trim((string) $iban)) : 'PT50 <span class="blank">________________________</span>' !!}</p>
    <p>Os montantes associados às comissões referidas no número anterior deverão ser pagos pela PRIMEIRA OUTORGANTE ao SEGUNDO OUTORGANTE até ao dia 10 do mês seguinte à prestação dos serviços mencionados na cláusula primeira, desde que se concretize o respetivo contrato de seguro com o cliente (Contrato de seguro entre segurador e tomador do seguro).</p>
    <p>Em caso de cancelamento da apólice resultante dos contratos de seguro realizados durante o primeiro ano de vigência, o SEGUNDO OUTORGANTE obriga-se a devolver ao PRIMEIRO OUTORGANTE o montante da comissão recebida, referida no n.º 1 na presente cláusula, nas devidas proporções, numa base pro-rata.</p>
    <p>No caso previsto no número anterior, o PRIMEIRO OUTORGANTE pode compensar quaisquer valores que sejam devidos ao SEGUNDO OUTORGANTE, a qualquer título, com os valores que por este devam ser reembolsados ao PRIMEIRO OUTORGANTE.</p>
    <p>O recebimento de quaisquer valores pelo Segundo Outorgante está dependente da efetiva frequência pelo SEGUNDO OUTORGANTE do curso de PDEADS, pago pela Primeira Outorgante, bem como a frequência anual de 15 horas de formação para validação do curso em apreço. Caso o Segundo Outorgante não frequente, a Primeira Outorgante não procederá ao pagamento.</p>

    <p class="clausula">Cláusula 10.ª</p>
    <p class="epigrafe">Documentação</p>
    <p>A documentação fornecida pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, nomeadamente propostas de seguro, condições gerais, condições especiais, material de apoio, publicidade e demais impressos, quando os haja, continuará a ser propriedade deste, ainda que possuída em nome de outrem, até ser utilizada ou distribuída a potenciais clientes ou tomadores de seguro, pelo que, enquanto a referida documentação não for distribuída ou utilizada, poderá o &ldquo;PRIMEIRO OUTORGANTE&rdquo;, em qualquer altura, solicitar ao &ldquo;SEGUNDO OUTORGANTE&rdquo; a sua devolução.</p>

    <p class="clausula">Cláusula 11.ª</p>
    <p class="epigrafe">Responsabilidade</p>
    <p>1. Ambos os &ldquo;OUTORGANTES&rdquo; serão responsáveis por todos os prejuízos ou perdas decorrentes de omissões ou atos por si praticados no âmbito do presente contrato..</p>
    <p>2. Qualquer dos &ldquo;OUTORGANTES&rdquo; fica sujeito à obrigação de indemnizar o outro pelos danos e prejuízos respetivamente sofridos como consequência dos atos referidos no número anterior.</p>

    <p class="clausula">Cláusula 12.ª</p>
    <p class="epigrafe">Titularidade da carteira de seguros</p>
    <p>O &ldquo;SEGUNDO OUTORGANTE&rdquo; aceita e reconhece que não lhe assiste qualquer direito sobre a carteira de seguros do &ldquo;PRIMEIRO OUTORGANTE&rdquo; e que os contratos de seguros por si intervencionados e colocados na &ldquo;SEGURADORA&rdquo; por intermédio do &ldquo;PRIMEIRO OUTORGANTE&rdquo; integram a carteira deste último.</p>

    <p class="clausula">Cláusula 13.ª</p>
    <p class="epigrafe">Titularidade da carteira de agentes</p>
    <p>O &ldquo;SEGUNDO OUTORGANTE&rdquo; aceita e reconhece que não lhe assiste qualquer direito sobre a carteira de agentes por si angariados, e que o vínculo destes verifica-se com o &ldquo;PRIMEIRO OUTORGANTE&rdquo; e não com o SEGUNDO OUTORGANTE, independentemente da sua angariação.</p>

    <p class="clausula">Cláusula 14.ª</p>
    <p class="epigrafe">Não concorrência</p>
    <p>O SEGUNDO OUTORGANTE obriga-se a não exercer qualquer outra atividade profissional similar, nos ramos Vida e não vida – Seguros Seguros de Saúde, Acidentes Pessoais, Vida Risco e Vida Habitação, nos termos do Anexo I ao presente contrato, e do qual faz parte integrante, durante a vigência do presente contrato e, nos dois anos seguintes à cessação do mesmo, seja qual for a causa de cessação, obriga-se a não aceitar outros trabalhos ou exercer outras atividades para terceiros, remuneradas ou não, ou a levar a cabo negócios por conta própria, e obriga-se a não participar, direta ou indiretamente, seja como sócio ou a qualquer outro título, em qualquer sociedade ou organização que se dedique a qualquer actividade relacionada com seguro.</p>
    <p>O segundo outorgante deve guardar lealdade à primeira outorgante, nomeadamente não negociando por conta própria ou alheia em concorrência com ela, nem divulgando informações referente à sua organização, métodos de produção e negócios.</p>
    <p>No que concerne ao exercício de atividade para terceiros, a cláusula é extensível a familiares diretos do SEGUNDO OUTORGANTE na medida em que não possa, em nome de outrem, exercer a atividade da PRIMEIRA OUTORGANTE levando consigo o know-how aprendido durante a execução do presente contrato.</p>
    <p>Verificando-se uma violação do supra clausurado, vigora o tipificado na cláusula 15.ª.</p>

    <p class="clausula">Cláusula 15.ª</p>
    <p class="epigrafe">Violação do regime de exclusividade e não concorrência</p>
    <p>Sem prejuízo de quaisquer outras indemnizações legais, a violação do prescrito no n.º 3 da cláusula 1.ª, na alínea l) da cláusula 6.ª, e na cláusula 14.ª obrigará o &ldquo;SEGUNDO OUTORGANTE&rdquo; ao pagamento de uma penalidade ao &ldquo;PRIMEIRO OUTORGANTE&rdquo;, no montante equivalente ao dobro a média anual das suas subcomissões e comissões de seguros nos últimos cinco anos à data de referida violação, ou do período de tempo em que o contrato esteve em vigor, se inferior, com um valor mínimo de 5.000€ (cinco mil euros).</p>

    <p class="clausula">Cláusula 16.ª</p>
    <p class="epigrafe">Cessação do contrato</p>
    <p>1. O contrato cessa nos termos previstos na lei, designadamente por acordo das Partes, caducidade, denúncia ou resolução.</p>
    <p>2. Após a cessação do contrato, qualquer que seja a causa, o SEGUNDO OUTORGANTE cessará imediatamente todo e qualquer uso ou referência a qualquer marca, nome comercial, produto ou outros sinais distintivos usados ou adotados pelo PRIMEIRO OUTORGANTE e deverá devolver ao PRIMEIRO OUTORGANTE toda a documentação e informação que tiver em seu poder e/ou que lhe tenha sido entregue pelo PRIMEIRO OUTORGANTE.</p>

    <p class="clausula">Cláusula 17.ª</p>
    <p class="epigrafe">Cessação por acordo dos Outorgantes</p>
    <p>A cessação do presente contrato poderá ser efetuada, por comum acordo dos &ldquo;OUTORGANTES&rdquo; reduzido a escrito.</p>

    <p class="clausula">Cláusula 18.ª</p>
    <p class="epigrafe">Caducidade do contrato</p>
    <p>O presente contrato caduca:</p>
    <ol class="alineas" type="a">
        <li>Por morte ou incapacidade física ou mental do &ldquo;SEGUNDO OUTORGANTE&rdquo;;</li>
        <li>Por liquidação do EIRL-Estabelecimento Individual de Responsabilidade Limitada ou por dissolução da sociedade de mediação de seguros respeitante ao &ldquo;PRIMEIRO OUTORGANTE&rdquo;, quando aplicável;</li>
        <li>Por suspensão ou cancelamento da inscrição do &ldquo;PRIMEIRO OUTORGANTE&rdquo; no registo da Autoridade de Supervisão de Seguros e Fundos de Pensões como mediador de seguros, nos termos previstos no regime jurídico da distribuição de seguros (RJDS);</li>
        <li>Por cessação da atividade de qualquer um dos &ldquo;OUTORGANTES&rdquo;.</li>
    </ol>

    <p class="clausula">Cláusula 19.ª</p>
    <p class="epigrafe">Denúncia do contrato</p>
    <p>1. AO presente contrato poderá ser denunciado por qualquer um dos &ldquo;OUTORGANTES&rdquo; mediante comunicação escrita à outra Parte, por carta registada com aviso de receção, com a antecedência mínima seguinte:</p>
    <ol class="alineas" type="a">
        <li>Um mês, se o contrato vigorar há menos de um ano;</li>
        <li>Dois meses, se o contrato já tiver iniciado o segundo ano de vigência; e</li>
        <li>Três meses, nos restantes casos.</li>
    </ol>
    <p>2. O termo dos prazos referidos no número anterior deve coincidir com o último dia do mês.</p>

    <p class="clausula">Cláusula 20.ª</p>
    <p class="epigrafe">Resolução do contrato</p>
    <p>1. Qualquer um dos &ldquo;OUTORGANTES&rdquo; poderá resolver o contrato sempre que se verifique o incumprimento grave e/ou reiterado das obrigações emergentes do presente contrato e das demais que resultem da lei material aplicável, não sendo exigível a subsistência do mesmo.</p>
    <p>2. Sem prejuízo de, nos termos gerais de direito, a resolução conferir o direito a indemnização por perdas e danos, fica desde já estabelecido que no caso da mesma se verificar em consequência de ato ou omissão do &ldquo;SEGUNDO OUTORGANTE&rdquo;, este, a título de cláusula penal, perde o direito a todas as remunerações ainda não vencidas.</p>
    <p>3.</p>
    <p>4. A resolução é efetuada através de comunicação escrita, devendo indicar as razões em que se fundamenta.</p>
    <p>5. Sem prejuízo do disposto no n.º 1 da presente cláusula, considera-se fundamento de resolução do contrato o seguinte:</p>
    <ol class="alineas" type="a">
        <li>incumprimento, objetivo ou subjetivo, das condições de acesso e exercício da atividade de &ldquo;PDEADS&rdquo; fixadas por lei ou por norma regulamentar, designadamente as relativas à qualificação, idoneidade e incompatibilidade;</li>
        <li>Incumprimento das obrigações de colaboração de forma ativa na prospeção e captação de negócios de acordo com as instruções e diretrizes comunicadas pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;.</li>
    </ol>

    <p class="clausula">Cláusula 21.ª</p>
    <p class="epigrafe">Cláusula de proteção e privacidade de dados</p>
    <p>1. O &ldquo;SEGUNDO OUTORGANTE&rdquo;, ao exercer a sua atividade no âmbito do presente contrato, apenas e tão somente enquanto atue em nome e por conta do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, irá proceder ao tratamento de dados pessoais, enquanto seu subcontratante, em conformidade com o regime estabelecido no artigo 28º do Regulamento Geral de Proteção de Dados Pessoais [Regulamento (UE) 2016/679, de ora em diante apenas RGPD] e lei que assegura a respetiva execução em Portugal [Lei n.º 58/2019, de 8 de agosto], que, como responsável pelo tratamento, determina os dados, as finalidades e os meios de tratamento de dados pessoais recolhidos e a serem tratados.</p>
    <p>2. A recolha e tratamento dos dados pessoais necessários para o cumprimento das finalidades determinadas pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, incluindo no que respeita a transferência de dados para países terceiros ou organizações internacionais, será sempre efetuado mediante as instruções deste, a menos que o &ldquo;SEGUNDO OUTORGANTE&rdquo; seja obrigado a fazê-lo pelo Direito da União Europeia ou português, informando nesse caso o &ldquo;PRIMEIRO OUTORGANTE&rdquo; desse requisito jurídico antes do tratamento, salvo se a lei proibir tal informação por motivos importantes de interesse público, devendo o subcontratante utilizar, se for o caso e sempre que possível, os documentos, procedimentos e plataformas informáticas disponibilizados pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo; para o efeito.</p>
    <p>3. O &ldquo;SEGUNDO OUTORGANTE&rdquo;, enquanto subcontratante do &ldquo;PRIMEIRO OUTORGANTE&rdquo;, está obrigado a prestar aos titulares dos dados, em momento prévio à recolha dos dados, no âmbito do cumprimento do dever de informação imposto pelo artigo 31.º do regime jurídico da distribuição de seguros (RJDS), as informações relativas à proteção de dados pessoais estabelecidos no RGPD e a política de privacidade e proteção de dados pessoais adotada pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, designadamente, para além da identificação do contacto de proteção de dados e sem prejuízo do recurso à Comissão Nacional de Proteção de Dados (CNPD), as relacionadas com o direito de acesso aos dados pessoais que lhes digam respeito, a retificação dos dados pessoais que forem imprecisos ou incompletos, o apagamento dos dados pessoais, a limitação total ou parcial do tratamento dos dados pessoais, o direito de se oporem ao tratamento e o direito à portabilidade dos dados pessoais num formato estruturado, de uso corrente e de leitura automática. Em caso de exercício, por parte do titular dos dados pessoais, dos direitos que lhe são atribuídos e reconhecidos pela legislação aplicável, o &ldquo;SEGUNDO OUTORGANTE&rdquo; obriga-se a comunicá-lo ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; com a brevidade possível, mas nunca por período de tempo superior a 24 horas, utilizando endereço correio E-MAIL</p>
    <p>4. O &ldquo;SEGUNDO OUTORGANTE&rdquo;, enquanto subcontratante, terá de recolher, sempre que tal seja indicado pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, o consentimento do titular dos dados, o qual se traduzirá num documento formal, do qual consta uma manifestação de vontade, livre, específica, informada e explícita.</p>
    <p>5. O &ldquo;SEGUNDO OUTORGANTE&rdquo;, bem como todos os seus colaboradores, independentemente do vínculo jurídico relacional, estão obrigados ao cumprimento do estipulado no RGPD, bem como em toda a legislação adicional, em especial no que toca ao respeito pela confidencialidade e privacidade de todos e quaisquer dados pessoais, a que tenham acesso, durante e para além do termo da relação contratual com o &ldquo;PRIMEIRO OUTORGANTE&rdquo;.</p>
    <p>6. Cabe ao &ldquo;SEGUNDO OUTORGANTE&rdquo; tratar todos os elementos, documentação, ficheiros e quaisquer outros dados, quer estes sejam ou não dados pessoais, que lhe sejam fornecidos quer pelo titular dos dados, quer pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, com a segurança e confidencialidade adequadas, devendo, para o efeito, implementar e manter, a seu custo, as medidas técnicas e organizativas consideradas pertinentes e adequadas ao tratamento dos dados protegidos, de modo a garantir um tratamento conforme ao RGPD, um nível de segurança apropriado aos riscos que decorrem do tratamento, em especial, consoante o que for apropriado, a pseudonimização e a cifragem dos dados, a destruição, perda e alteração acidentais ou ilícitas, bem como a difusão ou o acesso não autorizados a dados pessoais transmitidos, conservados ou sujeitos a qualquer outro tipo de tratamento.</p>
    <p>7. No caso de uma eventual ocorrência de uma situação de violação de dados pessoais, o &ldquo;SEGUNDO OUTORGANTE&rdquo; está obrigado a informar o &ldquo;PRIMEIRO OUTORGANTE&rdquo;, no prazo máximo de 24 horas, após ter tomado conhecimento da mesma, para o seguinte endereço correio eletrónico geral&#64;lfimovida.pt, devendo, sempre que possível, inclusive de forma faseada, fornecer os esclarecimentos adequados sobre a natureza da violação, incluindo as categorias e os números aproximados de titulares de dados e registos de dados pessoais afetados, quaisquer investigações respeitantes à violação, as prováveis consequências e quaisquer medidas tomadas ou recomendadas para sanar a violação e mitigar os seus possíveis efeitos adversos, prevenindo a respetiva recorrência.</p>
    <p>Na eventualidade de a violação de dados pessoais se ficar a dever a comportamento negligente ou doloso do &ldquo;SEGUNDO OUTORGANTE&rdquo;, o &ldquo;PRIMEIRO OUTORGANTE&rdquo; reserva-se o direito de, nos termos gerais do Direito aplicável, requerer as indemnizações a que houver lugar por danos causados, o mesmo se aplicando a quaisquer demoras injustificadas na comunicação ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; prevista no parágrafo anterior e/ou no n.º 3 desta cláusula.</p>
    <p>8. O &ldquo;SEGUNDO OUTORGANTE&rdquo; não poderá utilizar os dados que lhe forem confiados para além dos objetivos e finalidades dos serviços contratados, nem tentar, de modo algum, no presente ou futuro, utilizar qualquer técnica para tornar identificáveis, se for o caso, as informações que lhe foram cedidas, nem a relacionar ou interconectar os mesmos dados e ficheiros com outros dados ou ficheiros, em estudos ou outras prestações de serviços, com entidades terceiras.</p>
    <p>9. O &ldquo;SEGUNDO OUTORGANTE&rdquo; obriga-se ainda a prestar assistência ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; para permitir que este cumpra as suas obrigações relacionadas com a legislação de proteção de dados pessoais e sua eventual violação, disponibilizando-lhe igualmente a informação necessária para demonstrar o cumprimento, pelo &ldquo;SEGUNDO OUTORGANTE&rdquo;, das suas próprias obrigações à luz da mesma legislação, facilitando e contribuindo para as auditorias, incluindo as inspeções conduzidas pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, por outro auditor por este mandatado ou pela CNPD.</p>
    <p>10. O &ldquo;SEGUNDO OUTORGANTE&rdquo; obriga-se, conforme decisão a comunicar pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, a apagar ou devolver-lhe todos os dados pessoais depois de concluída a prestação de serviços relacionados com o tratamento, apagando as cópias existentes, a menos que a conservação dos dados seja exigida ao abrigo do Direito português ou da União Europeia</p>
    <p>11. O &ldquo;SEGUNDO OUTORGANTE&rdquo; obriga-se a não contratar outros subcontratantes para desempenhar atividades específicas de tratamento relativamente a dados protegidos em nome e por conta do &ldquo;PRIMEIRO OUTORGANTE&rdquo; sem a autorização prévia, por escrito, especifica ou geral, deste último, a qual não poderá ser retida ou adiada injustificadamente.</p>
    <p>Em caso de autorização, o &ldquo;SEGUNDO OUTORGANTE&rdquo; obriga-se a celebrar com o seu subcontratante um contrato escrito, ou aditando ao existente, que lhe imponha deveres de proteção de dados equivalentes aos estabelecidos nesta cláusula, permanecendo o &ldquo;SEGUNDO OUTORGANTE&rdquo; inteiramente responsável perante o &ldquo;PRIMEIRO OUTORGANTE&rdquo; pelo cumprimento dos deveres do seu subcontratante, mesmo no caso de violação por este último dos deveres a que se obrigou no respetivo contrato, ou seu aditamento, em matéria de proteção de dados pessoais.</p>
    <p>12. Qualquer dado pessoal que seja tratado pelo &ldquo;SEGUNDO OUTORGANTE&rdquo; e que não tenha sido solicitado pelo &ldquo;PRIMEIRO OUTORGANTE&rdquo;, no âmbito das finalidades por este determinadas, são da responsabilidade do &ldquo;SEGUNDO OUTORGANTE&rdquo; enquanto responsável por esse tratamento e não enquanto subcontratante do &ldquo;PRIMEIRO OUTORGANTE&rdquo;.</p>

    <p class="clausula">Cláusula 22.ª</p>
    <p class="epigrafe">Notificações e comunicações</p>
    <p>1. Todas as notificações e comunicações entre os &ldquo;OUTORGANTES&rdquo; que digam respeito à execução ou intenção de modificação deste contrato devem ser feitas por escrito e deverão ser expedidas para o endereço indicado no início do mesmo, salvo se os &ldquo;OUTORGANTES&rdquo; houverem indicado, supervenientemente e expressamente, endereço diverso, incluindo designadamente plataformas eletrónicas, correio eletrónico ou qualquer outro meio do qual exista registo escrito.</p>
    <p>2. Na falta de notificação expressa de qualquer alteração do endereço adotado para este efeito, considerar-se-á adequadamente efetuada a notificação remetida para o último endereço indicado.</p>

    <p class="clausula">Cláusula 23.ª</p>
    <p class="epigrafe">Revisão do contrato e dos anexos</p>
    <p>1. Os Anexos e aditamentos ao contrato poderão ser negociados anualmente, visando a respetiva atualização.</p>
    <p>2. Qualquer alteração ou aditamento ao presente contrato e seus Anexos, só serão válidos se constarem de documento escrito assinado por ambos os &ldquo;OUTORGANTES&rdquo;, com expressa indicação das cláusulas modificadas ou alteradas.</p>

    <p class="clausula">Cláusula 24.ª</p>
    <p class="epigrafe">Contratos anteriores</p>
    <p>1. O presente contrato revoga e substitui todos os contratos, acordos e protocolos anteriormente celebrados, mesmo que não reduzidos a escrito.</p>
    <p>2. O &ldquo;PRIMEIRO OUTORGANTE&rdquo; e o &ldquo;SEGUNDO OUTORGANTE&rdquo; desde já acordam em proceder à revisão do presente contrato se, por efeito de alteração da legislação que o rege, qualquer das suas disposições se mostre inválida, ineficaz ou incompleta.</p>

    <p class="clausula">Cláusula 25.ª</p>
    <p class="epigrafe">Interpretação e integração de lacunas</p>
    <p>1. Os casos duvidosos ou omissos serão resolvidos de acordo com as regras aplicáveis à interpretação e integração dos negócios jurídicos.</p>
    <p>2. A indicação de epígrafes para as diversas cláusulas do contrato não deve limitar a interpretação literal, sistemática e teleológica das respetivas disposições.</p>
    <p>3. As expressões usadas no presente contrato que correspondam a definições legais constantes da legislação aplicável à atividade seguradora, à atividade de distribuição/mediação de seguros e ao contrato de seguro valerão com o sentido previsto na lei.</p>

    <p class="clausula">Cláusula 26.ª</p>
    <p class="epigrafe">Conversão</p>
    <p>No caso de alguma cláusula do presente contrato for considerada inaplicável por força das disposições legais imperativas, as demais cláusulas que não forem incompatíveis continuarão válidas, a não ser que a referida inaplicabilidade prejudique em absoluto a aplicação das demais cláusulas ou o interesse do próprio contrato.</p>

    <p class="clausula">Cláusula 27.ª</p>
    <p class="epigrafe">Legislação aplicável</p>
    <p>Em tudo o mais, aplica-se a legislação em vigor e a regulamentação da Autoridade de Supervisão de Seguros e Fundos de Pensões sobre a matéria, designadamente o regime jurídico da distribuição de seguros (RJDS) aprovado em anexo à Lei n.º 7/2019, de 16 de janeiro, vulgo &ldquo;Lei da Distribuição de Seguros (LDS), e a Norma Regulamentar n.º 13/2020-R, de 30 de dezembro.</p>

    <p class="clausula">Cláusula 28.ª</p>
    <p class="epigrafe">Litígios</p>
    <p>Antes de recorrer a qualquer ação judicial, os &ldquo;OUTORGANTES&rdquo; procurarão resolver, por via negocial e de boa-fé, as questões relativas à interpretação e execução do presente contrato, podendo, inclusive, recorrer aos centros de arbitragem e/ou julgados de Paz nos termos da legislação em vigor ou a quaisquer outras entidades ou instituições que para o efeito existam ou venham a surgir.</p>

    <p class="clausula">Cláusula 29.ª</p>
    <p class="epigrafe">Condição contratual</p>
    <p>O presente contrato será celebrado e assinado após o SEGUNDO OUTORGANTE frequentar uma ação de formação, designadamente de PDEADS, ministrado pela PRIMEIRA OUTORGANTE de forma a que se encontre habilitado para exercer a atividade em questão.</p>

    <p style="margin-top:16px;">Este contrato foi celebrado em <span class="blank">__________________</span>, com data de <span class="blank">__________________</span> e é constituído por 15 folhas e 1 Anexo e foi efetuado em duplicado, ambos valendo como originais e destinando-se um ao &ldquo;PRIMEIRO OUTORGANTE&rdquo; e o outro ao &ldquo;SEGUNDO OUTORGANTE&rdquo;.</p>

    <div class="assinaturas">
        <p>Pelo PRIMEIRO OUTORGANTE:</p>
        <div class="sig-line"></div>
        <p>Pelo SEGUNDO OUTORGANTE:</p>
        <div class="sig-line"></div>
    </div>
</body>
</html>

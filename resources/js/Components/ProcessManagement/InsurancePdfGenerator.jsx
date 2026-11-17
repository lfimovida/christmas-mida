// InsurancePdfGenerator.jsx
//
// PDF da simulação do Seguro de Vida (LF-1099) — o anexo que as GCs juntavam à
// mão ao relatório do cliente (ex.: "PaulaAlexandraBiléuDaSilva_TxMista3Anos_
// 100000.pdf"). Gerado no browser com o MESMO pipeline @react-pdf do PDF do
// Mapa de Simulações e com a mesma identidade visual (fundo escuro, dourado
// L&F), a partir das células do mapa calculadas pelo NOSSO simulador
// (seguroVidaFonte === 'simulador_lf'). Nunca inclui valores da FINE do banco —
// linha 340: "o seguro de vida aplicado é o nosso".
import React from 'react';
import { Document, Page, Text, View, StyleSheet, pdf, Image } from '@react-pdf/renderer';

// LF-100946 — o react-pdf hifeniza com regras inglesas («Vascon-celos», «Agríco-la»). Nomes de clientes,
// de cenários e de bancos partem só entre palavras.
const semHifenizacao = (palavra) => [palavra];

const styles = StyleSheet.create({
  page: {
    padding: 0,
    paddingBottom: 60,
    backgroundColor: '#2A2A2A',
    color: 'white',
    fontFamily: 'Helvetica',
  },
  header: {
    paddingTop: 40,
    paddingHorizontal: 40,
  },
  title: {
    fontSize: 26,
    fontWeight: 'bold',
    marginBottom: 24,
  },
  logoSection: {
    position: 'absolute',
    top: 24,
    right: 40,
    width: 150,
    alignItems: 'center',
    justifyContent: 'center',
  },
  flexRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
  },
  meta: {
    // LF-100946 — o logótipo é absoluto (caixa x 405–555 pt; o desenho começa ~x 365): um nome longo de cliente
    // (ou de cenário) passava por baixo dele. As linhas partem antes do logótipo.
    maxWidth: 320,
    marginTop: 8,
    fontSize: 11,
    color: '#888',
  },
  tableContainer: {
    marginTop: 20,
  },
  tableHeader: {
    flexDirection: 'row',
    backgroundColor: '#FFB100',
    padding: 7,
    marginBottom: 2,
  },
  tableHeaderText: {
    fontSize: 11,
    fontWeight: 'bold',
    color: '#333',
    textAlign: 'center',
  },
  tableRow: {
    flexDirection: 'row',
    borderBottomWidth: 1,
    borderBottomColor: '#444',
    padding: 6,
    backgroundColor: '#333',
  },
  tableRowText: {
    fontSize: 10,
    color: 'white',
    textAlign: 'center',
  },
  premiumText: {
    fontSize: 10,
    color: '#FFB100',
    fontWeight: 'bold',
    textAlign: 'center',
  },
  colBank: { width: '25%' },
  colCapital: { width: '25%' },
  colDuracao: { width: '25%' },
  colPremio: { width: '25%' },
  note: {
    marginTop: 16,
    fontSize: 9,
    color: '#AAAAAA',
    lineHeight: 1.5,
  },
  footer: {
    position: 'absolute',
    bottom: 18,
    left: 40,
    right: 40,
    textAlign: 'center',
    fontSize: 8,
    lineHeight: 1.3,
    color: '#888',
  },
});

const formatarData = () => {
  const data = new Date();
  const dia = String(data.getDate()).padStart(2, '0');
  const mes = String(data.getMonth() + 1).padStart(2, '0');
  return `${dia}-${mes}-${data.getFullYear()}`;
};

// Documento: cabeçalho (cliente/processo/cenário/data) + tabela por banco
// (capital, prazo, prémio mensal) + notas fixas (Real Vida; valores indicativos).
const InsuranceSimulationDocument = ({ processNumber, clientName, scenarioLabel, rows = [], logoUrl = null, coveragesLabel = '' }) => (
  <Document>
    <Page size="A4" style={styles.page}>
      <View style={styles.header}>
        <View style={styles.flexRow}>
          <View>
            <Text style={styles.title}>SIMULAÇÃO DO SEGURO DE VIDA</Text>
            {clientName ? <Text style={styles.meta} hyphenationCallback={semHifenizacao}>Cliente: {clientName}</Text> : null}
            {processNumber ? <Text style={styles.meta}>Processo N° GC {processNumber}</Text> : null}
            {scenarioLabel ? <Text style={styles.meta} hyphenationCallback={semHifenizacao}>Cenário: {scenarioLabel}</Text> : null}
            <Text style={styles.meta}>Data: {formatarData()}</Text>
          </View>
          <View style={styles.logoSection}>
            {logoUrl ? (
              <Image src={logoUrl} style={{ width: 150 }} />
            ) : (
              <View style={{ width: 150, height: 60, justifyContent: 'center', alignItems: 'center' }}>
                <Text style={{ fontSize: 16, color: '#FFB100', fontWeight: 'bold' }}>GRUPO L&F</Text>
              </View>
            )}
          </View>
        </View>

        <View style={styles.tableContainer}>
          <View style={styles.tableHeader}>
            <Text style={[styles.tableHeaderText, styles.colBank]}>Banco</Text>
            <Text style={[styles.tableHeaderText, styles.colCapital]}>Valor do empréstimo</Text>
            <Text style={[styles.tableHeaderText, styles.colDuracao]}>Duração</Text>
            <Text style={[styles.tableHeaderText, styles.colPremio]}>Seguro de Vida (mensal, 1.º ano)</Text>
          </View>
          {rows.map((row, i) => (
            <View key={i} style={styles.tableRow}>
              <Text style={[styles.tableRowText, styles.colBank]} hyphenationCallback={semHifenizacao}>{row.bank || '-'}</Text>
              <Text style={[styles.tableRowText, styles.colCapital]}>{row.capital || '-'}</Text>
              <Text style={[styles.tableRowText, styles.colDuracao]}>{row.duracao || '-'}</Text>
              <Text style={[styles.premiumText, styles.colPremio]}>{row.premio || '-'}</Text>
            </View>
          ))}
        </View>

        <Text style={styles.note}>
          Seguro de Vida Habitação simulado pela Real Vida Seguros com os dados dos titulares do
          processo, para o montante e prazo de cada banco. O seguro será efetuado connosco — o valor
          de seguro constante nas FINE dos bancos não é utilizado.
        </Text>
        <Text style={styles.note}>
          {`Valor ESTIMADO: prémio mensal do 1.º ano da apólice${coveragesLabel ? ` — coberturas: ${coveragesLabel}` : ''}. `}
          A Real Vida recalcula o prémio todos os anos com a idade das pessoas seguras e o capital em
          dívida. Ao 1.º recibo acresce o custo de apólice (5,13 €); um prémio fracionado inferior a 10 €
          é cobrado com periodicidade mais larga (trimestral, semestral ou anual).
        </Text>
        <Text style={styles.note}>
          Valores meramente indicativos, sujeitos a aceitação pela seguradora e à validação dos dados
          declarados. Esta simulação não constitui uma proposta contratual.
        </Text>
      </View>

      <View style={styles.footer} fixed>
        <Text>Simulação do Seguro de Vida — valores meramente ilustrativos.</Text>
        <Text>{`Documento gerado em ${formatarData()} - GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA`}</Text>
      </View>
    </Page>
  </Document>
);

// Nome do ficheiro no padrão dos anexos manuais das GCs
// ("PaulaAlexandraBiléuDaSilva_TxMista3Anos_100000.pdf"): cliente sem espaços +
// cenário + capital (inteiro, sem separadores).
export const insurancePdfFilename = ({ clientName, scenarioLabel, capital }) => {
  const clean = (s) => String(s || '')
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^A-Za-z0-9]+/g, '');
  const parts = [
    clean(clientName) || 'SeguroVida',
    'SeguroVida',
    clean(scenarioLabel),
    capital ? String(Math.round(capital)) : '',
  ].filter(Boolean);
  return `${parts.join('_')}.pdf`;
};

// Gera o Blob do PDF (para anexar ao relatório do cliente). null quando não há
// linhas — sem simulação nossa não há anexo, e o email não o promete.
export const buildInsurancePdfBlob = async ({ processNumber, clientName, scenarioLabel, rows = [], coveragesLabel = '' }) => {
  if (!rows.length) return null;
  try {
    return await pdf(
      <InsuranceSimulationDocument
        processNumber={processNumber}
        clientName={clientName}
        scenarioLabel={scenarioLabel}
        rows={rows}
        coveragesLabel={coveragesLabel}
        logoUrl="/img/logo.png"
      />
    ).toBlob();
  } catch (error) {
    console.error('Erro ao gerar o PDF do seguro de vida:', error?.message);
    return null;
  }
};

export default buildInsurancePdfBlob;

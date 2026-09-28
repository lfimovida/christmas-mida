// SimulationMapPdfGenerator.jsx
//
// "Mapa de Simulações e Comparações" — the document the GC sends to the banks
// (LF-263). Restyled to the "DESIGN DE DOCUMENTOS" XD artboards 03–05 / 09–11:
// a light A4-landscape document with gold pill header, a white striped table
// per view, and a black legal footer band. One <Page> per view so every page
// carries the full header + footer, exactly like the XD.
//
// #190/#207 (AA) interaction — the header pills "Número do Processo" (LFS),
// "Nome Completo", financing type and "Valor em dívida" are proposal/scenario
// fields. Those the parent already has are threaded through as props and shown
// when present. The XD's "Taxa" pill (e.g. "Taxa Mista") is NOT a discrete field
// in the current scenario model, so it is omitted here — wire it up once AA's
// scenario structure exposes a rate-type per scenario. The table body still
// consumes the exact same `views` projection, so nothing about the scenario
// data shape changes.
import React, { useState } from 'react';
import { Document, Page, Text, View, StyleSheet, pdf, Image } from '@react-pdf/renderer';
import { saveAs } from 'file-saver';
import { handleToast } from '@/Components/toast';
import { usePage } from '@inertiajs/react';
import { simBankIsCurrentLoan } from '@/lib/simulationMap';

// Brand palette (tailwind.config.js): accent #EAB849, primary #333333.
const GOLD = '#EAB849';
const INK = '#2A2A2A';
const PAGE_BG = '#F2F2F2'; // XD page background
const ROW_BG = '#FFFFFF'; // XD: pure-white, unstriped rows
const HIGHLIGHT_BG = '#FBEFCB'; // light-gold band for the grand total
const BORDER = '#ECECEC';
const FOOTER_BG = '#000000'; // XD footer band is pure black

const FOOTER_DISCLAIMER =
  'O nosso mapa de simulações serve apenas para fins ilustrativos e não substitui a informação oficial presente na FINE.';

/**
 * A declaração de intermediação de crédito, montada da fonte única
 * (config/credit_intermediary.php, via a prop Inertia partilhada
 * `creditIntermediary`, que já entrega a frase dos mutuantes pré-composta —
 * `lendersSentence` — para as três superfícies não poderem discordar nem no
 * separador).
 *
 * Estava escrita à mão aqui, com a lista de mutuantes por dentro. Era a quarta
 * cópia da mesma declaração registada no Banco de Portugal e já estava
 * desatualizada: faltava-lhe o Novo Banco, num PDF que segue para o cliente e
 * que, num Crédito Pessoal, tem o NOVOBANCO como única coluna da tabela.
 *
 * Devolve null sem a prop. Sem cópia de recurso, de propósito: uma declaração
 * ausente vê-se; uma desatualizada, não.
 */
const buildFooterLegal = (ci) => {
  if (!ci?.entity || !ci?.lendersSentence) {
    return null;
  }
  return (
    `Intermediação de Crédito: Serviços prestados por ${ci.entity} (NIF ${ci.nif}), pertencente ao ${ci.group}. ` +
    `Registo BdP n.º ${ci.bdpRegistrationNumber}. Sede: ${ci.address}. Mutuantes: ${ci.lendersSentence} ` +
    'É proibida a receção ou entrega de valores aos consumidores no âmbito desta atividade. Supervisão: Banco de Portugal.'
  );
};

const styles = StyleSheet.create({
  page: {
    padding: 0,
    // Reserva para a faixa preta fixa do rodapé, que TEM de ser mais alta do que
    // o bloco renderizado — se não for, as últimas linhas da tabela ficam
    // desenhadas por baixo dele.
    //
    // Medido no PDF gerado com a declaração atual (sete mutuantes): o bloco ocupa
    // ~70pt e o topo da faixa cai a ~8pt da fronteira dos 76 antigos, ou seja a
    // menos de uma linha de folga. A frase legal cresce com a lista de mutuantes
    // — que é exatamente o que aconteceu esta semana com o Novo Banco — e uma
    // quarta linha transbordava. 88pt dão essa quarta linha com margem.
    paddingBottom: 88,
    backgroundColor: PAGE_BG,
    color: INK,
    fontFamily: 'Helvetica',
  },
  // Pages carrying the caveat reserve more: the note is pinned above the black
  // footer band (see `caveatBand`), out of the flow, and the body must not run
  // into it. It used to sit in the flow right under the table, and the "Até ao
  // fim do empréstimo" view — the tallest, and the only one with a caveat —
  // fills the page: the note's two lines did not fit and broke onto a page of
  // their own. Since the document header is not `fixed`, that page came out
  // with the black band and nothing else — the "blank page" that showed up
  // "sometimes", i.e. whenever the table reached the bottom (rate rows filled).
  pageWithCaveat: {
    paddingBottom: 104,
  },
  body: {
    paddingHorizontal: 34,
    paddingTop: 10,
  },
  headerRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
  },
  // Left header column ---------------------------------------------------
  eyebrow: {
    fontSize: 10,
    fontFamily: 'Helvetica-Bold',
    color: INK,
    marginBottom: 5,
  },
  eyebrowDate: {
    fontFamily: 'Helvetica',
    color: GOLD,
  },
  titlePill: {
    alignSelf: 'flex-start',
    backgroundColor: GOLD,
    color: '#FFFFFF',
    fontSize: 20,
    fontFamily: 'Helvetica-Bold',
    paddingVertical: 8,
    paddingHorizontal: 16,
    borderRadius: 10,
  },
  scenarioLine: {
    marginTop: 6,
    fontSize: 14,
    fontFamily: 'Helvetica-Bold',
    color: INK,
  },
  scenarioHash: { color: GOLD },
  // Duas colunas de pílulas (XD): à direita as identificadas — processo, nome,
  // data, valor — e à esquerda as soltas, onde vive o cenário. Um separador
  // impresso seria um controlo que ninguém pode usar; uma pílula é só uma
  // etiqueta, e é assim que o XD a desenha.
  pillsRow: {
    flexDirection: 'row',
    alignItems: 'flex-start',
  },
  pillsColLeft: {
    alignItems: 'flex-end',
    marginRight: 6,
    // Desce até ao nível da segunda pílula identificada, como no XD: a coluna da
    // direita começa com o logótipo, e sem este desvio a pílula solta ficava
    // acima do «Número do Processo» em vez de a acompanhar.
    paddingTop: 64,
  },
  // Right header column (logo + pills) ----------------------------------
  pillsCol: {
    alignItems: 'flex-end',
    maxWidth: 300,
  },
  pill: {
    backgroundColor: GOLD,
    borderRadius: 14,
    paddingVertical: 3,
    paddingHorizontal: 12,
    marginBottom: 4,
  },
  pillText: {
    fontSize: 9,
    color: '#FFFFFF',
    fontFamily: 'Helvetica-Bold',
    textAlign: 'right',
  },
  pillValue: { fontFamily: 'Helvetica' },
  // Logo sits in-flow at the top of the right column. The header block around
  // it is `fixed`, so it repeats on continuation pages the way the rest of the
  // header does — in flow, never as an overlay drawn over continuation data.
  logo: {
    width: 64,
    marginBottom: 8,
  },
  // Table ----------------------------------------------------------------
  sectionTitle: {
    fontSize: 13,
    fontFamily: 'Helvetica-Bold',
    color: INK,
    marginTop: 4,
    marginBottom: 4,
  },
  // Transferência (XD artboards 09–11): two side-by-side tables.
  twoTableRow: {
    flexDirection: 'row',
    alignItems: 'flex-start',
  },
  atualTable: { width: '31%', marginRight: 12 },
  multiTable: { flex: 1 },
  // Compact caption for the two sub-tables in the Transferência layout.
  tableCaption: {
    fontSize: 10,
    fontFamily: 'Helvetica-Bold',
    color: GOLD,
    marginTop: 2,
    marginBottom: 3,
  },
  // Caveat strip: pinned to the light band between the end of the body and the
  // top of the black footer. Absolute on purpose — a footnote that takes height
  // in the flow can push out a page of its own, and did.
  caveatBand: {
    position: 'absolute',
    left: 34,
    right: 34,
    bottom: 76,
  },
  tableCaveat: {
    fontSize: 7,
    color: '#555555',
    lineHeight: 1.25,
  },
  // LF-100233 — mesmo padrão do tableCaveat, mas numa cor de aviso: sinaliza
  // um banco cuja FINE de origem foi apagada, o mesmo aviso âmbar que a
  // página do processo mostra junto ao rascunho da Mida.
  tableCaveatWarning: {
    fontSize: 7,
    fontFamily: 'Helvetica-Bold',
    color: '#B45309',
    lineHeight: 1.25,
  },
  tableHeader: {
    flexDirection: 'row',
    backgroundColor: GOLD,
    paddingVertical: 6,
    paddingHorizontal: 8,
    borderTopLeftRadius: 8,
    borderTopRightRadius: 8,
  },
  tableHeaderLabel: {
    fontSize: 10,
    fontFamily: 'Helvetica-Bold',
    color: '#FFFFFF',
    textAlign: 'left',
  },
  tableHeaderText: {
    fontSize: 10,
    fontFamily: 'Helvetica-Bold',
    color: '#FFFFFF',
    textAlign: 'center',
  },
  row: {
    flexDirection: 'row',
    paddingVertical: 3,
    paddingHorizontal: 8,
    backgroundColor: ROW_BG, // pure white, no zebra striping (XD)
    borderBottomWidth: 1,
    borderBottomColor: BORDER,
  },
  rowLabel: {
    fontSize: 9.5,
    fontFamily: 'Helvetica-Bold',
    color: INK,
    textAlign: 'left',
  },
  rowText: {
    fontSize: 9.5,
    color: INK,
    textAlign: 'center',
  },
  totalRow: {
    flexDirection: 'row',
    paddingVertical: 5,
    paddingHorizontal: 8,
    backgroundColor: ROW_BG,
    borderBottomWidth: 1,
    borderBottomColor: BORDER,
  },
  totalLabel: {
    fontSize: 10,
    fontFamily: 'Helvetica-Bold',
    color: INK,
    textAlign: 'left',
  },
  totalText: {
    fontSize: 10,
    fontFamily: 'Helvetica-Bold',
    color: INK,
    textAlign: 'center',
  },
  // Highlighted grand total ("Custo total da operação" / "Despesas Totais").
  totalRowHighlight: {
    backgroundColor: HIGHLIGHT_BG,
    borderTopWidth: 2,
    borderTopColor: GOLD,
    borderBottomWidth: 0,
    paddingVertical: 6,
  },
  totalLabelHighlight: {
    fontSize: 11,
    fontFamily: 'Helvetica-Bold',
    color: INK,
    textAlign: 'left',
  },
  totalTextHighlight: {
    fontSize: 11,
    fontFamily: 'Helvetica-Bold',
    color: INK,
    textAlign: 'center',
  },
  rateSpacer: { height: 4 },
  // Footer band ----------------------------------------------------------
  footer: {
    position: 'absolute',
    bottom: 0,
    left: 0,
    right: 0,
    backgroundColor: FOOTER_BG,
    paddingVertical: 12,
    paddingHorizontal: 34,
  },
  footerDisclaimer: {
    fontSize: 8.5,
    color: '#FFFFFF',
    marginBottom: 6,
    lineHeight: 1.3,
  },
  footerLegal: {
    fontSize: 7,
    color: '#C9C9C9',
    lineHeight: 1.35,
    maxWidth: '92%',
  },
  pageNumber: {
    position: 'absolute',
    bottom: 12,
    right: 34,
    fontSize: 9,
    fontFamily: 'Helvetica-Bold',
    color: '#FFFFFF',
  },
});

const formatarData = () => {
  const d = new Date();
  const dia = String(d.getDate()).padStart(2, '0');
  const mes = String(d.getMonth() + 1).padStart(2, '0');
  return `${dia}-${mes}-${d.getFullYear()}`;
};

const Pill = ({ label, value }) => (
  <View style={styles.pill}>
    <Text style={styles.pillText}>
      {label ? `${label}: ` : ''}
      <Text style={styles.pillValue}>{value}</Text>
    </Text>
  </View>
);

// A single table (header + expense rows + totals + rates) for a subset of the
// bank columns. `repeatHeader` marks the title+column-header block `fixed` so it
// repeats at the top of every continuation page when the table paginates.
//
// Every row is `wrap={false}`: a row that straddled the page boundary was split
// through its own text, so a continuation page could open on "ação" — the tail
// of "Custo total da operação" left behind on the page before.
const TableBlock = ({
  view,
  title,
  titleStyle = styles.sectionTitle,
  headerLabel = 'Bancos',
  bankIdxs,
  labelPct,
  totalRows,
  repeatHeader,
  showRateSpacer = true,
}) => {
  const n = bankIdxs.length || 1;
  const colLabel = { width: `${labelPct}%` };
  const colBank = { width: `${(100 - labelPct) / n}%` };
  return (
    <View>
      {/* Repeating header: view title + column header (react-pdf `fixed`). */}
      <View fixed={repeatHeader}>
        {title ? <Text style={titleStyle}>{title}</Text> : null}
        <View style={styles.tableHeader}>
          <Text style={[styles.tableHeaderLabel, colLabel]}>{headerLabel}</Text>
          {bankIdxs.map((bi, i) => (
            <Text key={i} style={[styles.tableHeaderText, colBank]}>
              {view.banks[bi]}
            </Text>
          ))}
        </View>
      </View>

      {view.expenseRows.map((row, rIdx) => (
        <View key={rIdx} style={styles.row} wrap={false}>
          <Text style={[styles.rowLabel, colLabel]}>{row.label}</Text>
          {bankIdxs.map((bi, k) => (
            <Text key={k} style={[styles.rowText, colBank]}>
              {row.values[bi] || '-'}
            </Text>
          ))}
        </View>
      ))}

      {totalRows.map((trow, tIdx) => {
        const hl = trow.highlight;
        return (
          <View
            key={`total-${tIdx}`}
            style={[styles.totalRow, hl ? styles.totalRowHighlight : null]}
            wrap={false}
          >
            <Text style={[hl ? styles.totalLabelHighlight : styles.totalLabel, colLabel]}>
              {trow.label}
            </Text>
            {bankIdxs.map((bi, k) => (
              <Text key={k} style={[hl ? styles.totalTextHighlight : styles.totalText, colBank]}>
                {trow.values[bi] || '-'}
              </Text>
            ))}
          </View>
        );
      })}

      {showRateSpacer && view.rateRows && view.rateRows.length > 0 ? (
        <View style={styles.rateSpacer} />
      ) : null}

      {(view.rateRows || []).map((row, rIdx) => (
        <View key={`rate-${rIdx}`} style={styles.row} wrap={false}>
          <Text style={[styles.rowLabel, colLabel]}>{row.label}</Text>
          {bankIdxs.map((bi, k) => (
            <Text key={k} style={[styles.rowText, colBank]}>
              {row.values[bi] || '-'}
            </Text>
          ))}
        </View>
      ))}
    </View>
  );
};

// One page = one view (Mensal / Anual / …), mirroring the XD's per-page layout.
const ViewPage = ({
  view,
  scenarioName,
  processId,
  processNumber,
  clientName,
  financingType,
  loanAmount,
  logoUrl,
  footerLegal,
  orphanedBankNames = [],
}) => {
  const banks = view.banks || [];
  // LF-100233 — bancos desta página cuja FINE de origem já foi apagada (o
  // mapa mantém as células; só o PDF que segue ao cliente precisa de o dizer).
  // Mesmo padrão do "incompleteNote" logo abaixo: uma nota discreta por baixo
  // da tabela, não uma coluna removida — a decisão de confirmar ou remover
  // fica com a GC.
  const orphanedInView = banks.filter((b) => orphanedBankNames.includes(b));
  const totalRows =
    view.totalRows || [{ label: 'Despesas Totais', values: view.totalRow, highlight: true }];
  // Transferência (XD artboards 09–11): the first column is the client's current
  // loan ("ATUAL"); split it into a "Banco Atual" table beside a "Multiopções"
  // table of the banks he can transfer to. Driven off the data, not a label.
  // simBankIsCurrentLoan, não igualdade estrita a 'ATUAL': a GC renomeia a coluna
  // base para «BCP ATUAL» para anotar o banco do empréstimo atual (revisão 28/08,
  // com espelho em PHP e teste de paridade). Com a comparação estrita, o PDF caía
  // no layout de tabela única e imprimia o empréstimo ATUAL do cliente como se
  // fosse mais uma oferta de banco.
  const isTransfer = simBankIsCurrentLoan(banks[0] || '');
  const optionIdxs = banks.map((_, i) => i).slice(1);
  // O «# …» é o tipo de financiamento. O cenário deixou de vir para aqui: passou
  // a ser uma pílula na coluna da esquerda, ao lado das identificadas, para não
  // aparecer duas vezes na mesma página.
  const heading = financingType || 'Simulação';

  return (
    <Page
      size="A4"
      style={[styles.page, view.caveat ? styles.pageWithCaveat : null]}
      orientation="landscape"
    >
      <View style={styles.body}>
        {/* Header. `fixed` so it repeats when a view's table paginates: the
            continuation page used to open on bare table rows, with no process
            number, no client and no view title above them — a page that read
            as a stray fragment rather than as page 2 of the same view. It sits
            in the flow, so it pushes the continuation rows down instead of
            being drawn over them. */}
        <View style={styles.headerRow} fixed>
          {/* Left: title block */}
          <View>
            <Text style={styles.eyebrow}>
              {processNumber || processId
                ? `Grupo L&F – Processo N° GC ${processNumber || processId}  `
                : 'Grupo L&F  '}
              <Text style={styles.eyebrowDate}>{formatarData()}</Text>
            </Text>
            <Text style={styles.titlePill}>Simulações e Comparações</Text>
            <Text style={styles.scenarioLine}>
              <Text style={styles.scenarioHash}># </Text>
              {heading}
            </Text>
          </View>

          {/* Right: logo + as duas colunas de pílulas do XD (só as que têm dados).
              O logótipo fica em fluxo, por isso sai na primeira página e nunca é
              desenhado por cima dos dados de uma página de continuação. */}
          <View style={styles.pillsRow}>
            {/* Coluna da esquerda: as pílulas sem rótulo. O cenário vive aqui —
                só aparece quando o processo tem cenários identificados, o que
                num processo de cenário único não acontece. */}
            {scenarioName ? (
              <View style={styles.pillsColLeft}>
                <Pill value={scenarioName} />
              </View>
            ) : null}

            <View style={styles.pillsCol}>
              {logoUrl ? <Image src={logoUrl} style={styles.logo} /> : null}
              {processNumber ? <Pill label="Número do Processo" value={processNumber} /> : null}
              {clientName ? <Pill label="Nome Completo" value={clientName} /> : null}
              <Pill label="Data de Análise" value={formatarData()} />
              {loanAmount ? <Pill label="Valor em dívida" value={loanAmount} /> : null}
            </View>
          </View>
        </View>

        {/* Table(s) */}
        {isTransfer ? (
          <>
          {/* `fixed` like the sub-tables' column headers: in this layout the
              view title lives outside TableBlock, so without it a continuation
              page repeated "Banco Atual"/"Multiopções" but not the view they
              belong to. */}
          <Text style={styles.sectionTitle} fixed>
            {view.title}
          </Text>
          <View style={styles.twoTableRow}>
            <View style={styles.atualTable}>
              <TableBlock
                view={view}
                title={null}
                headerLabel="Banco Atual"
                bankIdxs={[0]}
                labelPct={58}
                totalRows={totalRows}
                repeatHeader
                showRateSpacer={false}
              />
            </View>
            <View style={styles.multiTable}>
              <TableBlock
                view={view}
                title={null}
                headerLabel="Multiopções"
                bankIdxs={optionIdxs}
                labelPct={24}
                totalRows={totalRows}
                repeatHeader
                showRateSpacer={false}
              />
            </View>
          </View>
          </>
        ) : (
          <TableBlock
            view={view}
            title={view.title}
            bankIdxs={banks.map((_, i) => i)}
            labelPct={22}
            totalRows={totalRows}
            repeatHeader
          />
        )}

        {/* Um total suprimido sai "-" na tabela; o motivo (que linha falta, em
            que coluna) viaja com ele. Sem isto o PDF que segue para o cliente
            apresentava um total incompleto sem o dizer. */}
        {view.incompleteNote ? (
          <Text style={styles.tableCaveat}>{view.incompleteNote}</Text>
        ) : null}
        {orphanedInView.length > 0 ? (
          <Text style={styles.tableCaveatWarning}>
            {`Sem FINE válida no mapa: ${orphanedInView.join(', ')}. Confirma os valores destas colunas — ou remove-as — antes de enviar.`}
          </Text>
        ) : null}
      </View>

      {/* Caveat for the "Até fim do empréstimo" view (#190 review H-2): the
          total assumes the initial-period instalment holds for the whole term.
          The PDF goes to the client, so the assumption travels with the number.
          Anchored above the footer and `fixed`, so it follows the table when
          that paginates and can never be the thing that creates a page. */}
      {view.caveat ? (
        <View style={styles.caveatBand} fixed>
          <Text style={styles.tableCaveat}>{view.caveat}</Text>
        </View>
      ) : null}

      {/* Footer band + page number */}
      <View style={styles.footer} fixed>
        <Text style={styles.footerDisclaimer}>{FOOTER_DISCLAIMER}</Text>
        {footerLegal ? <Text style={styles.footerLegal}>{footerLegal}</Text> : null}
      </View>
      <Text
        style={styles.pageNumber}
        fixed
        render={({ pageNumber, totalPages }) => `${pageNumber}/${totalPages}`}
      />
    </Page>
  );
};

/**
 * Cenário = secção, vista = página.
 *
 * As quatro vistas de um cenário ficam seguidas, porque é assim que o cliente lê
 * o documento: dentro de uma taxa, quanto paga por mês e quanto paga no total.
 * Comparar cenários entre si é a leitura secundária, e para essa serve a
 * contagem «cenário 1 de 3» no cabeçalho.
 *
 * Antes ia só o cenário ATIVO: uma GC que montasse três cenários de taxa enviava
 * ao cliente apenas aquele que por acaso estava aberto no ecrã.
 */
const SimulationMapDocument = ({
  scenarios = [],
  loanAmount,
  processId,
  processNumber,
  clientName,
  financingType,
  logoUrl = null,
  footerLegal = null,
  orphanedBankNames = [],
}) => (
  <Document>
    {scenarios.map((scenario, sIdx) =>
      (scenario.views || []).map((view) => (
        <ViewPage
          key={`${sIdx}-${view.key}`}
          view={view}
          scenarioName={scenario.label}
          processId={processId}
          processNumber={processNumber}
          clientName={clientName}
          financingType={financingType}
          loanAmount={loanAmount}
          logoUrl={logoUrl}
          footerLegal={footerLegal}
          orphanedBankNames={orphanedBankNames}
        />
      ))
    )}
  </Document>
);

// Hook — um PDF por cenário, com as várias vistas (uma página cada).
export const useSimulationMapPdfGenerator = ({
  processId,
  processNumber,
  clientName,
  financingType,
  loanAmount,
  // [{ label, views: [{ key, label, title, … }] }] — todos os cenários
  // preenchidos, cada um com as suas vistas.
  scenarios = [],
  // LF-100233 — nomes dos bancos cuja FINE de origem foi apagada
  // (simOrphanedBankNames), para o PDF assinalar as mesmas colunas que o
  // aviso âmbar da página já assinala.
  orphanedBankNames = [],
}) => {
  const [isGenerating, setIsGenerating] = useState(false);
  // A declaração legal vem da fonte única partilhada em todas as páginas Inertia
  // (HandleInertiaRequests), não de uma constante neste ficheiro.
  const footerLegal = buildFooterLegal(usePage().props.creditIntermediary);

  const getFilename = () => {
    const date = new Date();
    const dateStr = `${date.getDate().toString().padStart(2, '0')}-${(date.getMonth() + 1)
      .toString()
      .padStart(2, '0')}-${date.getFullYear()}`;
    // O NÚMERO do processo, o mesmo que o cabeçalho da página e o cliente veem.
    const processRef = processNumber || processId;
    const processStr = processRef ? `_GC${processRef}` : '';
    // Sem o nome do cenário: o ficheiro passou a levar TODOS os cenários, e
    // nomeá-lo por um deles dizia menos do que o que lá está dentro.
    return `mapa_simulacoes${processStr}_${dateStr}.pdf`;
  };

  const buildBlob = async () =>
    await pdf(
      <SimulationMapDocument
        scenarios={scenarios}
        loanAmount={loanAmount}
        processId={processId}
        processNumber={processNumber}
        clientName={clientName}
        financingType={financingType}
        logoUrl="/img/logo-black.png"
        footerLegal={footerLegal}
        orphanedBankNames={orphanedBankNames}
      />
    ).toBlob();

  const getPdfBlob = async () => {
    try {
      return await buildBlob();
    } catch (error) {
      console.error('Erro ao gerar o PDF do mapa:', error?.message);
      return null;
    }
  };

  const handleDownloadPdf = async () => {
    setIsGenerating(true);
    try {
      const blob = await buildBlob();
      saveAs(blob, getFilename());
      handleToast({
        message: 'PDF baixado com sucesso!',
        type: 'success',
        description: 'O PDF foi baixado para o seu dispositivo.',
      });
    } catch (error) {
      console.error('Erro ao baixar o PDF:', error?.message);
      handleToast({
        message: 'Erro ao baixar o PDF',
        type: 'error',
        description: 'Ocorreu um erro ao baixar o PDF. Tente novamente.',
      });
    } finally {
      setIsGenerating(false);
    }
  };

  return { handleDownloadPdf, getPdfBlob, getFilename, isGenerating };
};

export default useSimulationMapPdfGenerator;

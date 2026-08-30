// SimulationMapPdfGenerator.jsx
import React, { useState } from 'react';
import { Document, Page, Text, View, StyleSheet, pdf, Image } from '@react-pdf/renderer';
import { saveAs } from 'file-saver';
import { handleToast } from '@/Components/toast';
import { FaSpinner } from 'react-icons/fa';

// Definindo estilos para o PDF no estilo Liberty (mesmo padrão dos outros PDFs)
const styles = StyleSheet.create({
  page: {
    padding: 0,
    // Reserve the bottom band for the fixed disclaimer footer — without this,
    // a table ending near the page bottom is drawn under the footer instead of
    // wrapping to the next page. Must stay taller than the rendered footer
    // block (two 8pt lines at bottom:18 ≈ 40pt top edge).
    paddingBottom: 60,
    backgroundColor: '#2A2A2A',
    color: 'white',
    fontFamily: 'Helvetica',
  },
  header: {
    padding: 40,
    paddingBottom: 20,
  },
  title: {
    fontSize: 32,
    fontWeight: 'bold',
    marginBottom: 30,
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
  // Metrics sized so the tallest table (Até fim do empréstimo: 13 data rows,
  // several multi-line labels, + Spread/TAN) fits one landscape page above the
  // footer band — the tables are wrap={false}, so an oversized table cannot
  // paginate and would overflow into the footer.
  tableContainer: {
    marginTop: 12,
    marginBottom: 12,
  },
  tableTitle: {
    fontSize: 16,
    fontWeight: 'bold',
    marginBottom: 10,
    color: '#FFB100',
  },
  tableCaveat: {
    fontSize: 7,
    color: '#555555',
    marginTop: 5,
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
    padding: 5,
    backgroundColor: '#333',
  },
  tableRowText: {
    fontSize: 10,
    color: 'white',
    textAlign: 'center',
  },
  tableRowLabel: {
    fontSize: 10,
    color: 'white',
    fontWeight: 'bold',
    textAlign: 'left',
  },
  tableTotalRow: {
    flexDirection: 'row',
    backgroundColor: '#1E3A8A',
    padding: 7,
    marginTop: 4,
  },
  tableTotalText: {
    fontSize: 11,
    fontWeight: 'bold',
    color: 'white',
    textAlign: 'center',
  },
  tableTotalLabel: {
    fontSize: 11,
    fontWeight: 'bold',
    color: 'white',
    textAlign: 'left',
  },
  // Column widths for 7 columns (1 label + 6 banks)
  colLabel: { width: '20%' },
  colBank: { width: '13.33%' },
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
  dateSection: {
    marginTop: 10,
    fontSize: 12,
    color: '#888',
  },
});

// Componente para o conteúdo do PDF
const SimulationMapDocument = ({ views = [], scenarioName, loanAmount, processId, logoUrl = null }) => {
  // Formatar data do documento
  const formatarData = () => {
    const data = new Date();
    const dia = String(data.getDate()).padStart(2, '0');
    const mes = String(data.getMonth() + 1).padStart(2, '0');
    const ano = data.getFullYear();
    return `${dia}-${mes}-${ano}`;
  };

  const firstView = views[0] || { banks: [] };
  const bankCount = (firstView.banks || []).length || 1;
  // 20% for the label column, the remaining 80% split across the banks.
  const colBank = { width: `${80 / bankCount}%` };

  return (
    <Document>
      <Page size="A4" style={styles.page} orientation="landscape">
        {/* Cabeçalho */}
        <View style={styles.header}>
          <View style={styles.flexRow}>
            <View>
              <Text style={styles.title}>MAPA DE SIMULAÇÕES</Text>
              {processId && (
                <Text style={styles.dateSection}>Processo N° GC {processId}</Text>
              )}
              {/* LF-1090 / anotação #29: a identificação do cenário só sai no
                  PDF quando o processo tem mais do que um cenário preenchido —
                  quem chama passa scenarioName=null nos processos de cenário
                  único (tudo o que não é transferência, tipicamente), onde
                  "cenário" não quer dizer nada para o cliente. */}
              {scenarioName ? (
                <Text style={styles.dateSection}>Cenário: {scenarioName}</Text>
              ) : null}
              {loanAmount ? (
                <Text style={styles.dateSection}>Valor do empréstimo: {loanAmount}</Text>
              ) : null}
              <Text style={styles.dateSection}>Data: {formatarData()}</Text>
            </View>

            {/* Seção para o logo */}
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

          {/* Uma tabela por vista (Mensal / Anual / Até fim do empréstimo) */}
          {views.map((view, vIndex) => (
            <View key={vIndex} style={styles.tableContainer} wrap={false}>
              <Text style={styles.tableTitle}>{view.title}</Text>

              {/* Cabeçalho da tabela */}
              <View style={styles.tableHeader}>
                <Text style={[styles.tableHeaderText, styles.colLabel]}>Bancos</Text>
                {view.banks.map((bank, index) => (
                  <Text key={index} style={[styles.tableHeaderText, colBank]}>
                    {bank}
                  </Text>
                ))}
              </View>

              {/* Linhas de despesas */}
              {view.expenseRows.map((row, rowIndex) => (
                <View key={rowIndex} style={styles.tableRow}>
                  <Text style={[styles.tableRowLabel, styles.colLabel]}>{row.label}</Text>
                  {row.values.map((val, bankIndex) => (
                    <Text key={bankIndex} style={[styles.tableRowText, colBank]}>
                      {val || '-'}
                    </Text>
                  ))}
                </View>
              ))}

              {/* Linha(s) de Total. No período completo vêm 3 linhas
                  (recorrentes + escritura = custo total da operação, esta em destaque). */}
              {(view.totalRows || [{ label: 'Despesas Totais', values: view.totalRow, highlight: true }]).map((trow, tIndex) => (
                <View key={`total-${tIndex}`} style={trow.highlight ? styles.tableTotalRow : styles.tableRow}>
                  <Text style={[trow.highlight ? styles.tableTotalLabel : styles.tableRowLabel, styles.colLabel]}>
                    {trow.label}
                  </Text>
                  {trow.values.map((val, bankIndex) => (
                    <Text key={bankIndex} style={[trow.highlight ? styles.tableTotalText : styles.tableRowText, colBank]}>
                      {val || '-'}
                    </Text>
                  ))}
                </View>
              ))}

              {/* Taxas (Spread / TAN) */}
              {view.rateRows.map((row, rowIndex) => (
                <View key={`rate-${rowIndex}`} style={styles.tableRow}>
                  <Text style={[styles.tableRowLabel, styles.colLabel]}>{row.label}</Text>
                  {row.values.map((val, bankIndex) => (
                    <Text key={bankIndex} style={[styles.tableRowText, colBank]}>
                      {val || '-'}
                    </Text>
                  ))}
                </View>
              ))}

              {/* Ressalva da vista "Até fim do empréstimo" (#190 review H-2): o
                  total assume a mensalidade do período inicial mantida até ao
                  fim do prazo. O PDF vai para o cliente, por isso o pressuposto
                  viaja com o número. */}
              {/* Um total suprimido sai "-" na tabela; o motivo (que linha
                  falta, em que coluna) viaja com ele. Sem isto o PDF que segue
                  para o cliente apresentava um total incompleto sem o dizer. */}
              {view.incompleteNote ? (
                <Text style={styles.tableCaveat}>{view.incompleteNote}</Text>
              ) : null}

              {view.caveat ? (
                <Text style={styles.tableCaveat}>{view.caveat}</Text>
              ) : null}
            </View>
          ))}

        </View>

        {/* Rodapé — TEM de ser filho direto de <Page>: position absolute no
            react-pdf é relativo ao contentor pai, e dentro do wrapper de
            conteúdo o "bottom" media a partir do fim do conteúdo — era isso
            que o desenhava em cima das últimas linhas da tabela. */}
        <View style={styles.footer} fixed>
          <Text>Este Mapa de Simulações apresenta valores meramente ilustrativos e não substitui a informação oficial constante nas FINE emitidas pelos bancos.</Text>
          <Text>{`Documento gerado em ${formatarData()} - GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA`}</Text>
        </View>
      </Page>
    </Document>
  );
};

// Hook personalizado para gerar PDF — um PDF por cenário, com as 3 vistas.
export const useSimulationMapPdfGenerator = ({ processId, scenarioName, loanAmount, views = [] }) => {
  const [isGenerating, setIsGenerating] = useState(false);

  // Função para gerar o nome do arquivo
  const getFilename = () => {
    const date = new Date();
    const dateStr = `${date.getDate().toString().padStart(2, '0')}-${(date.getMonth() + 1).toString().padStart(2, '0')}-${date.getFullYear()}`;
    const processStr = processId ? `_GC${processId}` : '';
    const scenarioStr = scenarioName ? `_${String(scenarioName).replace(/\s+/g, '-')}` : '';
    return `mapa_simulacoes${processStr}${scenarioStr}_${dateStr}.pdf`;
  };

  // Gera o PDF como Blob (usado no download e ao anexar ao email do cliente).
  const buildBlob = async () =>
    await pdf(
      <SimulationMapDocument
        views={views}
        scenarioName={scenarioName}
        loanAmount={loanAmount}
        processId={processId}
        logoUrl="/img/logo.png"
      />
    ).toBlob();

  // Devolve o PDF (Blob) sem descarregar — para anexar ao relatório do cliente.
  const getPdfBlob = async () => {
    try {
      return await buildBlob();
    } catch (error) {
      console.error('Erro ao gerar o PDF do mapa:', error);
      return null;
    }
  };

  // Função para baixar o PDF (regenerado a cada clique — os dados mudam com a edição/cenário)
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
      console.error('Erro ao baixar o PDF:', error);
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


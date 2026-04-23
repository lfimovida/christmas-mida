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
  tableContainer: {
    marginTop: 20,
    marginBottom: 20,
  },
  tableTitle: {
    fontSize: 18,
    fontWeight: 'bold',
    marginBottom: 15,
    color: '#FFB100',
  },
  tableHeader: {
    flexDirection: 'row',
    backgroundColor: '#FFB100',
    padding: 10,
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
    padding: 8,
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
    padding: 10,
    marginTop: 5,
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
    bottom: 30,
    left: 0,
    right: 0,
    textAlign: 'center',
    fontSize: 10,
    color: '#888',
  },
  dateSection: {
    marginTop: 10,
    fontSize: 12,
    color: '#888',
  },
});

// Componente para o conteúdo do PDF
const SimulationMapDocument = ({ expenses, rates, banks, processId, logoUrl = null }) => {
  // Formatar data do documento
  const formatarData = () => {
    const data = new Date();
    const dia = String(data.getDate()).padStart(2, '0');
    const mes = String(data.getMonth() + 1).padStart(2, '0');
    const ano = data.getFullYear();
    return `${dia}-${mes}-${ano}`;
  };

  const expenseRows = [
    { key: 'mensalidade', label: 'Valor do crédito' },
    { key: 'duracao', label: 'Duração' },
    { key: 'seguroVida', label: 'Seguro de Vida' },
    { key: 'multirriscos', label: 'Multirriscos' },
    { key: 'outrasObrigacoes', label: 'Outras Obrigações' },
    { key: 'custosOperacao', label: 'Custos da operação' },
  ];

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

          {/* Tabela de Despesas */}
          <View style={styles.tableContainer}>
            <Text style={styles.tableTitle}>Despesas</Text>

            {/* Cabeçalho da tabela */}
            <View style={styles.tableHeader}>
              <Text style={[styles.tableHeaderText, styles.colLabel]}>Despesas</Text>
              {banks.map((bank, index) => (
                <Text key={index} style={[styles.tableHeaderText, styles.colBank]}>
                  {bank}
                </Text>
              ))}
            </View>

            {/* Linhas de despesas */}
            {expenseRows.map((expense, rowIndex) => (
              <View key={rowIndex} style={styles.tableRow}>
                <Text style={[styles.tableRowLabel, styles.colLabel]}>
                  {expense.label}
                </Text>
                {banks.map((bank, bankIndex) => (
                  <Text key={bankIndex} style={[styles.tableRowText, styles.colBank]}>
                    {expenses[expense.key]?.[bankIndex] || '-'}
                  </Text>
                ))}
              </View>
            ))}

            {/* Linha de Total */}
            <View style={styles.tableTotalRow}>
              <Text style={[styles.tableTotalLabel, styles.colLabel]}>
                Despesas Totais
              </Text>
              {banks.map((bank, bankIndex) => (
                <Text key={bankIndex} style={[styles.tableTotalText, styles.colBank]}>
                  {expenses.despesasTotais?.[bankIndex] || '-'}
                </Text>
              ))}
            </View>
          </View>

          {/* Tabela de Taxas */}
          <View style={styles.tableContainer}>
            <Text style={styles.tableTitle}>Taxas</Text>

            {/* Cabeçalho da tabela */}
            <View style={styles.tableHeader}>
              <Text style={[styles.tableHeaderText, styles.colLabel]}>Taxas</Text>
              {banks.map((bank, index) => (
                <Text key={index} style={[styles.tableHeaderText, styles.colBank]}>
                  {bank}
                </Text>
              ))}
            </View>

            {/* Linha Spread */}
            <View style={styles.tableRow}>
              <Text style={[styles.tableRowLabel, styles.colLabel]}>Spread</Text>
              {banks.map((bank, bankIndex) => (
                <Text key={bankIndex} style={[styles.tableRowText, styles.colBank]}>
                  {rates.spread?.[bankIndex] || '0,00'}
                </Text>
              ))}
            </View>

            {/* Linha Euribor */}
            <View style={styles.tableRow}>
              <Text style={[styles.tableRowLabel, styles.colLabel]}>Euribor</Text>
              {banks.map((bank, bankIndex) => (
                <Text key={bankIndex} style={[styles.tableRowText, styles.colBank]}>
                  {rates.euribor?.[bankIndex] || '0,00'}
                </Text>
              ))}
            </View>
          </View>

          {/* Rodapé */}
          <Text style={styles.footer}>
            Documento gerado em {formatarData()} - GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA
          </Text>
        </View>
      </Page>
    </Document>
  );
};

// Hook personalizado para gerar PDF
export const useSimulationMapPdfGenerator = ({ expenses, rates, banks, processId }) => {
  const [isGenerating, setIsGenerating] = useState(false);
  const [pdfBlob, setPdfBlob] = useState(null);
  const [pdfUrl, setPdfUrl] = useState(null);

  // Função para gerar o nome do arquivo
  const getFilename = () => {
    const date = new Date();
    const dateStr = `${date.getDate().toString().padStart(2, '0')}-${(date.getMonth() + 1).toString().padStart(2, '0')}-${date.getFullYear()}`;
    const processStr = processId ? `_GC${processId}` : '';
    return `mapa_simulacoes${processStr}_${dateStr}.pdf`;
  };

  // Função para baixar o PDF
  const handleDownloadPdf = async () => {
    setIsGenerating(true);
    try {
      const blob = pdfBlob || await pdf(
        <SimulationMapDocument
          expenses={expenses}
          rates={rates}
          banks={banks}
          processId={processId}
          logoUrl="/img/logo.png"
        />
      ).toBlob();

      if (!pdfBlob) {
        setPdfBlob(blob);
        const url = URL.createObjectURL(blob);
        setPdfUrl(url);
      }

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

  return { handleDownloadPdf, isGenerating };
};

export default useSimulationMapPdfGenerator;


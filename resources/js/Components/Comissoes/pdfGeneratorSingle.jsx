// pdfGeneratorSingle.jsx
// Role labels for display in PDF
const ROLE_LABELS = {
  Consultant: 'Consultor(a)',
  TeamDirector: 'Diretor(a) de Equipa',
  JuniorDistrictDirector: 'Diretor(a) de Distrito Júnior',
  Coordinator: 'Coordenador(a)',
  NationalCoordinator: 'Coordenador(a) Nacional',
  FinancialDirector: 'Diretor(a) Financeiro(a)',
  OperationsDirector: 'Diretor(a) de Operações',
  AdministrativeCoordinator: 'Coordenador(a) Administrativo(a)',
  MarketingDirector: 'Diretor(a) de Marketing',
  CEO: 'CEO',
  AcademyDirector: 'Diretor(a) da Academia',
  Trainer: 'Formador(a)',
  Trainee: 'Estagiário(a)',
  CreditManager: 'Gestor(a) de Crédito',
  NorthCoordinator: 'Coordenador(a) Norte',
  SouthCoordinator: 'Coordenador(a) Sul',
  RealEstateManager: 'Gestor(a) Imobiliário(a)',
  RealEstateAgent: 'Agente Imobiliário(a)',
  SuperAdmin: 'Super Admin',
};

import React, { useState } from 'react';
import { pdf } from '@react-pdf/renderer';
import { saveAs } from 'file-saver';
import { formatarCurrency } from '@/lib/format-currency';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { Eye, Download } from 'lucide-react';
import { FaSpinner } from 'react-icons/fa';
import { handleToast } from '@/Components/toast';
// Logo will be referenced as a URL string
import { Document, Page, Text, View, StyleSheet, Image } from '@react-pdf/renderer';

import { formatDatePt } from '@/lib/formatPtDate';
import { format } from 'date-fns';
import { pt } from 'date-fns/locale';

// Definindo estilos para o PDF no estilo Liberty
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
  pageBackground: {
    position: 'absolute',
    minWidth: '100%',
    minHeight: '100%',
    display: 'block',
    height: '100%',
    width: '100%',
  },
  faturaTitle: {
    fontSize: 56,
    fontWeight: 'bold',
    marginBottom: 20,
  },
  faturaNumber: {
    fontSize: 56,
    fontWeight: 'bold',
    marginBottom: 40,
  },
  infoSection: {
    marginBottom: 15,
  },
  infoTitle: {
    fontSize: 14,
    fontWeight: 'bold',
    marginBottom: 2,
  },
  infoValue: {
    fontSize: 14,
  },
  consultorSection: {
    display: 'flex',
    flexDirection: 'column',
    width: '40%',
  },
  financialSection: {
    display: 'flex',
    flexDirection: 'column',
    width: '40%',
    marginLeft: 'auto',
    textAlign: 'left',
  },
  financialTitle: {
    fontSize: 22,
    fontWeight: 'bold',
    marginBottom: 5,
  },
  financialValue: {
    fontSize: 22,
    fontWeight: 'bold',
    marginBottom: 15,
  },
  tableHeader: {
    flexDirection: 'row',
    borderBottomColor: '#FFB100',
    backgroundColor: '#FFB100',
    borderBottomWidth: 1,
    padding: 8,
  },
  tableRow: {
    flexDirection: 'row',
    borderBottomWidth: 1,
    borderBottomColor: '#444',
    padding: 8,
  },
  tableHeaderText: {
    fontSize: 12,
    fontWeight: 'bold',
    color: '#333',
  },
  tableRowText: {
    fontSize: 12,
    color: 'white',
  },
  tableCol1: { width: '12%' },
  tableCol2: { width: '12%' },
  tableCol3: { width: '14%' },
  tableCol4: { width: '12%' },
  tableCol5: { width: '15%' },
  tableCol6: { width: '12%' },
  tableCol7: { width: '12%' },
  tableCol8: { width: '11%' },
  summaryRow: {
    flexDirection: 'row',
    padding: 8,
    backgroundColor: '#333',
  },
  summaryLabel: {
    fontSize: 12,
    fontWeight: 'bold',
    color: 'white',
    width: '75%',
    textAlign: 'right',
    paddingRight: 10,
  },
  summaryValue: {
    fontSize: 12,
    fontWeight: 'bold',
    color: 'white',
    width: '25%',
  },
  totalSection: {
    marginTop: 30,
    flexDirection: 'row',
    justifyContent: 'flex-end',
  },
  totalColumn: {
    width: '25%',
    marginLeft: 10,
  },
  totalLabel: {
    fontSize: 12,
    color: 'white',
    marginBottom: 5,
    textAlign: 'right',
  },
  totalValue: {
    fontSize: 12,
    color: 'white',
    marginBottom: 5,
    textAlign: 'right',
    fontWeight: 'bold',
  },
  totalFinal: {
    fontSize: 18,
    fontWeight: 'bold',
    color: 'white',
    marginTop: 10,
    textAlign: 'right',
  },
  logoSection: {
    position: 'absolute',
    top: 40,
    right: 40,
    width: 150,
    height: 150,
    alignItems: 'center',
    justifyContent: 'center',
  },
  logoPlaceholder: {
    width: 150,
    height: 150,
    borderRadius: 10,
    borderWidth: 2,
    borderColor: '#FFB100',
    backgroundColor: 'transparent',
  },
  logoText: {
    fontSize: 16,
    color: '#FFB100',
    fontWeight: 'bold',
    textAlign: 'center',
    marginTop: -90,
  },
  footer: {
    position: 'absolute',
    bottom: 30,
    left: 0,
    right: 0,
    textAlign: 'center',
    fontSize: 10,
    color: '#888',
  },
  flexRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
  },
  singlePolicyTitle: {
    fontSize: 28,
    fontWeight: 'bold',
    marginBottom: 10,
    color: '#FFB100',
  },
  policyDetails: {
    margin: '40px 40px',
    padding: 15,
    backgroundColor: '#333',
    borderRadius: 5,
  },
  policyRow: {
    flexDirection: 'row',
    marginBottom: 10,
  },
  policyLabel: {
    width: '40%',
    fontSize: 14,
    fontWeight: 'bold',
  },
  policyValue: {
    width: '60%',
    fontSize: 14,
  },
  highlightValue: {
    color: '#FFB100',
    fontWeight: 'bold',
  },
  commissionSection: {
    margin: '20px 40px',
    padding: 15,
    backgroundColor: '#333',
    borderRadius: 5,
  },
  commissionTitle: {
    fontSize: 20,
    fontWeight: 'bold',
    marginBottom: 10,
    color: '#FFB100',
  },
  commissionRow: {
    flexDirection: 'row',
    marginBottom: 8,
  }
});

const SingleCommissionDocument = ({ commission, logoUrl = null }) => {
  // Formatar data do documento
  const formatarData = () => {
    const data = new Date();
    return format(data, "d 'de' MMMM 'de' yyyy", { locale: pt });
  };

  // Função para traduzir o estado da comissão
  const translateStatus = (status) => {
    switch (status) {
      case 'pending-receipt': return 'Pendente de Recibo';
      case 'pending-payment': return 'Pendente de Pagamento';
      case 'paid': return 'Pago';
      default: return status;
    }
  };

  return (
    <Document>
      <Page size="A4" style={styles.page} orientation='landscape'>
        {/* Cabeçalho */}
        <View style={styles.header}>
          <View style={styles.flexRow}>
            <View>
              <Text style={styles.faturaTitle}>FATURA</Text>
              <Text style={styles.faturaNumber}>#{commission?.id?.toString().padStart(3, '0') || '001'}</Text>
            </View>

            {/* Seção para o logo */}
            <View style={styles.logoSection}>
              {logoUrl ? (
                <Image src={logoUrl} style={{ width: 150 }} />
              ) : (
                <View style={styles.logoPlaceholder}>
                  <Text style={styles.logoText}>GRUPO L&F</Text>
                </View>
              )}
            </View>
          </View>

          <View style={styles.flexRow}>
            {/* Informações do consultor */}
            <View style={styles.consultorSection}>
              <View style={styles.infoSection}>
                <Text style={styles.infoTitle}>Data:</Text>
                <Text style={styles.infoValue}>{formatarData()}</Text>
              </View>

              <View style={styles.infoSection}>
                <Text style={styles.infoTitle}>Nome do Consultor:</Text>
                <Text style={styles.infoValue}>{commission?.user?.name || commission?.consultor_name || 'N/A'}</Text>
              </View>

              <View style={styles.infoSection}>
                <Text style={styles.infoTitle}>ID do consultor:</Text>
                <Text style={styles.infoValue}>{commission?.user?.agent_code || 'N/A'}</Text>
              </View>

              <View style={styles.infoSection}>
                <Text style={styles.infoTitle}>Contrato:</Text>
                <Text style={styles.infoValue}>{ROLE_LABELS[commission?.user?.role] || commission?.user?.role || 'Consultor(a)'}</Text>
              </View>
            </View>

            {/* Informações financeiras */}
            <View style={styles.financialSection}>
              <View style={styles.infoSection}>
                <Text style={styles.financialTitle}>Retenção (5%):</Text>
                <Text style={styles.financialValue}>{formatarCurrency(commission?.total_commission * 0.05 || 0).replace(' €', '€')}</Text>
              </View>

              <View style={styles.infoSection}>
                <Text style={styles.financialTitle}>Apólice:</Text>
                <Text style={styles.financialValue}>{commission?.policy_number || 'N/A'}</Text>
              </View>
            </View>
          </View>
        </View>

        {/* Detalhes da comissão */}
        <View style={styles.commissionSection}>
          <Text style={styles.commissionTitle}>Detalhes da Comissão</Text>

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>Número da Apólice:</Text>
            <View>
              <Text style={styles.policyValue}>{commission?.policy_number || 'N/A'}</Text>
              {commission?.policy_creator && commission?.policy_creator.name && (
                <Text style={[styles.policyValue, { fontSize: 10, color: '#666', marginTop: 2 }]}>
                  Gerado por: {commission.policy_creator.name}
                </Text>
              )}
            </View>
          </View>

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>Tipo de Seguro:</Text>
            <Text style={styles.policyValue}>{commission?.insurance_type || 'N/A'}</Text>
          </View>

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>Status:</Text>
            <Text style={styles.policyValue}>{translateStatus(commission?.status)}</Text>
          </View>

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>Data de Início:</Text>
            <Text style={styles.policyValue}>{formatDatePt(commission?.start_date || new Date())}</Text>
          </View>

          {commission?.cancel_date && (
            <View style={styles.policyRow}>
              <Text style={styles.policyLabel}>Data de Cancelamento:</Text>
              <Text style={styles.policyValue}>{formatDatePt(commission.cancel_date)}</Text>
            </View>
          )}

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>NIF:</Text>
            <Text style={styles.policyValue}>{commission?.nif || 'N/A'}</Text>
          </View>

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>Fracionamento:</Text>
            <Text style={styles.policyValue}>{commission?.payment_splitting || 'N/A'}</Text>
          </View>

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>Meses Pagos:</Text>
            <Text style={styles.policyValue}>{commission?.months_paid || '0'}</Text>
          </View>

          <View style={styles.policyRow}>
            <Text style={styles.policyLabel}>Tipo:</Text>
            <Text style={styles.policyValue}>{commission?.type || 'N/A'}</Text>
          </View>
        </View>

        {/* Tabela de valores */}
        <View style={{ padding: '0 40px', marginTop: 20 }}>
          <View style={styles.tableHeader}>
            <Text style={[styles.tableHeaderText, styles.tableCol1]}>ID</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol2]}>Apólice</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol3]}>Status</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol2]}>Data</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol4]}>Valor Base</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol4]}>Valor Compl.</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol4]}>Comissão</Text>
          </View>

          {/* Linha com os dados da comissão */}
          <View style={styles.tableRow}>
            <Text style={[styles.tableRowText, styles.tableCol1]}>{commission?.id || '-'}</Text>
            <View style={styles.tableCol2}>
              <Text style={styles.tableRowText}>{commission?.policy_number || '-'}</Text>
              {commission?.policy_creator && commission?.policy_creator.name && (
                <Text style={[styles.tableRowText, { fontSize: 9, color: '#AAA', marginTop: 1 }]}>
                  Gerado por: {commission.policy_creator.name}
                </Text>
              )}
            </View>
            <Text style={[styles.tableRowText, styles.tableCol3]}>{translateStatus(commission?.status) || '-'}</Text>
            <Text style={[styles.tableRowText, styles.tableCol2]}>{commission?.start_date ? formatDatePt(commission.start_date, 'dd/MM/yyyy') : '-'}</Text>
            <Text style={[styles.tableRowText, styles.tableCol4]}>{formatarCurrency(commission?.base_api || 0)}</Text>
            <Text style={[styles.tableRowText, styles.tableCol4]}>{formatarCurrency(commission?.complementary_api || 0)}</Text>
            <Text style={[styles.tableRowText, styles.tableCol4]}>{formatarCurrency(commission?.total_commission || 0)}</Text>
          </View>

          {/* Linha de resumo */}
          <View style={styles.summaryRow}>
            <Text style={[styles.tableRowText, styles.tableCol1]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol2]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol3]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol4]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol5]}>Valor Total:</Text>
            <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(commission?.total_api || 0)}</Text>
          </View>
        </View>

        {/* Resumo de valores */}
        <View style={{ marginTop: 50, padding: '0 40px' }}>
          <View style={styles.totalSection}>
            <View style={styles.totalColumn}>
              <Text style={styles.totalLabel}>API:</Text>
              <Text style={styles.totalLabel}>Total Bruto:</Text>
              {/* <Text style={styles.totalLabel}>IRS:</Text> */}
            </View>
            <View style={styles.totalColumn}>
              <Text style={styles.totalValue}>{formatarCurrency(commission?.total_api || 0)}</Text>
              <Text style={styles.totalValue}>{formatarCurrency(commission?.total_commission || 0)}</Text>
              {/* <Text style={styles.totalValue}>- €</Text> */}
            </View>
            <View style={styles.totalColumn}>
              <Text style={styles.totalLabel}>Comissão Base:</Text>
              <Text style={styles.totalLabel}>Comissão Compl.:</Text>
              <Text style={styles.totalLabel}>Taxa Base:</Text>
              <Text style={styles.totalFinal}>Total Líquido:</Text>
            </View>
            <View style={styles.totalColumn}>
              <Text style={styles.totalValue}>{formatarCurrency(commission?.base_commission || 0)}</Text>
              <Text style={styles.totalValue}>{formatarCurrency(commission?.complementary_commission || 0)}</Text>
              <Text style={styles.totalValue}>{commission?.base_rate || 0}%</Text>
              <Text style={styles.totalValue}>{formatarCurrency(commission?.total_commission * 0.95 || 0)}</Text>
            </View>
          </View>
        </View>

        {/* Rodapé */}
        <Text style={styles.footer}>Francisco Barbosa Lda. - Documento gerado em {formatarData()}</Text>
      </Page>
    </Document>
  );
};



const InvoicePdfGeneratorSingle = ({ policyData }) => {
  const [isGenerating, setIsGenerating] = useState(false);
  const [pdfBlob, setPdfBlob] = useState(null);
  const [pdfUrl, setPdfUrl] = useState(null);

  // Debug: Log the policyData to see what we're receiving
  console.log('InvoicePdfGeneratorSingle - policyData:', policyData);

  // Verificação se os dados existem
  if (!policyData) {
    console.log('InvoicePdfGeneratorSingle - No policyData provided');
    return (
      <div className="p-6 text-center">
        <p className="text-red-500">Dados da comissão não encontrados.</p>
      </div>
    );
  }

  // Gerar nome do arquivo baseado nos dados da comissão
  const getFilename = () => {
    const dateStr = new Date().toISOString().split('T')[0];
    const policyNumber = policyData.policy_number || `comissao-${policyData.id}`;
    return `fatura_${policyNumber}_${dateStr}.pdf`;
  };

  // Função para visualizar PDF
  const handlePreviewPdf = async () => {
    console.log('handlePreviewPdf called with policyData:', policyData);

    if (pdfUrl) {
      window.open(pdfUrl, '_blank');
      return;
    }

    setIsGenerating(true);
    try {
      console.log('Starting PDF generation...');

      // Usar LogoLF como padrão, mas se logoUrl estiver definido, usar logoUrl
      const blob = await pdf(<SingleCommissionDocument commission={policyData} logoUrl="/img/logo.png" />).toBlob();

      console.log('PDF generated successfully, blob size:', blob.size);

      const url = URL.createObjectURL(blob);
      setPdfBlob(blob);
      setPdfUrl(url);

      window.open(url, '_blank');

      handleToast({
        message: 'Fatura gerada com sucesso!',
        type: 'success',
        description: 'A fatura foi gerada e aberta em uma nova aba.'
      });
    } catch (error) {
      console.error('Erro ao gerar a fatura:', error);
      console.error('Error details:', {
        message: error.message,
        stack: error.stack,
        policyData: policyData
      });

      handleToast({
        message: 'Erro ao gerar a fatura',
        type: 'error',
        description: `Ocorreu um erro ao gerar a fatura: ${error.message}`
      });
    } finally {
      setIsGenerating(false);
    }
  };

  // Função para baixar o PDF
  const handleDownloadPdf = async () => {
    setIsGenerating(true);
    try {
      console.log('Iniciando download do PDF...', { policyData });

      // Se já temos o blob do PDF, use-o. Caso contrário, gere um novo.
      const blob = pdfBlob || await pdf(<SingleCommissionDocument commission={policyData} logoUrl="/img/logo.png" />).toBlob();

      console.log('PDF gerado com sucesso', { blobSize: blob.size });

      if (!pdfBlob) {
        setPdfBlob(blob);
        const url = URL.createObjectURL(blob);
        setPdfUrl(url);
      }

      const filename = getFilename();
      console.log('Nome do arquivo:', filename);

      // Baixar o arquivo usando FileSaver ou método nativo
      try {
        saveAs(blob, filename);
      } catch (saveError) {
        console.warn('FileSaver falhou, tentando método nativo:', saveError);
        // Fallback para método nativo
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
      }

      handleToast({
        message: 'Fatura baixada com sucesso!',
        type: 'success',
        description: 'A fatura foi baixada para o seu dispositivo.'
      });
    } catch (error) {
      console.error('Erro ao baixar a fatura:', error);
      console.error('Detalhes do erro:', {
        message: error.message,
        stack: error.stack,
        policyData: policyData
      });

      handleToast({
        message: 'Erro ao baixar a fatura',
        type: 'error',
        description: `Ocorreu um erro ao baixar a fatura: ${error.message}`
      });
    } finally {
      setIsGenerating(false);
    }
  };



  // Traduza o status da comissão
  const translateStatus = (status) => {
    switch (status) {
      case 'pending-receipt': return 'Pendente de Recibo';
      case 'pending-payment': return 'Pendente de Pagamento';
      case 'paid': return 'Pago';
      default: return status;
    }
  };

  return (
    <div className="flex flex-col space-y-6 px-4 py-2">
      <Card className="p-6 bg-white border border-slate-200 rounded-lg">
        <div className="flex flex-col space-y-6">
          <div className="flex items-center justify-between">
            <h3 className="text-lg font-semibold text-primary">Gerar Fatura da Comissão</h3>
            <span className="text-sm text-slate-500">
              Apólice: {policyData?.policy_number || 'N/A'} | Valor: {formatarCurrency(policyData?.total_commission || 0)}
            </span>
          </div>

          <div className="bg-slate-50 p-4 rounded-md border border-slate-200">


            <div className="flex flex-col space-y-4">


              <div className="flex items-start justify-start flex-col">
                <div className="text-sm">
                  <p className="font-medium text-primary">Apólice: {policyData.policy_number}</p>
                  <p className="text-slate-500">Status: {translateStatus(policyData.status)}</p>
                  <p className="text-slate-500">Data: {formatDatePt(policyData.start_date)}</p>
                </div>

                <div className="flex flex-col w-full gap-2 mt-4">
                  <Button
                    onClick={handlePreviewPdf}
                    disabled={isGenerating}
                    className="bg-primary hover:bg-blue-600 text-white"
                    size="sm"
                  >
                    {isGenerating ? (
                      <>
                        <FaSpinner className="mr-2 h-4 w-4 animate-spin" />
                        Gerando...
                      </>
                    ) : (
                      <>
                        <Eye className="mr-2 h-4 w-4" />
                        Visualizar
                      </>
                    )}
                  </Button>

                  <Button
                    onClick={handleDownloadPdf}
                    disabled={isGenerating}
                    className="bg-green-600 hover:bg-green-700 text-white"
                    size="sm"
                  >
                    <Download className="mr-2 h-4 w-4" />
                    Download
                  </Button>

                </div>
              </div>
            </div>
          </div>

          <div className="bg-blue-50 p-4 rounded-md border border-blue-200">
            <div className="flex items-start space-x-3">
              <div>
                <h4 className="text-sm font-medium text-primary">Sobre a Fatura</h4>
                <p className="text-xs text-slate-600 mt-1">
                  Este documento segue o modelo de fatura do Grupo Liberty, com design profissional
                  em fundo escuro. Você pode adicionar o logo da empresa antes de gerar o PDF.
                  A fatura incluirá todos os detalhes da comissão.
                </p>
              </div>
            </div>
          </div>
        </div>
      </Card>
    </div>
  );
};

export default InvoicePdfGeneratorSingle;

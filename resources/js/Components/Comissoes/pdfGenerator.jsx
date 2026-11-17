// PdfGenerator.jsx
// InvoicePdfGenerator.jsx - PARTE 1 DE 2
import React, { useState, useEffect } from 'react';
import { Document, Page, Text, View, StyleSheet, pdf, Image } from '@react-pdf/renderer';
import { saveAs } from 'file-saver';
import { formatarCurrency } from '@/lib/format-currency';
import { formatDatePt } from '@/lib/formatPtDate';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { Eye, Download, Save, FileText } from 'lucide-react';
import { FaSpinner } from 'react-icons/fa';
import { handleToast } from '@/Components/toast';
// Logo will be referenced as a URL string
import axios from 'axios';

import { ROLE_LABELS } from '@/Utils/roleLabels';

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
    fontSize: 32,
    fontWeight: 'bold',
    marginBottom: 20,
  },
  faturaNumber: {
    fontSize: 32,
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
  sectionTitle: {
    fontSize: 16,
    fontWeight: 'bold',
    color: '#FFB100',
    marginBottom: 6,
    marginTop: 20,
  },
  cancelSection: {
    marginTop: 5,
    marginBottom: 5,
  },
  cancelTitle: {
    fontSize: 12,
    fontWeight: 'bold',
    color: 'white',
    marginBottom: 3,
    textAlign: 'right',
  },
  cancelRow: {
    flexDirection: 'row',
    backgroundColor: '#444',
    padding: 8,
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
  totalFinalLarge: {
    fontSize: 24,
    fontWeight: 'bold',
    color: 'white',
    textAlign: 'right',
  },
  logoSection: {
    position: 'absolute',
    top: 24,
    right: 40,
    width: 60,
    height: 90,
    alignItems: 'center',
    justifyContent: 'center',
  },
  logoPlaceholder: {
    width: 60,
    height: 90,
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
  carteiraTitulo: {
    fontSize: 22,
    fontWeight: 'bold',
    marginBottom: 15,
    marginTop: 40,
  },
});

// Componente para o conteúdo do PDF
const InvoiceDocument = ({ groupData, commissions, insuranceTotals = null, logoUrl = null, fundings = [], fundingTotals = {} }) => {
  // Calcular valores para o recibo
  const totalComissao = groupData?.gross_commission ?? commissions.reduce((sum, item) => sum + item.total_commission, 0);

  // Get values from groupData or calculate
  // Note: gross_commission from backend already has refunds (commission_refund and bonus_refund) subtracted, so we use it as-is
  const grossCommission = groupData?.gross_commission ?? totalComissao;
  const retentionFund = groupData?.retention_fund ?? (grossCommission * 0.05);
  const commissionRefundTotal = groupData?.commission_refund_total ?? 0;
  // Net amount = gross - retention - cancelled (as per user requirement)
  // If net_amount is provided, use it; otherwise calculate: gross - retention - refund
  // Note: bonus_refund is already subtracted from gross_commission in backend, so we don't subtract it again here
  const netAmount = groupData?.net_amount ?? (grossCommission - retentionFund - commissionRefundTotal);
  const cancellationDebtCreated = groupData?.cancellation_debt_created ?? 0;
  const cancellationDebtDeducted = groupData?.cancellation_debt_deducted ?? 0;
  const debtBalance = groupData?.debt_balance ?? 0;
  const retentionFundTotal = groupData?.retention_fund_total ?? 0;
  const retentionFundCap = groupData?.retention_fund_cap ?? 0;
  const retentionFundRemaining = groupData?.retention_fund_remaining ?? 0;

  // Sum rappel (bonus) values across every insurance bucket the calculator
  // emits (P, T, WP, WT). The backend net_amount sums them all, so the PDF
  // must too. Iterating instead of listing keys also future-proofs for any
  // new types.
  const sumInsuranceField = (field) =>
    Object.values(insuranceTotals || {}).reduce((acc, t) => acc + (t?.[field] ?? 0), 0);
  const bonusReceivable = sumInsuranceField('bonus_receivable');
  const bonusRefund = sumInsuranceField('bonus_refund');

  // Valor cobrado (base + complementar), tal como o servidor o calculou e
  // gravou na linha de comissão.
  //
  // LF-100149: este ficheiro tinha a sua própria cópia da tabela de fatores de
  // fracionamento, divergente da do servidor (config/commissions.php) — foi
  // essa duplicação que deixou o erro do servidor passar despercebido. A cópia
  // foi removida: o fator de fracionamento vive só no servidor e o PDF passa a
  // mostrar exatamente os valores gravados, isto é, o que foi efetivamente pago.
  //
  // (A condição anterior era `charged_base && charged_complementary`, pelo que
  // qualquer apólice sem componente complementar — 0, logo falsy — caía no
  // recálculo local e o PDF mostrava um valor diferente do pago.)
  const getChargedValue = (commission) =>
    (commission.charged_base_ammount ?? 0) +
    (commission.charged_complementary_ammount ?? 0);

  // Filter out soft-deleted (excluded) policies before any further processing
  const visibleCommissions = (commissions || []).filter(c => !c.excluded_at);

  // Split commissions by type: wallet (WP/WT) vs regular production (P/T)
  const walletTypes = ['Personal Wallet', 'Team Wallet'];
  const allRegularPolicies = visibleCommissions.filter(c => !walletTypes.includes(c.type));
  const allWalletPolicies = visibleCommissions.filter(c => walletTypes.includes(c.type));

  // Filter out zero-value entries (both charged value AND commission are zero)
  const isNonZero = (c) => getChargedValue(c) !== 0 || c.total_commission !== 0;
  const regularPolicies = allRegularPolicies.filter(isNonZero);
  const allWalletPoliciesNonZero = allWalletPolicies.filter(isNonZero);

  // Split regular production into personal (Exclusivo) and team (Ligado)
  // Further split by status: active (A) vs cancelled (C)
  const personalPolicies = regularPolicies.filter(c => c.type === 'Exclusivo' && c.status !== 'C');
  const personalCancelledPolicies = regularPolicies.filter(c => c.type === 'Exclusivo' && c.status === 'C');
  const teamProductionPolicies = regularPolicies.filter(c => c.type === 'Ligado' && c.status !== 'C');
  const teamCancelledPolicies = regularPolicies.filter(c => c.type === 'Ligado' && c.status === 'C');
  // Wallet (carteira) split by status — cancelled wallet rows get their own subsection in the PDF
  const walletPolicies = allWalletPoliciesNonZero.filter(c => c.status !== 'C');
  const walletCancelledPolicies = allWalletPoliciesNonZero.filter(c => c.status === 'C');

  // Personal production totals (use stored total_api from DB to avoid floating-point drift)
  const personalTotalApi = personalPolicies.reduce((sum, item) => sum + (parseFloat(item.total_api) || 0), 0);
  const personalTotalCommission = personalPolicies.reduce((sum, item) => sum + item.total_commission, 0);

  // Team production totals
  const teamTotalApi = teamProductionPolicies.reduce((sum, item) => sum + (parseFloat(item.total_api) || 0), 0);
  const teamTotalCommission = teamProductionPolicies.reduce((sum, item) => sum + item.total_commission, 0);

  // Wallet totals for CARTEIRA DE CLIENTES section
  const walletTotalApi = walletPolicies.reduce((sum, item) => sum + (parseFloat(item.total_api) || 0), 0);
  const walletTotalCommission = walletPolicies.reduce((sum, item) => sum + item.total_commission, 0);

  // Charged value totals (for Valor Cobrado column in subtotals)
  const personalTotalCharged = personalPolicies.reduce((sum, item) => sum + getChargedValue(item), 0);
  const teamTotalCharged = teamProductionPolicies.reduce((sum, item) => sum + getChargedValue(item), 0);
  const walletTotalCharged = walletPolicies.reduce((sum, item) => sum + getChargedValue(item), 0);

  // Grand total API (personal + team + wallet)
  const grandTotalApi = personalTotalApi + teamTotalApi + walletTotalApi;

  // Comissão a devolver — apenas produção pessoal e equipa (canceladas de carteira não contam)
  const nonWalletRefundTotal = personalCancelledPolicies.reduce((s, c) => s + c.total_commission, 0)
    + teamCancelledPolicies.reduce((s, c) => s + c.total_commission, 0);

  // Split fundings by type: personal (Exclusivo) and team (Ligado)
  const personalFundings = fundings.filter(f => f.type === 'Exclusivo');
  const teamFundings = fundings.filter(f => f.type === 'Ligado');
  const personalFundingCommission = personalFundings.reduce((sum, f) => sum + (f.commission || 0), 0);
  const teamFundingCommission = teamFundings.reduce((sum, f) => sum + (f.commission || 0), 0);
  const personalRoyal = fundingTotals?.Exclusivo?.royal_receivable || 0;
  const teamRoyal = fundingTotals?.Ligado?.royal_receivable || 0;
  const totalFundingCommission = personalFundingCommission + teamFundingCommission + personalRoyal + teamRoyal;

  // Team override rows (CreditTeamManager only — empty array for all other roles)
  const teamOverrides = groupData?.team_overrides || [];
  const teamOverrideTotal = teamOverrides.reduce((s, o) => s + (o.override_amount || 0), 0);
  const teamOverrideRatePct = teamOverrides[0]?.override_rate != null
    ? parseFloat((teamOverrides[0].override_rate * 100).toFixed(3)).toString()
    : null;
  // LF-148: rows written by the assignment-based model are per-process fees
  // (member_role = 'Processo atribuído'); pre-LF-148 receipts keep the old
  // per-member override labels.
  const isGcProcessFee = teamOverrides.some((o) => o.member_role === 'Processo atribuído');
  const teamOverrideSectionTitle = isGcProcessFee
    ? (teamOverrideRatePct ? `PROCESSOS ATRIBUÍDOS (${teamOverrideRatePct}%)` : 'PROCESSOS ATRIBUÍDOS')
    : (teamOverrideRatePct ? `OVERRIDE DE EQUIPA (${teamOverrideRatePct}%)` : 'OVERRIDE DE EQUIPA');

  // Subtotal das linhas ativas (sem canceladas), cada uma já arredondada ao
  // cêntimo. For CreditTeamManager, teamOverrideTotal is > 0 and adds her
  // management override. É só o detalhe da tabela: NÃO é a comissão bruta.
  const activeLinesSubtotal = personalTotalCommission + teamTotalCommission + walletTotalCommission + personalFundingCommission + teamFundingCommission + personalRoyal + teamRoyal + (bonusReceivable || 0) + teamOverrideTotal;

  // LF-1599 — «Total de comissão bruta» é a bruta GRAVADA na geração, a mesma
  // do ecrã e da Mida, de onde sai o líquido (bruta − retenção − desconto da
  // dívida + ajustes). Já vem com as devoluções de canceladas e o rappel a
  // devolver descontados, por isso essas linhas aparecem como informação e
  // não se subtraem outra vez. A soma das linhas ficava abaixo do líquido
  // (arredondamentos) e deixava as devoluções de fora.
  const displayedGross = groupData?.gross_commission ?? activeLinesSubtotal;

  // LF-1599 (validation) — the stored gross comes from unrounded amounts, the
  // table subtotal from lines rounded to the cent, so they can differ by a few
  // cents. Show that gap as its own line so the totals close on the page
  // (subtotal − refunds − rappel to return + rounding = gross). Only a gap
  // under 1 € is rounding; anything larger is not labelled as such.
  const refundShown = groupData?.commission_refund_total ?? nonWalletRefundTotal;
  const roundingGap = Math.round((displayedGross - (activeLinesSubtotal - refundShown - (bonusRefund || 0))) * 100) / 100;
  const showRoundingGap = Math.abs(roundingGap) >= 0.01 && Math.abs(roundingGap) < 1;

  // Get user role label
  const userRole = groupData?.user?.role;
  const roleLabel = ROLE_LABELS[userRole] || userRole || 'Consultor(a)';
  // Gestor(a) de Crédito: recibo só de financiamentos — esconder tudo de seguros
  // (API pessoais/equipa, Valor em Carteira, Produção Pessoal, Carteira de Clientes).
  const isCreditManager = userRole === 'CreditTeamManager';

  // Formatar data do documento — uses commission period, not generation date
  const formatarData = () => {
    const commMonth = groupData?.month;
    const commYear = groupData?.year;
    if (commMonth && commYear) {
      const data = new Date(commYear, commMonth - 1, 1);
      const mes = data.toLocaleString('pt-PT', { month: 'long' });
      return `${mes.charAt(0).toUpperCase() + mes.slice(1)}, ${commYear}`;
    }
    const data = new Date();
    const mes = data.toLocaleString('pt-PT', { month: 'long' });
    const ano = data.getFullYear();
    return `${mes.charAt(0).toUpperCase() + mes.slice(1)}, ${ano}`;
  };

  // Render a policy row (shared between personal and team sections)
  const renderPolicyRow = (commission, index) => (
    <View key={index} style={styles.tableRow}>
      <View style={styles.tableCol1}>
        <Text style={styles.tableRowText}>{commission.policy_number}</Text>
        {commission?.policy_creator?.name ? (
          <Text style={[styles.tableRowText, { fontSize: 10, color: '#AAA', marginTop: 2 }]}>
            Gerado por: {commission.policy_creator.name}
          </Text>
        ) : null}
      </View>
      <Text style={[styles.tableRowText, styles.tableCol2]}>{formatDatePt(commission.start_date, 'dd/MM/yyyy')}</Text>
      <Text style={[styles.tableRowText, styles.tableCol3]}>{commission.insurance_type}</Text>
      <Text style={[styles.tableRowText, styles.tableCol4]}>{commission.nif}</Text>
      <Text style={[styles.tableRowText, styles.tableCol5]}>{commission.payment_splitting || 'N/A'}</Text>
      <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(getChargedValue(commission))}</Text>
      <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(parseFloat(commission.total_api) || 0)}</Text>
      <View style={styles.tableCol8}>
        {!groupData?.published && (
          <>
            <Text style={[styles.tableRowText, { fontSize: 9 }]}>
              B: {formatarCurrency(commission.base_commission)}
            </Text>
            <Text style={[styles.tableRowText, { fontSize: 9, marginTop: 1 }]}>
              C: {formatarCurrency(commission.complementary_commission)}
            </Text>
          </>
        )}
        <Text style={[styles.tableRowText, { fontSize: 9, fontWeight: 'bold', marginTop: groupData?.published ? 0 : 1 }]}>
          T: {formatarCurrency(commission.total_commission)}
        </Text>
      </View>
    </View>
  );

  return (
    <Document>
      <Page size="A4" style={styles.page} orientation='landscape'>
        {/* Cabeçalho */}
        <View style={styles.header}>
          <View style={styles.flexRow}>
            <View>
              <Text style={styles.faturaTitle}>FATURA</Text>
              <Text style={styles.faturaNumber}>#{groupData.id.toString().padStart(3, '0')}</Text>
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
                <Text style={styles.infoValue}>{groupData?.user?.name || groupData?.consultor_name || 'N/A'}</Text>
              </View>

              <View style={styles.infoSection}>
                <Text style={styles.infoTitle}>ID do consultor:</Text>
                <Text style={styles.infoValue}>{groupData?.user?.agent_code || 'N/A'}</Text>
              </View>

              <View style={styles.infoSection}>
                <Text style={styles.infoTitle}>Contrato:</Text>
                <Text style={styles.infoValue}>{roleLabel}</Text>
              </View>
            </View>

            {/* Informações financeiras */}
            <View style={styles.financialSection}>
              <View style={styles.infoSection}>
                <Text style={styles.financialTitle}>Fundo de retenção (5%):</Text>
                <Text style={styles.financialValue}>{formatarCurrency(retentionFund).replace(' €', '€')}</Text>
              </View>

              {!isCreditManager && (
                <>
              <View style={styles.infoSection}>
                <Text style={styles.financialTitle}>API Pessoais:</Text>
                <Text style={styles.financialValue}>{formatarCurrency(insuranceTotals?.P?.active_api || personalTotalApi).replace(' €', '€')}</Text>
              </View>

              {(insuranceTotals?.T || teamProductionPolicies.length > 0) && (
                <View style={styles.infoSection}>
                  <Text style={styles.financialTitle}>API de Equipa:</Text>
                  <Text style={styles.financialValue}>{formatarCurrency(insuranceTotals?.T?.active_api || teamTotalApi).replace(' €', '€')}</Text>
                </View>
              )}

              <View style={styles.infoSection}>
                <Text style={styles.financialTitle}>Valor em Carteira:</Text>
                <Text style={[styles.financialValue, { color: '#22C55E' }]}>
                  {formatarCurrency(groupData?.user?.wallet_value || 0).replace(' €', '€')}
                </Text>
              </View>
                </>
              )}
            </View>
          </View>
        </View>

        {!isCreditManager && (
        <>
        {/* Tabela de comissões - PRODUCAO PESSOAL */}
        <View style={{ padding: '0 40px' }}>
          <Text style={styles.sectionTitle}>PRODUCAO PESSOAL</Text>
          <View style={styles.tableHeader}>
            <Text style={[styles.tableHeaderText, styles.tableCol1]}>Nº Apólice</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol2]}>Dia de Início</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol3]}>Tipo de Apólice</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol4]}>NIF</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol5]}>Fracionamento</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol6]}>Valor Cobrado</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol7]}>Total Anualizado</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol8]}>Comissão</Text>
          </View>

          {personalPolicies.map((commission, index) => renderPolicyRow(commission, index))}

          {/* Cancelled personal policies — shown right after active, before rappel */}
          {personalCancelledPolicies.length > 0 && (
            <View style={{ marginTop: 8 }}>
              <View style={[styles.tableRow, { backgroundColor: '#3a1c1c' }]}>
                <Text style={[styles.tableRowText, { width: '100%', fontWeight: 'bold', fontSize: 10 }]}>Apólices Canceladas (Produção Pessoal)</Text>
              </View>
              {personalCancelledPolicies.map((commission, index) => {
                const monthsPaid = commission.months_paid || 0;
                const monthsRemaining = Math.max(0, 12 - monthsPaid);
                const originalAnnual = (parseFloat(commission.base_api) || 0) * (parseFloat(commission.base_rate) || 0)
                  + (parseFloat(commission.complementary_api) || 0) * (parseFloat(commission.complementary_rate) || 0);
                return (
                  <View key={`cancel-${index}`} wrap={false}>
                    <View style={[styles.tableRow, { backgroundColor: '#3a1c1c' }]}>
                      <View style={styles.tableCol1}>
                        <Text style={styles.tableRowText}>{commission.policy_number}</Text>
                      </View>
                      <Text style={[styles.tableRowText, styles.tableCol2]}>{formatDatePt(commission.start_date, 'dd/MM/yyyy')}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol3]}>{commission.insurance_type}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol4]}>{commission.nif}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol5]}>{commission.payment_splitting || 'N/A'}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(getChargedValue(commission))}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(parseFloat(commission.total_api) || 0)}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol8, { color: '#FF6B6B' }]}>{formatarCurrency(commission.total_commission)}</Text>
                    </View>
                    <View style={{ backgroundColor: '#2d1a1a', paddingHorizontal: 12, paddingVertical: 4 }}>
                      <Text style={{ fontSize: 7, color: '#CC9999' }}>
                        Comissão anual original: {formatarCurrency(originalAnnual)} | {monthsPaid} meses pagos de 12 | Restantes: {monthsRemaining} meses | Devolução: {formatarCurrency(originalAnnual)} × {monthsRemaining}/12 = {formatarCurrency(commission.total_commission)}
                      </Text>
                    </View>
                  </View>
                );
              })}
              {/* Total Cancelado — escondido porque já está reflectido no Subtotal Pessoal */}
              {/* <View style={styles.summaryRow}>
                <Text style={[styles.tableRowText, styles.tableCol5]}>Total Cancelado</Text>
                <Text style={[styles.tableRowText, styles.tableCol6]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol7]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol8, { color: '#FF6B6B' }]}>{formatarCurrency(personalCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
              </View> */}
            </View>
          )}

          {/* Rappel pessoal (se aplicável) */}
          {bonusReceivable > 0 && (
            <View style={styles.tableRow}>
              <Text style={[styles.tableRowText, styles.tableCol1]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol2]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol3]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol4]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol5]}>Rappel</Text>
              <Text style={[styles.tableRowText, styles.tableCol6]}>- €</Text>
              <Text style={[styles.tableRowText, styles.tableCol7]}>- €</Text>
              <Text style={[styles.tableRowText, styles.tableCol8]}>{formatarCurrency(bonusReceivable)}</Text>
            </View>
          )}

          {/* Rappel a Devolver (se aplicável) */}
          {bonusRefund > 0 && (
            <View>
              <View style={[styles.tableRow, { backgroundColor: '#444' }]}>
                <Text style={[styles.tableRowText, styles.tableCol1]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol2]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol3]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol4]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol5]}>Rappel a Devolver</Text>
                <Text style={[styles.tableRowText, styles.tableCol6]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol7]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol8, { color: '#FF6B6B' }]}>{formatarCurrency(-bonusRefund)}</Text>
              </View>
              <View style={{ backgroundColor: '#333', paddingHorizontal: 12, paddingVertical: 4 }}>
                <Text style={{ fontSize: 7, color: '#AAA' }}>
                  Recálculo proporcional do rappel dos meses originais das apólices canceladas abaixo. O rappel do mês de início de cada apólice foi recalculado sem essa apólice e a diferença é devolvida proporcionalmente aos meses restantes.
                </Text>
              </View>
            </View>
          )}

          {/* Subtotal Pessoal — includes active + rappel - cancelled - rappel devolver */}
          <View style={styles.summaryRow}>
            <Text style={[styles.tableRowText, styles.tableCol1]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol2]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol3]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol4]}></Text>
            <Text style={[styles.tableRowText, styles.tableCol5]}>Subtotal Pessoal</Text>
            <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(personalTotalCharged)}</Text>
            <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(personalTotalApi)}</Text>
            <Text style={[styles.tableRowText, styles.tableCol8]}>{formatarCurrency(
              personalTotalCommission
              + bonusReceivable
              - personalCancelledPolicies.reduce((s, c) => s + c.total_commission, 0)
              - bonusRefund
            )}</Text>
          </View>
        </View>

        {/* PRODUCAO DE EQUIPA (apenas se existir ativas ou canceladas) */}
        {(teamProductionPolicies.length > 0 || teamCancelledPolicies.length > 0) && (
          <View style={{ padding: '0 40px' }}>
            <Text style={styles.sectionTitle}>PRODUCAO DE EQUIPA</Text>
            <View style={styles.tableHeader}>
              <Text style={[styles.tableHeaderText, styles.tableCol1]}>Nº Apólice</Text>
              <Text style={[styles.tableHeaderText, styles.tableCol2]}>Dia de Início</Text>
              <Text style={[styles.tableHeaderText, styles.tableCol3]}>Tipo de Apólice</Text>
              <Text style={[styles.tableHeaderText, styles.tableCol4]}>NIF</Text>
              <Text style={[styles.tableHeaderText, styles.tableCol5]}>Fracionamento</Text>
              <Text style={[styles.tableHeaderText, styles.tableCol6]}>Valor Cobrado</Text>
              <Text style={[styles.tableHeaderText, styles.tableCol7]}>Total Anualizado</Text>
              <Text style={[styles.tableHeaderText, styles.tableCol8]}>Comissão</Text>
            </View>

            {teamProductionPolicies.map((commission, index) => renderPolicyRow(commission, index))}

            {/* Team cancelled policies */}
            {teamCancelledPolicies.length > 0 && (
              <View style={{ marginTop: 8 }}>
                <View style={[styles.tableRow, { backgroundColor: '#3a1c1c' }]}>
                  <Text style={[styles.tableRowText, { width: '100%', fontWeight: 'bold', fontSize: 10 }]}>Apólices Canceladas (Produção de Equipa)</Text>
                </View>
                {teamCancelledPolicies.map((commission, index) => {
                  const monthsPaid = commission.months_paid || 0;
                  const monthsRemaining = Math.max(0, 12 - monthsPaid);
                  const originalAnnual = (parseFloat(commission.base_api) || 0) * (parseFloat(commission.base_rate) || 0)
                    + (parseFloat(commission.complementary_api) || 0) * (parseFloat(commission.complementary_rate) || 0);
                  return (
                    <View key={`team-cancel-${index}`} wrap={false}>
                      <View style={[styles.tableRow, { backgroundColor: '#3a1c1c' }]}>
                        <View style={styles.tableCol1}><Text style={styles.tableRowText}>{commission.policy_number}</Text></View>
                        <Text style={[styles.tableRowText, styles.tableCol2]}>{formatDatePt(commission.start_date, 'dd/MM/yyyy')}</Text>
                        <Text style={[styles.tableRowText, styles.tableCol3]}>{commission.insurance_type}</Text>
                        <Text style={[styles.tableRowText, styles.tableCol4]}>{commission.nif}</Text>
                        <Text style={[styles.tableRowText, styles.tableCol5]}>{commission.payment_splitting || 'N/A'}</Text>
                        <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(getChargedValue(commission))}</Text>
                        <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(parseFloat(commission.total_api) || 0)}</Text>
                        <Text style={[styles.tableRowText, styles.tableCol8, { color: '#FF6B6B' }]}>{formatarCurrency(commission.total_commission)}</Text>
                      </View>
                      <View style={{ backgroundColor: '#2d1a1a', paddingHorizontal: 12, paddingVertical: 4 }}>
                        <Text style={{ fontSize: 7, color: '#CC9999' }}>
                          Comissão anual original: {formatarCurrency(originalAnnual)} | {monthsPaid} meses pagos de 12 | Restantes: {monthsRemaining} meses | Devolução: {formatarCurrency(originalAnnual)} × {monthsRemaining}/12 = {formatarCurrency(commission.total_commission)}
                        </Text>
                      </View>
                    </View>
                  );
                })}
                {/* Total Cancelado Equipa — escondido porque já está reflectido no Subtotal Equipa */}
                {/* <View style={styles.summaryRow}>
                  <Text style={[styles.tableRowText, styles.tableCol5]}>Total Cancelado Equipa</Text>
                  <Text style={[styles.tableRowText, styles.tableCol6]}></Text>
                  <Text style={[styles.tableRowText, styles.tableCol7]}></Text>
                  <Text style={[styles.tableRowText, styles.tableCol8, { color: '#FF6B6B' }]}>{formatarCurrency(teamCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
                </View> */}
              </View>
            )}

            {/* Subtotal Equipa — includes team cancelled */}
            <View style={styles.summaryRow}>
              <Text style={[styles.tableRowText, styles.tableCol1]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol2]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol3]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol4]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol5]}>Subtotal Equipa</Text>
              <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(teamTotalCharged)}</Text>
              <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(teamTotalApi)}</Text>
              <Text style={[styles.tableRowText, styles.tableCol8]}>{formatarCurrency(teamTotalCommission - teamCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
            </View>
          </View>
        )}
        </>
        )}

        {/* Cancelled personal policies are now shown in the PRODUCAO PESSOAL section above */}

        {/* Segunda página */}
        <View style={{ marginTop: 50, padding: '0 40px' }}>
          {!isCreditManager && (
          <>
          <Text style={styles.carteiraTitulo}>CARTEIRA DE CLIENTES</Text>

          <View style={styles.tableHeader}>
            <Text style={[styles.tableHeaderText, styles.tableCol1]}>Nº Apólice</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol2]}>Dia de Início</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol3]}>Tipo de Apólice</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol4]}>NIF</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol5]}>Fracionamento</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol6]}>Valor Cobrado</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol7]}>Total Anualizado</Text>
            <Text style={[styles.tableHeaderText, styles.tableCol8]}>Comissão</Text>
          </View>

          {/* Wallet policy rows */}
          {walletPolicies.length > 0 ? walletPolicies.map((commission, index) => (
            <View key={index} style={styles.tableRow}>
              <View style={styles.tableCol1}>
                <Text style={styles.tableRowText}>{commission.policy_number}</Text>
                {commission?.policy_creator?.name ? (
                  <Text style={[styles.tableRowText, { fontSize: 10, color: '#AAA', marginTop: 2 }]}>
                    Gerado por: {commission.policy_creator.name}
                  </Text>
                ) : null}
                {commission.months_paid > 1 && (
                  <Text style={[styles.tableRowText, { fontSize: 9, color: '#E67E22', marginTop: 2 }]}>
                    Recuperação de {commission.months_paid} meses (reativação)
                  </Text>
                )}
              </View>
              <Text style={[styles.tableRowText, styles.tableCol2]}>{formatDatePt(commission.start_date, 'dd/MM/yyyy')}</Text>
              <Text style={[styles.tableRowText, styles.tableCol3]}>{commission.insurance_type}</Text>
              <Text style={[styles.tableRowText, styles.tableCol4]}>{commission.nif}</Text>
              <Text style={[styles.tableRowText, styles.tableCol5]}>{commission.payment_splitting || 'N/A'}</Text>
              <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(getChargedValue(commission))}</Text>
              <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(parseFloat(commission.total_api) || 0)}</Text>
              <View style={styles.tableCol8}>
                <Text style={[styles.tableRowText, { fontSize: 9 }]}>
                  B: {formatarCurrency(commission.base_commission)} {/* ({((commission.base_rate || 0) * 100).toFixed(0)}%) */}
                </Text>
                <Text style={[styles.tableRowText, { fontSize: 9, marginTop: 1 }]}>
                  C: {formatarCurrency(commission.complementary_commission)} {/* ({((commission.complementary_rate || 0) * 100).toFixed(0)}%) */}
                </Text>
                <Text style={[styles.tableRowText, { fontSize: 9, fontWeight: 'bold', marginTop: 1 }]}>
                  T: {formatarCurrency(commission.total_commission)}
                </Text>
              </View>
            </View>
          )) : (
            <View style={styles.tableRow}>
              <Text style={[styles.tableRowText, styles.tableCol1]}>-</Text>
              <Text style={[styles.tableRowText, styles.tableCol2]}>-</Text>
              <Text style={[styles.tableRowText, styles.tableCol3]}>-</Text>
              <Text style={[styles.tableRowText, styles.tableCol4]}>-</Text>
              <Text style={[styles.tableRowText, styles.tableCol5]}>-</Text>
              <Text style={[styles.tableRowText, styles.tableCol6]}>- €</Text>
              <Text style={[styles.tableRowText, styles.tableCol7]}>- €</Text>
              <Text style={[styles.tableRowText, styles.tableCol8]}>- €</Text>
            </View>
          )}

          {/* Cancelled wallet policies subsection */}
          {walletCancelledPolicies.length > 0 && (
            <View style={{ marginTop: 8 }}>
              <View style={[styles.tableRow, { backgroundColor: '#3a1c1c' }]}>
                <Text style={[styles.tableRowText, { width: '100%', fontWeight: 'bold', fontSize: 10 }]}>Apólices Canceladas (Carteira)</Text>
              </View>
              {walletCancelledPolicies.map((commission, index) => {
                const monthsPaid = commission.months_paid || 0;
                const monthsRemaining = Math.max(0, 12 - monthsPaid);
                const originalAnnual = (parseFloat(commission.base_api) || 0) * (parseFloat(commission.base_rate) || 0)
                  + (parseFloat(commission.complementary_api) || 0) * (parseFloat(commission.complementary_rate) || 0);
                return (
                  <View key={`wallet-cancel-${index}`} wrap={false}>
                    <View style={[styles.tableRow, { backgroundColor: '#3a1c1c' }]}>
                      <View style={styles.tableCol1}><Text style={styles.tableRowText}>{commission.policy_number}</Text></View>
                      <Text style={[styles.tableRowText, styles.tableCol2]}>{formatDatePt(commission.start_date, 'dd/MM/yyyy')}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol3]}>{commission.insurance_type}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol4]}>{commission.nif}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol5]}>{commission.payment_splitting || 'N/A'}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(getChargedValue(commission))}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(parseFloat(commission.total_api) || 0)}</Text>
                      <Text style={[styles.tableRowText, styles.tableCol8, { color: '#FF6B6B' }]}>{formatarCurrency(commission.total_commission)}</Text>
                    </View>
                    <View style={{ backgroundColor: '#2d1a1a', paddingHorizontal: 12, paddingVertical: 4 }}>
                      <Text style={{ fontSize: 7, color: '#CC9999' }}>
                        Comissão anual original: {formatarCurrency(originalAnnual)} | {monthsPaid} meses pagos de 12 | Restantes: {monthsRemaining} meses | Devolução: {formatarCurrency(originalAnnual)} × {monthsRemaining}/12 = {formatarCurrency(commission.total_commission)}
                      </Text>
                    </View>
                  </View>
                );
              })}
              {/* Total Cancelado Carteira — escondido a pedido do cliente */}
              {/* <View style={styles.summaryRow}>
                <Text style={[styles.tableRowText, styles.tableCol5]}>Total Cancelado Carteira</Text>
                <Text style={[styles.tableRowText, styles.tableCol6]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol7]}></Text>
                <Text style={[styles.tableRowText, styles.tableCol8, { color: '#FF6B6B' }]}>{formatarCurrency(walletCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
              </View> */}
            </View>
          )}

          {/* Subtotal Carteira */}
          {(walletPolicies.length > 0 || walletCancelledPolicies.length > 0) && (
            <View style={styles.summaryRow}>
              <Text style={[styles.tableRowText, styles.tableCol1]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol2]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol3]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol4]}></Text>
              <Text style={[styles.tableRowText, styles.tableCol5]}>Subtotal Carteira</Text>
              <Text style={[styles.tableRowText, styles.tableCol6]}>{formatarCurrency(walletTotalCharged)}</Text>
              <Text style={[styles.tableRowText, styles.tableCol7]}>{formatarCurrency(walletTotalApi)}</Text>
              <Text style={[styles.tableRowText, styles.tableCol8]}>{formatarCurrency(walletTotalCommission)}</Text>
            </View>
          )}
          </>
          )}

          {/* FINANCIAMENTOS PESSOAIS */}
          {personalFundings.length > 0 && (
            <View style={{ marginTop: 30 }}>
              <Text style={styles.carteiraTitulo}>
                {isCreditManager
                  ? 'FINANCIAMENTOS PESSOAIS'
                  : (teamFundings.length > 0 ? 'PLANO DE ROYALS PESSOAIS' : 'PLANO DE ROYALS')}
              </Text>
              <View style={styles.tableHeader}>
                <Text style={[styles.tableHeaderText, { width: '20%' }]}>Nº Processo</Text>
                <Text style={[styles.tableHeaderText, { width: '20%' }]}>Mês</Text>
                <Text style={[styles.tableHeaderText, { width: '20%' }]}>Produção</Text>
                <Text style={[styles.tableHeaderText, { width: '15%' }]}>Percentagem</Text>
                <Text style={[styles.tableHeaderText, { width: '25%' }]}>{isCreditManager ? 'Comissão' : 'Total de Royals'}</Text>
              </View>
              {personalFundings.map((f, index) => (
                <View key={index} style={styles.tableRow}>
                  <Text style={[styles.tableRowText, { width: '20%' }]}>{f.number || '-'}</Text>
                  <Text style={[styles.tableRowText, { width: '20%' }]}>{f.deed_date ? formatDatePt(f.deed_date, 'dd/MM/yyyy') : '-'}</Text>
                  <Text style={[styles.tableRowText, { width: '20%' }]}>{formatarCurrency(f.deed_amount || 0)}</Text>
                  <Text style={[styles.tableRowText, { width: '15%' }]}>{((f.commission_rate || 0) * 100).toFixed(2)}%</Text>
                  <Text style={[styles.tableRowText, { width: '25%' }]}>{formatarCurrency(f.commission || 0)}</Text>
                </View>
              ))}
              {personalRoyal > 0 && (
                <View style={styles.tableRow}>
                  <Text style={[styles.tableRowText, { width: '60%', fontWeight: 'bold' }]}>Royal</Text>
                  <Text style={[styles.tableRowText, { width: '15%' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '25%', fontWeight: 'bold' }]}>{formatarCurrency(personalRoyal)}</Text>
                </View>
              )}
              <View style={styles.summaryRow}>
                <Text style={[styles.tableRowText, { width: '60%' }]}>{isCreditManager ? 'Total dos Financiamentos' : 'Total dos Royals'}</Text>
                <Text style={[styles.tableRowText, { width: '15%' }]}></Text>
                <Text style={[styles.tableRowText, { width: '25%' }]}>{formatarCurrency(personalFundingCommission + personalRoyal)}</Text>
              </View>
            </View>
          )}

          {/* FINANCIAMENTOS DE EQUIPA */}
          {teamFundings.length > 0 && (
            <View style={{ marginTop: 30 }}>
              <Text style={styles.carteiraTitulo}>{personalFundings.length > 0 ? 'PLANO DE ROYALS DE EQUIPA' : 'PLANO DE ROYALS'}</Text>
              <View style={styles.tableHeader}>
                <Text style={[styles.tableHeaderText, { width: '20%' }]}>Nº Processo</Text>
                <Text style={[styles.tableHeaderText, { width: '20%' }]}>Mês</Text>
                <Text style={[styles.tableHeaderText, { width: '20%' }]}>Produção</Text>
                <Text style={[styles.tableHeaderText, { width: '15%' }]}>Percentagem</Text>
                <Text style={[styles.tableHeaderText, { width: '25%' }]}>Total de Royals</Text>
              </View>
              {teamFundings.map((f, index) => (
                <View key={index} style={styles.tableRow}>
                  <Text style={[styles.tableRowText, { width: '20%' }]}>{f.number || '-'}</Text>
                  <Text style={[styles.tableRowText, { width: '20%' }]}>{f.deed_date ? formatDatePt(f.deed_date, 'dd/MM/yyyy') : '-'}</Text>
                  <Text style={[styles.tableRowText, { width: '20%' }]}>{formatarCurrency(f.deed_amount || 0)}</Text>
                  <Text style={[styles.tableRowText, { width: '15%' }]}>{((f.commission_rate || 0) * 100).toFixed(2)}%</Text>
                  <Text style={[styles.tableRowText, { width: '25%' }]}>{formatarCurrency(f.commission || 0)}</Text>
                </View>
              ))}
              {teamRoyal > 0 && (
                <View style={styles.tableRow}>
                  <Text style={[styles.tableRowText, { width: '60%', fontWeight: 'bold' }]}>Royal</Text>
                  <Text style={[styles.tableRowText, { width: '15%' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '25%', fontWeight: 'bold' }]}>{formatarCurrency(teamRoyal)}</Text>
                </View>
              )}
              <View style={styles.summaryRow}>
                <Text style={[styles.tableRowText, { width: '60%' }]}>Total dos Royals de Equipa</Text>
                <Text style={[styles.tableRowText, { width: '15%' }]}></Text>
                <Text style={[styles.tableRowText, { width: '25%' }]}>{formatarCurrency(teamFundingCommission + teamRoyal)}</Text>
              </View>
            </View>
          )}

          {/* OVERRIDE DE EQUIPA — apenas para Gestora de Crédito */}
          {teamOverrides.length > 0 && (
            <View style={{ marginTop: 30 }}>
              <Text style={styles.carteiraTitulo}>
                {teamOverrideSectionTitle}
              </Text>
              <View style={styles.tableHeader}>
                <Text style={[styles.tableHeaderText, { width: '40%' }]}>{isGcProcessFee ? 'Processo' : 'Membro'}</Text>
                <Text style={[styles.tableHeaderText, { width: '25%' }]}>{isGcProcessFee ? 'Tipo' : 'Cargo'}</Text>
                <Text style={[styles.tableHeaderText, { width: '20%' }]}>Escriturado</Text>
                <Text style={[styles.tableHeaderText, { width: '15%' }]}>Override</Text>
              </View>
              {teamOverrides.map((o, index) => (
                <View key={index} style={styles.tableRow}>
                  <Text style={[styles.tableRowText, { width: '40%' }]}>{o.member_name || '-'}</Text>
                  <Text style={[styles.tableRowText, { width: '25%' }]}>{o.member_role || '-'}</Text>
                  <Text style={[styles.tableRowText, { width: '20%' }]}>{formatarCurrency(o.base_amount || 0)}</Text>
                  <Text style={[styles.tableRowText, { width: '15%' }]}>{formatarCurrency(o.override_amount || 0)}</Text>
                </View>
              ))}
              <View style={styles.summaryRow}>
                <Text style={[styles.tableRowText, { width: '65%' }]}>{isGcProcessFee ? 'Subtotal Processos Atribuídos' : 'Subtotal Override'}</Text>
                <Text style={[styles.tableRowText, { width: '20%' }]}></Text>
                <Text style={[styles.tableRowText, { width: '15%' }]}>{formatarCurrency(teamOverrideTotal)}</Text>
              </View>
            </View>
          )}

          {/* Resumo de composição da comissão bruta */}
          <View style={{ marginTop: 25, borderTopWidth: 2, borderTopColor: '#FFB100', paddingTop: 10 }}>
            <Text style={{ fontSize: 11, fontWeight: 'bold', color: '#FFB100', marginBottom: 8 }}>RESUMO DA COMISSÃO BRUTA</Text>

            {/* Cabeçalho do resumo */}
            <View style={{ flexDirection: 'row', paddingVertical: 4, paddingHorizontal: 8, borderBottomWidth: 1, borderBottomColor: '#555' }}>
              <Text style={[styles.tableRowText, { width: '40%', fontSize: 9, color: '#999' }]}></Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontSize: 9, color: '#999' }]}>Valor Cobrado</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontSize: 9, color: '#999' }]}>Total API</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontSize: 9, color: '#999' }]}>Comissão</Text>
            </View>

            {!isCreditManager && (
            <>
            {/* Subtotal Produção Pessoal */}
            <View style={{ flexDirection: 'row', paddingVertical: 3, paddingHorizontal: 8 }}>
              <Text style={[styles.tableRowText, { width: '40%' }]}>Produção Pessoal</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(personalTotalCharged)}</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(personalTotalApi)}</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(personalTotalCommission)}</Text>
            </View>
            {personalCancelledPolicies.length > 0 && (
              <>
                <View style={{ flexDirection: 'row', paddingVertical: 2, paddingHorizontal: 16 }}>
                  <Text style={[styles.tableRowText, { width: '40%', fontSize: 9, color: '#CC9999' }]}>(-) Cancelados Pessoal</Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontSize: 9, color: '#FF6B6B' }]}>-{formatarCurrency(personalCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
                </View>
                <View style={{ flexDirection: 'row', paddingVertical: 2, paddingHorizontal: 16 }}>
                  <Text style={[styles.tableRowText, { width: '40%', fontSize: 9, fontWeight: 'bold' }]}>(=) Líquido Pessoal</Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontSize: 9, fontWeight: 'bold' }]}>{formatarCurrency(personalTotalCommission - personalCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
                </View>
              </>
            )}

            {/* Subtotal Produção Equipa */}
            {teamProductionPolicies.length > 0 && (
              <View style={{ flexDirection: 'row', paddingVertical: 3, paddingHorizontal: 8 }}>
                <Text style={[styles.tableRowText, { width: '40%' }]}>Produção de Equipa</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(teamTotalCharged)}</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(teamTotalApi)}</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(teamTotalCommission)}</Text>
              </View>
            )}
            {teamCancelledPolicies.length > 0 && (
              <>
                <View style={{ flexDirection: 'row', paddingVertical: 2, paddingHorizontal: 16 }}>
                  <Text style={[styles.tableRowText, { width: '40%', fontSize: 9, color: '#CC9999' }]}>(-) Cancelados Equipa</Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontSize: 9, color: '#FF6B6B' }]}>-{formatarCurrency(teamCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
                </View>
                <View style={{ flexDirection: 'row', paddingVertical: 2, paddingHorizontal: 16 }}>
                  <Text style={[styles.tableRowText, { width: '40%', fontSize: 9, fontWeight: 'bold' }]}>(=) Líquido Equipa</Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}></Text>
                  <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontSize: 9, fontWeight: 'bold' }]}>{formatarCurrency(teamTotalCommission - teamCancelledPolicies.reduce((s, c) => s + c.total_commission, 0))}</Text>
                </View>
              </>
            )}

            {/* Subtotal Carteira */}
            {walletPolicies.length > 0 && (
              <View style={{ flexDirection: 'row', paddingVertical: 3, paddingHorizontal: 8 }}>
                <Text style={[styles.tableRowText, { width: '40%' }]}>Carteira de Clientes</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(walletTotalCharged)}</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(walletTotalApi)}</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(walletTotalCommission)}</Text>
              </View>
            )}
            </>
            )}

            {/* Subtotal Plano de Royals */}
            {totalFundingCommission > 0 && (
              <View style={{ flexDirection: 'row', paddingVertical: 3, paddingHorizontal: 8 }}>
                <Text style={[styles.tableRowText, { width: '40%' }]}>{isCreditManager ? 'Financiamentos Pessoais' : 'Plano de Royals'}</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>—</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>—</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(totalFundingCommission)}</Text>
              </View>
            )}

            {/* Override de Equipa (CreditTeamManager) */}
            {teamOverrideTotal > 0 && (
              <View style={{ flexDirection: 'row', paddingVertical: 3, paddingHorizontal: 8 }}>
                <Text style={[styles.tableRowText, { width: '40%' }]}>{isGcProcessFee ? 'Processos Atribuídos (GC)' : 'Override de Equipa'}</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>—</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>—</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(teamOverrideTotal)}</Text>
              </View>
            )}

            {/* Rappel */}
            {bonusReceivable > 0 && (
              <View style={{ flexDirection: 'row', paddingVertical: 3, paddingHorizontal: 8 }}>
                <Text style={[styles.tableRowText, { width: '40%' }]}>Rappel</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>—</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>—</Text>
                <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right' }]}>{formatarCurrency(bonusReceivable)}</Text>
              </View>
            )}

            {/* Linha separadora */}
            <View style={{ borderTopWidth: 1, borderTopColor: '#555', marginHorizontal: 8, marginTop: 5 }} />

            {/* TOTAL COMISSÃO BRUTA */}
            <View style={{ flexDirection: 'row', paddingVertical: 6, paddingHorizontal: 8, backgroundColor: '#333' }}>
              <Text style={[styles.tableRowText, { width: '40%', fontWeight: 'bold', fontSize: 11 }]}>SUBTOTAL DAS LINHAS ATIVAS</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontWeight: 'bold' }]}>{formatarCurrency(personalTotalCharged + teamTotalCharged + walletTotalCharged)}</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontWeight: 'bold' }]}>{formatarCurrency(grandTotalApi)}</Text>
              <Text style={[styles.tableRowText, { width: '20%', textAlign: 'right', fontWeight: 'bold', fontSize: 11 }]}>{formatarCurrency(activeLinesSubtotal)}</Text>
            </View>
          </View>

          {/* Resumo final */}
          <View style={styles.totalSection}>
            {/* Categorias por tipo comentadas a pedido do cliente */}
            {/*
            <View style={styles.totalColumn}>
              <Text style={styles.totalLabel}>Pessoal — API:</Text>
              <Text style={styles.totalLabel}>Pessoal — Comissão:</Text>
              {teamProductionPolicies.length > 0 && <Text style={styles.totalLabel}>Equipa — API:</Text>}
              {teamProductionPolicies.length > 0 && <Text style={styles.totalLabel}>Equipa — Comissão:</Text>}
              {walletPolicies.length > 0 && <Text style={styles.totalLabel}>Carteira — API:</Text>}
              {walletPolicies.length > 0 && <Text style={styles.totalLabel}>Carteira — Comissão:</Text>}
              {personalFundings.length > 0 && <Text style={styles.totalLabel}>Financ. Pessoais — Comissão:</Text>}
              {personalRoyal > 0 && <Text style={styles.totalLabel}>Financ. Pessoais — Royal:</Text>}
              {teamFundings.length > 0 && <Text style={styles.totalLabel}>Financ. Equipa — Comissão:</Text>}
              {teamRoyal > 0 && <Text style={styles.totalLabel}>Financ. Equipa — Royal:</Text>}
            </View>
            <View style={styles.totalColumn}>
              <Text style={styles.totalValue}>{formatarCurrency(personalTotalApi)}</Text>
              <Text style={styles.totalValue}>{formatarCurrency(personalTotalCommission)}</Text>
              {teamProductionPolicies.length > 0 && <Text style={styles.totalValue}>{formatarCurrency(teamTotalApi)}</Text>}
              {teamProductionPolicies.length > 0 && <Text style={styles.totalValue}>{formatarCurrency(teamTotalCommission)}</Text>}
              {walletPolicies.length > 0 && <Text style={styles.totalValue}>{formatarCurrency(walletTotalApi)}</Text>}
              {walletPolicies.length > 0 && <Text style={styles.totalValue}>{formatarCurrency(walletTotalCommission)}</Text>}
              {personalFundings.length > 0 && <Text style={styles.totalValue}>{formatarCurrency(personalFundingCommission)}</Text>}
              {personalRoyal > 0 && <Text style={styles.totalValue}>{formatarCurrency(personalRoyal)}</Text>}
              {teamFundings.length > 0 && <Text style={styles.totalValue}>{formatarCurrency(teamFundingCommission)}</Text>}
              {teamRoyal > 0 && <Text style={styles.totalValue}>{formatarCurrency(teamRoyal)}</Text>}
            </View>
            */}
            <View style={{ width: '100%' }}>
              <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                <Text style={[styles.totalLabel, { width: '65%' }]}>Total API de carteira:</Text>
                <Text style={[styles.totalValue, { width: '35%' }]}>{formatarCurrency(grandTotalApi)}</Text>
              </View>
              <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                <Text style={[styles.totalLabel, { width: '65%' }]}>Total de comissão bruta:</Text>
                <Text style={[styles.totalValue, { width: '35%' }]}>{formatarCurrency(displayedGross)}</Text>
              </View>
              {showRoundingGap && (
                <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                  <Text style={[styles.totalLabel, { width: '65%' }]}>Arredondamentos (já incluídos na bruta):</Text>
                  <Text style={[styles.totalValue, { width: '35%' }]}>{roundingGap > 0 ? '+' : ''}{formatarCurrency(roundingGap)}</Text>
                </View>
              )}
              <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                <Text style={[styles.totalLabel, { width: '65%' }]}>Comissão a devolver (já descontada na bruta):</Text>
                {/* The full commission_refund_total (includes wallet
                   cancellations). LF-1599: the gross above is the stored one,
                   which already has it subtracted — shown for information,
                   not to subtract again. Falls back to nonWalletRefundTotal
                   if the API didn't include the field. */}
                <Text style={[styles.totalValue, { width: '35%' }]}>{formatarCurrency(groupData?.commission_refund_total ?? nonWalletRefundTotal)}</Text>
              </View>
              {bonusRefund > 0 && (
                <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                  <Text style={[styles.totalLabel, { width: '65%' }]}>Rappel a devolver (já descontado na bruta):</Text>
                  <Text style={[styles.totalValue, { width: '35%', color: '#FF6B6B' }]}>{formatarCurrency(bonusRefund)}</Text>
                </View>
              )}
              <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                <Text style={[styles.totalLabel, { width: '65%' }]}>Fundo de retenção (este mês):</Text>
                <Text style={[styles.totalValue, { width: '35%' }]}>{formatarCurrency(retentionFund)}</Text>
              </View>
              <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                <Text style={[styles.totalLabel, { width: '65%' }]}>
                  Fundo de retenção de cancelados{retentionFundCap > 0 ? ` (limite ${formatarCurrency(retentionFundCap)})` : ''}:
                </Text>
                <Text style={[styles.totalValue, { width: '35%' }]}>
                  {formatarCurrency(retentionFundTotal)}
                  {retentionFundCap > 0 && retentionFundRemaining === 0 ? ' (limite)' : ''}
                </Text>
              </View>
              {cancellationDebtCreated > 0 && (
                <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                  <Text style={[styles.totalLabel, { width: '65%', color: '#FF6B6B' }]}>Dívida de cancelados (este mês):</Text>
                  <Text style={[styles.totalValue, { width: '35%', color: '#FF6B6B' }]}>{formatarCurrency(cancellationDebtCreated)}</Text>
                </View>
              )}
              {/* Desconto da dívida de cancelados recuperada este mês + saldo restante,
                  para que o Total Líquido feche à vista (pedido do Francisco, 06/2026). */}
              {cancellationDebtDeducted > 0 && (
                <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                  <Text style={[styles.totalLabel, { width: '65%', color: '#E67E22' }]}>Desconto dívida de cancelados:</Text>
                  <Text style={[styles.totalValue, { width: '35%', color: '#E67E22' }]}>-{formatarCurrency(cancellationDebtDeducted)}</Text>
                </View>
              )}
              {debtBalance > 0 && (
                <View style={{ flexDirection: 'row', marginBottom: 3 }}>
                  <Text style={[styles.totalLabel, { width: '65%', color: '#E67E22' }]}>Dívida de cancelados (após desconto):</Text>
                  <Text style={[styles.totalValue, { width: '35%', color: '#E67E22' }]}>{formatarCurrency(debtBalance)}</Text>
                </View>
              )}
            </View>
          </View>

          {/* Ajustes Manuais */}
          {groupData?.adjustments?.length > 0 && (
            <View style={{ marginTop: 20 }}>
              <Text style={[styles.carteiraTitulo, { fontSize: 12 }]}>AJUSTES MANUAIS</Text>
              {groupData.adjustments.map((adj, i) => (
                <View key={i} style={[styles.tableRow, { backgroundColor: adj.amount >= 0 ? '#1a2d1a' : '#2d1a1a' }]}>
                  <Text style={[styles.tableRowText, { width: '70%' }]}>{adj.description}</Text>
                  <Text style={[styles.tableRowText, { width: '30%', textAlign: 'right', color: adj.amount >= 0 ? '#4ade80' : '#FF6B6B' }]}>
                    {adj.amount >= 0 ? '+' : ''}{formatarCurrency(adj.amount)}
                  </Text>
                </View>
              ))}
              <View style={styles.summaryRow}>
                <Text style={[styles.tableRowText, { width: '70%', fontWeight: 'bold' }]}>Total Ajustes</Text>
                <Text style={[styles.tableRowText, { width: '30%', textAlign: 'right', fontWeight: 'bold', color: groupData.adjustments_total >= 0 ? '#4ade80' : '#FF6B6B' }]}>
                  {groupData.adjustments_total >= 0 ? '+' : ''}{formatarCurrency(groupData.adjustments_total)}
                </Text>
              </View>
            </View>
          )}

          {/* Total Líquido — read the stored net_amount (calculator's
             authoritative value) plus any manual adjustments. Recomputing
             locally drifted by 0.02€ from rounding twice and missed wallet
             refunds entirely. */}
          <View style={{ marginTop: 30, width: '100%' }}>
            <View style={{ flexDirection: 'row' }}>
              <Text style={[styles.totalLabel, { width: '65%', fontSize: 20, fontWeight: 'bold' }]}>Total Líquido:</Text>
              <Text style={[styles.totalValue, { width: '35%', fontSize: 24 }]}>
                {formatarCurrency(groupData?.net_amount ?? 0)}
              </Text>
            </View>
          </View>
        </View>

        {/* Rodapé */}
        <Text style={styles.footer}>GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA</Text>
      </Page>
    </Document>
  );
};

const ComissionPdfGenerator = ({ groupData, commissions, fundings = [], fundingTotals = {} }) => {
  const [isGenerating, setIsGenerating] = useState(false);
  const [pdfBlob, setPdfBlob] = useState(null);
  const [pdfUrl, setPdfUrl] = useState(null);

  // Revoke object URL when it changes or on unmount to prevent memory leaks
  useEffect(() => {
    return () => {
      if (pdfUrl) {
        URL.revokeObjectURL(pdfUrl);
      }
    };
  }, [pdfUrl]);

  // Gerar nome do arquivo baseado nos dados do grupo
  const getFilename = () => {
    const commMonth = groupData?.month ? String(groupData.month).padStart(2, '0') : '';
    const commYear = groupData?.year || '';
    const dateStr = commMonth && commYear ? `${commYear}-${commMonth}` : new Date().toISOString().split('T')[0];
    const groupId = groupData?.id || 'grupo';
    const groupName = groupData?.name?.replace(/[^a-zA-Z0-9]/g, '_') || 'comissao';
    return `recibo_${groupName}_${groupId}_${dateStr}.pdf`;
  };

  const handlePreviewPdf = async () => {
    if (pdfUrl) {
      window.open(pdfUrl, '_blank');
      return;
    }

    setIsGenerating(true);
    try {
      // Gerar o PDF - pass insurance_totals if available in groupData
      const blob = await pdf(<InvoiceDocument groupData={groupData} commissions={commissions} insuranceTotals={groupData?.insurance_totals} fundings={fundings} fundingTotals={fundingTotals} logoUrl="/img/logo.png" />).toBlob();

      const url = URL.createObjectURL(blob);
      setPdfBlob(blob);
      setPdfUrl(url);

      window.open(url, '_blank');

      handleToast({
        message: 'PDF gerado com sucesso!',
        type: 'success',
        description: 'O PDF foi gerado e aberto em uma nova aba.'
      });
    } catch (error) {
      console.error('Erro ao gerar o PDF:', error?.message, error?.response?.status);
      handleToast({
        message: 'Erro ao gerar o PDF',
        type: 'error',
        description: 'Ocorreu um erro ao gerar o PDF. Tente novamente.'
      });
    } finally {
      setIsGenerating(false);
    }
  };

  const handleDownloadPdf = async () => {
    setIsGenerating(true);
    try {

      const blob = pdfBlob || await pdf(<InvoiceDocument groupData={groupData} commissions={commissions} insuranceTotals={groupData?.insurance_totals} fundings={fundings} fundingTotals={fundingTotals} logoUrl="/img/logo.png" />).toBlob();

      if (!pdfBlob) {
        setPdfBlob(blob);
        const url = URL.createObjectURL(blob);
        setPdfUrl(url);
      }

      saveAs(blob, getFilename());

      handleToast({
        message: 'PDF baixado com sucesso!',
        type: 'success',
        description: 'O PDF foi baixado para o seu dispositivo.'
      });
    } catch (error) {
      console.error('Erro ao baixar o PDF:', error?.message, error?.response?.status);
      handleToast({
        message: 'Erro ao baixar o PDF',
        type: 'error',
        description: 'Ocorreu um erro ao baixar o PDF. Tente novamente.'
      });
    } finally {
      setIsGenerating(false);
    }
  };



  return (
    <div className="flex flex-col space-y-6 px-4 py-2">
      <Card className="p-6 bg-white border-0 ">
        <div className="flex flex-col space-y-6">
          <div className="flex items-center justify-between">
            <h3 className="text-base font-semibold text-primary">Resumo de comissões</h3>
            <span className="text-sm text-neutral-600">
              Total: {formatarCurrency(groupData?.total_value || 0)}
            </span>
          </div>

          <div className="bg-neutral-50 p-4 rounded-lg border border-neutral-100">
            <p className="text-sm text-neutral-700 mb-4">
              Gere o resumo deste grupo de comissões em formato PDF para download, visualização ou salvamento no sistema.
            </p>

            <div className="flex flex-col items-start justify-start ">
              <div className="text-sm">
                <p className="font-medium text-primary">Grupo: {groupData?.name}</p>
                <p className="text-neutral-600">Comissões: {commissions?.length || 0}</p>
                <p className="text-neutral-600">Data: {formatDatePt(groupData?.publication_date || new Date())}</p>
              </div>

              <div className="flex gap-2 flex-col w-full mt-4">
                <Button variant="dark" size="sm"
                  onClick={handlePreviewPdf}
                  disabled={isGenerating}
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

                <Button variant="primary" size="sm"
                  onClick={handleDownloadPdf}
                  disabled={isGenerating}
                >
                  <Download className="mr-2 h-4 w-4" />
                  Download
                </Button>

              </div>
            </div>
          </div>

          <div className="bg-blue-50 p-4 rounded-lg border border-blue-200">
            <div className="flex items-start space-x-3">

              <div>
                <h4 className="text-sm font-medium text-primary">Informação</h4>
                <p className="text-xs text-neutral-700 mt-1">
                  Este recibo contém todas as comissões agrupadas neste grupo. Após gerar o recibo,
                  você pode visualizá-lo, baixá-lo ou salvá-lo no sistema para referência futura.
                </p>
              </div>
            </div>
          </div>
        </div>
      </Card>
    </div>
  );
};

export default ComissionPdfGenerator;

# Update de Comissões — 23 de Março de 2026

---

## Correções ao Feedback de 20 de Março

### 1. Valor de carteira por agente muito baixo (CRÍTICO — Corrigido)

**Problema:** O Luís Bicho aparecia com 16.999€ e 31 apólices no sistema, enquanto a carteira da Liliana mostra 40.296€. A Dora Silveira também apresentava valores inferiores.

**Causa:** O sistema apenas contava apólices com estado `all_paid` (pagamentos em dia). O Luís Bicho tem 89 apólices ativas, mas apenas 31 estão com todos os pagamentos em dia. As 54 em cobrança (32.433€) e 4 com atraso (2.996€) eram excluídas.

**Requisito do cliente:** "Para a carteira consideramos tudo menos as anuladas."

**Correção:** A carteira agora inclui **todas as apólices ativas não canceladas**, independentemente do estado de pagamento. O "Valor em Carteira (em dia)" continua disponível como métrica separada.

**Resultado:**
| Agente | Antes | Depois | Liliana |
|--------|-------|--------|---------|
| Luís Bicho | 16.999€ (31 apólices) | **52.430€ (89 apólices)** | 40.296€ |

A diferença face à Liliana (52K vs 40K) deve-se à atualização de prémios pelos ficheiros RVS com valores mais recentes.

### 2. Taxas de comissão 0% nos recibos PDF (Corrigido)

**Problema:** Os recibos PDF mostravam "B: 0,00€ (0%)" e "C: 0,00€ (0%)" em todas as apólices.

**Causa:** Quando existem dados de pagamento RVS, o sistema usa os valores reais de comissão da Real Vida em vez de calcular taxas. Mas o campo da taxa ficava a 0%, o que era confuso no PDF.

**Correção:** O sistema agora calcula a taxa efetiva a partir dos dados RVS (comissão ÷ prémio) para apresentação no PDF. Corrigido tanto para Consultores como para Diretores de Equipa.

---

## Estado Atual

| Métrica | Valor |
|---------|-------|
| Apólices ativas | 1.327 |
| Valor total em carteira | **805.114€** |
| Comissões Janeiro | 120 |
| Comissões Fevereiro | 140 |
| Apólices não identificadas | 0 |

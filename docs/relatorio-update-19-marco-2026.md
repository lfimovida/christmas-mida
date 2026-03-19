# Update de Comissões — 19 de Março de 2026

**Complemento ao relatório de revisão de 18 de Março**

---

## Correções Adicionais

### 1. Valores de carteira atualizados pela Real Vida (Corrigido)
Os valores das apólices (`base_api`) são agora corretamente atualizados com os dados dos ficheiros RVS, anualizando o `Prémio Comercial` de acordo com o fracionamento da apólice (mensal×12, trimestral×4, semestral×2, anual×1).

### 2. "Valor em Carteira (em dia)" mostrava valor incorreto (Corrigido)
A função que calcula o valor em carteira "em dia" somava o valor dos recibos individuais pagos em vez de usar o valor anualizado. Uma apólice mensal de 50€/mês aparecia como 50€ em vez de 600€. Corrigido para usar sempre o valor anualizado.

### 3. Financiamentos nos recibos de comissão (Corrigido)
O endpoint de comissões carregava os dados de financiamentos mas não os devolvia na resposta. Adicionados `fundings` e `funding_totals` ao JSON. O PDF agora inclui a secção **FINANCIAMENTOS** com tabela de processos, data de escritura, valor, taxa e comissão.

**Demo:** O recibo do Luís Bicho (Janeiro 2026) inclui 2 financiamentos de demonstração (FC-2026-001: 150.000€ e FC-2026-002: 200.000€) para validação visual. Para ver: Debug Comissões → Luís Bicho → Ver Detalhes → Gerar resumo → Visualizar.

### 4. Re-importação da carteira atualizada (Liliana)
Reimportámos todas as apólices a partir do ficheiro `Carteira dos Mediadores 2026.xlsx` com `--force`, atualizando 1.328 apólices com os valores mais recentes da Liliana.

---

## Estado Atual

| Métrica | Valor |
|---------|-------|
| Apólices ativas | 1.281 |
| Valor total em carteira | **676.014,68€** |
| Valor em carteira "em dia" | **~446.547€** (apólices com pagamentos em dia) |
| Apólices com pagamentos em dia | 920 |
| Apólices em cobrança | 343 |
| Apólices com atraso | 18 |
| Referência RVS (Janeiro) | 627.547€ / 1.277 apólices |
| Diferença | +48.467€ (valores de Fev mais recentes que Jan) |

---

## Comparação por Agente

Ficheiro completo: `docs/comparacao-carteiras-por-agente.csv`

| Resultado | Agentes |
|-----------|---------|
| Valor exato (< 1€ diferença) | **72** |
| BD acima (RVS atualizou prémios) | **109** |
| Excel acima | **5** |

A BD é superior na maioria dos casos porque os ficheiros RVS atualizam os prémios para valores correntes, mais recentes que o ficheiro da Liliana.

### Top diferenças

| Agente | Nome | Excel Liliana | BD | Diferença |
|--------|------|---------------|-----|-----------|
| 275 | Luis Bicho | 39.597€ | 51.134€ | +11.537€ |
| 1 | Francisco Barbosa | 75.349€ | 79.467€ | +4.118€ |
| 155 | Paulo Reis | 18.415€ | 22.424€ | +4.009€ |
| 272 | Rui Enes | 10.595€ | 13.131€ | +2.536€ |
| 74 | João Marques | 29.667€ | 32.022€ | +2.355€ |

---

## Validação Visual (Chrome)

Todas as páginas testadas e a funcionar:

| Página | Estado |
|--------|--------|
| Upload drag-and-drop | OK — zona única, classificação automática |
| Pagamentos em atraso | OK — 30.559€ total, 70 agentes |
| Página de debug | OK — carrega instantaneamente |
| Detalhe de comissão | OK — API, carteira, dívida, rappel corretos |
| Geração de PDF | OK — botões Visualizar e Download |
| Dashboard de carteiras | OK — 676.014,68€ total |

---

## Pontos Pendentes

1. **594 apólices só nos ficheiros RVS** — não existem na carteira da Liliana. Francisco indicou que devem ser atribuídas ao seu utilizador. A implementar após confirmação final.

2. **Layout dos recibos PDF** — Francisco reportou que as apólices não estão divididas por secção (Pessoal/Equipa/Carteira). O código faz a divisão corretamente — a validar em sessão conjunta.

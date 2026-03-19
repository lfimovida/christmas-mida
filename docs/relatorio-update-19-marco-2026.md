# Update de Comissões — 19 de Março de 2026

**Complemento ao relatório de revisão de 18 de Março**

---

## Correções e Novas Funcionalidades

### 1. Valores de carteira atualizados pela Real Vida (Corrigido)
Os valores das apólices (`base_api`) são agora corretamente atualizados com os dados dos ficheiros RVS, anualizando o `Prémio Comercial` de acordo com o fracionamento da apólice (mensal×12, trimestral×4, semestral×2, anual×1).

### 2. "Valor em Carteira (em dia)" mostrava valor incorreto (Corrigido)
A função que calcula o valor em carteira "em dia" somava o valor dos recibos individuais pagos em vez de usar o valor anualizado. Uma apólice mensal de 50€/mês aparecia como 50€ em vez de 600€. Corrigido para usar sempre o valor anualizado.

### 3. Financiamentos nos recibos de comissão (Novo)
O PDF de comissões inclui agora a secção **FINANCIAMENTOS** com tabela de processos, data de escritura, valor, taxa e comissão, mais subtotal e linha no resumo final.

**Dados de demonstração:** O recibo do Luís Bicho (Janeiro 2026) inclui 2 financiamentos fictícios para validação visual (FC-2026-001: 150.000€ e FC-2026-002: 200.000€). Estes dados são apenas para demonstração e não representam financiamentos reais. Para ver: Debug Comissões → Luís Bicho → Ver Detalhes → Gerar resumo → Visualizar.

### 4. "Saldo de Dívida" renomeado para "Saldo de Cancelados" (Corrigido)
A etiqueta "Saldo de Dívida" a vermelho dava a entender que o agente deve dinheiro. Renomeado para "Saldo de Cancelados" com cor âmbar e texto explicativo: "Valor acumulado de cancelamentos. Descontado ao recibo apenas quando existem novos cancelamentos."

### 5. Desconto automático do saldo de cancelados no recibo (Novo)
Quando um agente tem saldo de cancelados acumulado E recebe uma comissão positiva, o saldo é agora **descontado automaticamente do valor líquido do recibo**. O desconto é registado no histórico de movimentos e aparece no PDF como "Desconto saldo de cancelados".

**Exemplo real — Luís Bicho (Janeiro 2026):**
- Comissão bruta: 1.740,52€
- Fundo de retenção (5%): -87,03€
- Desconto saldo de cancelados: **-378,60€**
- **Valor líquido: 1.274,89€**
- Saldo de cancelados após desconto: **0,00€**

No total, **118 agentes** tiveram saldo de cancelados descontado das comissões de Janeiro e Fevereiro. Agentes cujo saldo excedeu a comissão ficaram com valor líquido de 0€ e o saldo remanescente transitou para o mês seguinte.

### 6. Re-importação da carteira atualizada (Liliana)
Reimportámos todas as apólices a partir do ficheiro `Carteira dos Mediadores 2026.xlsx` com `--force`, atualizando 1.328 apólices com os valores mais recentes da Liliana.

---

## Estado Atual

| Métrica | Valor |
|---------|-------|
| Apólices ativas | 1.281 |
| Valor total em carteira | **676.014,68€** |
| Valor em carteira "em dia" | **~446.547€** |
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

---

## Validação Visual (Dev)

Todas as páginas testadas no ambiente de desenvolvimento:

| Página | Estado |
|--------|--------|
| Carteiras | OK — 676.014,68€ total, 446.547,45€ em dia |
| Pagamentos em atraso | OK — 30.559€ total, 70 agentes |
| Debug de comissões | OK — carrega instantaneamente |
| Gestão de cancelados (Luís Bicho) | OK — saldo 0€, desconto de 378,60€ no histórico |
| Luís Bicho comissão Jan | OK — valor líquido 1.274,89€ (com desconto) |
| Upload drag-and-drop | OK |
| PDF com financiamentos | OK — secção FINANCIAMENTOS com demo data |

---

## Dados de Demonstração

Os seguintes dados fictícios existem no ambiente de teste para fins de demonstração:

| Dado | Descrição | Onde ver |
|------|-----------|---------|
| FC-2026-001 | Financiamento fictício 150.000€, taxa 0,5%, comissão 750€ | PDF do Luís Bicho (Jan 2026) |
| FC-2026-002 | Financiamento fictício 200.000€, taxa 0,5%, comissão 1.000€ | PDF do Luís Bicho (Jan 2026) |

Todos os restantes dados (comissões, carteiras, saldos de cancelados, descontos) são reais, calculados a partir dos ficheiros RVS e da carteira da Liliana.

---

## Pontos Pendentes

1. **594 apólices só nos ficheiros RVS** — não existem na carteira da Liliana. Francisco indicou que devem ser atribuídas ao seu utilizador. A implementar após confirmação final.

2. **Layout dos recibos PDF** — Francisco reportou que as apólices não estão divididas por secção (Pessoal/Equipa/Carteira). O código faz a divisão corretamente — a validar em sessão conjunta.

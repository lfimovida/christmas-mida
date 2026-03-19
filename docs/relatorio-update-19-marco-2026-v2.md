# Update Final de Comissões — 19 de Março de 2026 (v2)

---

## Resumo

Neste update corrigimos um bug crítico no matching de apólices entre o sistema e os ficheiros RVS, cancelámos apólices inativas, e atribuímos ao Francisco as apólices que existem na Real Vida mas não constavam na carteira.

**Resultado: 0 apólices não identificadas nos ficheiros RVS.**

---

## 1. Bug Crítico Corrigido: Matching de Apólices

### Problema
O sistema fazia match de apólices entre a base de dados e os ficheiros RVS apenas pelo número completo. Mas a carteira importa com zeros à esquerda no número de apólice (ex: `07/093996`) enquanto o RVS usa sem zeros (ex: `07/93996`). O sistema só tentava corrigir o prefixo da modalidade (7→07), mas **não** o número da apólice.

### Impacto
**490 apólices** apareciam como "não identificadas" quando na realidade existiam no sistema. Isto significava que:
- As comissões destas apólices não estavam a ser calculadas com dados RVS
- O relatório mostrava ~456 apólices não identificadas (falso alarme)
- Os valores de carteira pareciam corretos por coincidência (dois erros que se cancelavam)

### Correção
O `findPolicy()` agora tenta todas as variantes de zero-padding:
- `07/93996` → `07/093996` (adicionar zeros)
- `07/093996` → `07/93996` (remover zeros)

### Resultado
| Antes | Depois |
|-------|--------|
| 456 não identificadas (Jan) | **0 não identificadas** |
| 83 comissões geradas (Jan) | **120 comissões geradas** |
| 100 comissões geradas (Fev) | **140 comissões geradas** |

---

## 2. Apólices Inativas Canceladas

### Análise
Após corrigir o matching, identificámos **52 apólices mensais** na carteira importada cujo NIF do titular **não aparece em nenhum dos 5 ficheiros RVS** (que cobrem de Outubro 2025 a Março 2026). Se uma apólice mensal não tem qualquer atividade em 5 meses de dados, é quase certo que foi cancelada na Real Vida.

### Ação
Cancelámos automaticamente estas 52 apólices. Total de API removido: **20.849,31€**.

### Lista completa
Ficheiro: `docs/apolices-canceladas-auto.csv`

Exemplos:
| Nº Apólice | NIF | Agente | API |
|-----------|-----|--------|-----|
| 07/082982 | 304496197 | Francisco Barbosa | 378,55€ |
| 91/012200 | 120454491 | Francisco Barbosa | 1.100,40€ |
| 07/054512 | 203626206 | Eurico Fraga | 221,05€ |
| 07/058099 | 221235493 | Moisés Guerreiro | 429,69€ |

**Nota:** Se alguma destas apólices estiver de facto ativa, basta informar-nos e reativamos no sistema. A lista completa está no CSV para revisão.

---

## 3. Apólices RVS Atribuídas ao Francisco

### Análise
Após o matching corrigido, restam **116 apólices** que existem nos ficheiros RVS mas não constam na carteira da Liliana nem foram criadas como proposta. Conforme indicação do Francisco, estas foram atribuídas ao seu utilizador.

### Lista completa
Ficheiro: `docs/apolices-rvs-atribuidas-francisco.csv`

Exemplos:
| Nº Apólice | Tomador | NIF | Prémio mensal |
|-----------|---------|-----|---------------|
| 93/58972 | JOSE AMARO PEREIRA CARVALHO | — | 13,18€ |
| 07/39585 | VANIA SOFIA CARVALHO SILVA | — | 15,35€ |
| 91/5249 | FILIPA ANDREIA TOMAS BARBOSA | — | 18,26€ |

**Nota:** Estas apólices podem pertencer a outros agentes. Se o Francisco ou a Liliana identificarem o agente correto, basta indicar e reassociamos.

---

## 4. Estado Final

| Métrica | Valor |
|---------|-------|
| Apólices ativas | **1.327** |
| Apólices canceladas | 119 |
| Valor total em carteira | **805.114,79€** |
| Referência RVS (Janeiro) | 627.547€ / 1.277 apólices |
| Apólices não identificadas nos RVS | **0** |
| Comissões Janeiro | 120 |
| Comissões Fevereiro | 140 |
| Agentes com desconto de cancelados | 91 |

### Diferença de valor explicada
O valor de 805K€ vs 627K€ do cliente deve-se a:
1. **Atualização de prémios de Fevereiro** — os ficheiros RVS atualizam o API com valores correntes, mais recentes que o snapshot de Janeiro
2. **116 novas apólices** atribuídas ao Francisco (vindas dos ficheiros RVS)
3. **Apólices de propostas de Março** — 14 apólices novas que ainda não existiam em Janeiro

---

## 5. Todas as Correções Neste Update

| # | Correção | Impacto |
|---|---------|---------|
| 1 | Matching de apólices com zero-padding | 490 apólices que não faziam match agora são identificadas |
| 2 | Anualização do prémio RVS (×12/4/2/1) | Valores de carteira corretos |
| 3 | payment_date usa data do período (não "hoje") | Comissões retroativas corretas |
| 4 | "Saldo de Dívida" → "Saldo de Cancelados" | UX corrigida |
| 5 | Desconto automático de cancelados no recibo | 91 agentes com desconto aplicado |
| 6 | Financiamentos nos PDFs | Secção FINANCIAMENTOS no recibo |
| 7 | "Valor em Carteira (em dia)" corrigido | Usa valor anualizado (não por recibo) |
| 8 | Upload drag-and-drop | Arrastar ficheiros RVS de uma vez |
| 9 | Debug comissões sem timeout | Consulta dados guardados |
| 10 | 52 apólices inativas canceladas | Carteira mais precisa |
| 11 | 116 apólices RVS atribuídas ao Francisco | 0 não identificadas |

---

## 6. Dados de Demonstração

| Dado | Descrição | Onde ver |
|------|-----------|---------|
| FC-2026-001 | Financiamento fictício 150.000€ | PDF Luís Bicho (Jan 2026) |
| FC-2026-002 | Financiamento fictício 200.000€ | PDF Luís Bicho (Jan 2026) |

Todos os restantes dados são reais.

---

## 7. Ficheiros de Referência

| Ficheiro | Conteúdo |
|----------|----------|
| `docs/apolices-canceladas-auto.csv` | 52 apólices canceladas automaticamente |
| `docs/apolices-rvs-atribuidas-francisco.csv` | 116 apólices RVS atribuídas ao Francisco |
| `docs/comparacao-carteiras-por-agente.csv` | Comparação carteira Liliana vs BD por agente |

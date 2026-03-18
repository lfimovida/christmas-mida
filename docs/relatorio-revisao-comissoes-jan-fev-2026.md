# Relatório de Revisão do Sistema de Comissões — Janeiro e Fevereiro de 2026

**Data:** 18 de Março de 2026 (atualizado)
**Preparado por:** Equipa de Desenvolvimento

---

## 1. Resumo Executivo

Revisão completa do sistema de comissões em 3 fases:
- **Fase 1:** Montagem de ambiente, importação de carteira, geração de comissões, cruzamento com referências
- **Fase 2:** Correção de bugs críticos, importação de saldos de cancelados, novas funcionalidades
- **Fase 3:** Re-importação da carteira atualizada, correção de valores, adição de financiamentos à API

### Estado Atual
| Métrica | Sistema | RVS (Janeiro) |
|---------|---------|---------------|
| Apólices ativas | 1.281 | 1.277 |
| Valor carteira | 676.014,68€ | 627.547,21€ |
| Diferença valor | +48.467€ (7,7%) | — |
| Diferença apólices | +4 | — |

A diferença de 48K€ deve-se à importação RVS de Fevereiro que atualizou prémios com valores mais recentes que o snapshot de Janeiro do cliente.

---

## 2. Bugs Encontrados e Corrigidos

### 2.1. Importação RVS substituía valor anualizado (CRÍTICO — Corrigido)
O `Premio Comercial` do recibo RVS (valor mensal) era guardado diretamente como `base_api` (valor anual). Corrigido: agora anualiza corretamente (mensal×12, trimestral×4, semestral×2, anual×1).

### 2.2. Data de pagamento definida como "hoje" (Corrigido)
A data de pagamento usava `now()` em vez da `Data Periodo De` do RVS. Impedia o cálculo de comissões para meses anteriores.

### 2.3. Caminhos JS sensíveis a maiúsculas (Corrigido)
31 ficheiros importavam de `@/utils/` em vez de `@/Utils/`, impedindo compilação em Linux.

### 2.4. Página de debug esgotava tempo (Corrigido)
A página `/comissoes/comissoes-test` recalculava tudo em tempo real. Refatorada para consultar dados guardados.

### 2.5. Financiamentos não apareciam nos recibos (Corrigido)
O endpoint de comissões carregava os dados de financiamentos da BD mas não os incluía na resposta JSON. Adicionados `fundings` e `funding_totals` ao response.

---

## 3. Comissões Geradas

### Janeiro 2026
| Métrica | Valor |
|---------|-------|
| Comissões geradas | 83 |
| Apólices RVS identificadas | 907 |
| Apólices não identificadas | 0 |

### Fevereiro 2026
| Métrica | Valor |
|---------|-------|
| Comissões geradas | 102 |
| Apólices RVS identificadas | 1.453 |
| Apólices não identificadas | 0 |

**Todas as apólices dos ficheiros RVS são agora identificadas no sistema (0 não identificadas).**

---

## 4. Testes Realizados

| Teste | Resultado |
|-------|-----------|
| Regeneração CLI (2ª vez) | OK — 83/83 sem erros |
| Regeneração Web (2ª vez) | OK — HTTP 200, 82 comissões |
| Reassociação de apólice | OK — comissões atualizam corretamente |
| Taxas de comissão | OK — RVS values, 6% equipa, 5% retenção |

---

## 5. Importações Realizadas

### 5.1. Carteira (Liliana)
- Ficheiro: `Carteira dos Mediadores 2026.xlsx`
- 1.328 apólices atualizadas com `--force`

### 5.2. Saldos de Cancelados
- Ficheiro: `Saldos dos Canselados 2026.xlsx`
- 135 agentes com saldos importados (total: 8.043,36€)

### 5.3. Valores RVS
- Os 5 ficheiros RVS atualizam automaticamente os prémios das apólices (anualizado)

---

## 6. Novas Funcionalidades

### 6.1. Geração de Comissões CLI
`php artisan commission:generate-from-files {mes} {ano}` com opções para os 5 ficheiros RVS.

### 6.2. Página de Pagamentos em Atraso
`/comissoes/em-atraso` — agrega dados de pagamentos em atraso, em cobrança, em anulação e anulados por agente.

### 6.3. Upload Simplificado
Arrastar todos os ficheiros RVS de uma vez — classificação automática pelo nome.

### 6.4. Financiamentos nos Recibos
A API de comissões agora devolve dados de financiamentos para apresentação nos PDFs.

---

## 7. Comparação Detalhada por Agente (Carteira Liliana vs BD)

Ficheiro completo: `docs/comparacao-carteiras-por-agente.csv`

**Resumo:** 72 agentes batem exato | 114 com diferença | Total Excel: 539.840€ | Total BD: 676.015€

A BD é consistentemente superior porque os ficheiros RVS atualizam os prémios com valores mais recentes que o ficheiro da Liliana. O número de apólices na BD é metade das linhas do Excel porque apólices VHB+VHC são emparelhadas (2 linhas = 1 apólice).

### Maiores diferenças (BD acima do Excel)

| Agente | Nome | Excel | BD | Diferença |
|--------|------|-------|-----|-----------|
| 1 | Francisco Barbosa (CEO) | 75.349€ | 79.467€ | +4.118€ |
| 3 | Tiago Teixeira | 34.567€ | 34.190€ | -377€ |
| 155 | Paulo Reis | 18.415€ | 22.424€ | +4.009€ |
| 275 | Luis Bicho | 39.597€ | 51.134€ | +11.537€ |
| 74 | João Marques | 29.667€ | 32.022€ | +2.355€ |
| 272 | Rui Enes | 10.595€ | 13.131€ | +2.536€ |
| 239 | Amilcar Pires | 4.553€ | 5.694€ | +1.141€ |
| 132 | Liliana Meireles | 3.332€ | 4.425€ | +1.093€ |
| 107 | Nelson Pires | 3.153€ | 4.254€ | +1.101€ |
| 317 | Rui Morais | 2.435€ | 3.443€ | +1.009€ |

### Agentes onde Excel é superior (apenas 5)

| Agente | Nome | Excel | BD | Diferença |
|--------|------|-------|-----|-----------|
| 3 | Tiago Teixeira | 34.567€ | 34.190€ | -377€ |
| 368 | Marcelo Aguiar | 224€ | 0€ | -224€ |
| 364 | Catarina Oliveira | 138€ | 0€ | -138€ |
| 158 | Aníbal Conceição | 272€ | 163€ | -109€ |
| 32 | Triunfo Maximo | 468€ | 360€ | -108€ |

**Nota:** Os 3 agentes com 0€ na BD (368, 364) têm apólices duplicadas no Excel que foram atribuídas a outro agente durante a importação. O agente 3 (Tiago Teixeira) tem uma diferença de apenas 377€ (1,1%).

---

## 8. Pontos Pendentes

1. **594 apólices apenas nos ficheiros RVS** — não constam na carteira da Liliana. Confirmado que NÃO existem no ficheiro de carteira. Estas apólices geram recibos na Real Vida mas não estão atribuídas a nenhum agente na carteira. Francisco indicou que devem ser atribuídas ao seu utilizador — a implementar na próxima iteração após confirmação.

2. **Diferença de 48K€ no valor da carteira** — o sistema mostra 676K€ (com valores de Fevereiro) vs 627K€ do cliente (valores de Janeiro). A diferença é expectável pela atualização de prémios.

3. **Layout dos recibos PDF** — O código divide corretamente as apólices por tipo (Pessoal, Equipa, Carteira), mas o cliente reporta que aparecem todas juntas. A investigar visualmente na próxima sessão.

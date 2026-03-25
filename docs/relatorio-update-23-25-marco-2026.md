# Update de Comissões — 23 a 25 de Março de 2026

---

## Correções ao Feedback de 20 de Março (23/03)

### 1. Valor de carteira por agente muito baixo (CRÍTICO — Corrigido)

**Problema:** O Luís Bicho aparecia com 16.999€ e 31 apólices no sistema, enquanto a carteira da Liliana mostra 40.296€. A Dora Silveira também apresentava valores inferiores.

**Causa:** O sistema apenas contava apólices com estado `all_paid` (pagamentos em dia). O Luís Bicho tem 89 apólices ativas, mas apenas 31 estão com todos os pagamentos em dia. As 54 em cobrança (32.433€) e 4 com atraso (2.996€) eram excluídas.

**Requisito do cliente:** "Para a carteira consideramos tudo menos as anuladas."

**Correção:** A carteira agora inclui **todas as apólices ativas não canceladas**, independentemente do estado de pagamento. O "Valor em Carteira (em dia)" continua disponível como métrica separada. Corrigido em 3 locais: DashboardController, StaffController e CommissionController.

**Resultado:**
| Agente | Antes | Depois |
|--------|-------|--------|
| Luís Bicho | 16.999€ (31 apólices) | **52.430€ (89 apólices)** |

### 2. Taxas de comissão 0% nos recibos PDF (Corrigido)

**Problema:** Os recibos PDF mostravam "B: 0,00€ (0%)" e "C: 0,00€ (0%)" em todas as apólices.

**Causa:** Quando existem dados de pagamento RVS, o sistema usa os valores reais de comissão da Real Vida em vez de calcular taxas. Mas o campo da taxa ficava a 0%.

**Correção:** O sistema agora calcula a taxa efetiva a partir dos dados RVS (comissão ÷ prémio) para apresentação no PDF. Corrigido tanto para Consultores como para Diretores de Equipa.

---

## Validação da Carteira dos Mediadores (25/03)

Comparação completa do ficheiro **"Carteira dos Mediadores 2026.xlsx"** com a base de dados da plataforma.

### 3. Apólices órfãs eliminadas (CRÍTICO — Corrigido)

**Problema:** Existiam **116 apólices "fantasma"** na base de dados, todas atribuídas ao Francisco Barbosa. Estas apólices inflavam o valor da carteira do Francisco de ~103.000€ para ~141.000€.

**Causa:** Uma versão anterior do código de importação RVS criava automaticamente registos de apólices para pagamentos que não correspondiam a nenhuma apólice existente no sistema, atribuindo-as ao CEO como fallback. Este comportamento já foi corrigido no código (as apólices não correspondidas são apenas reportadas), mas os registos antigos permaneciam na base de dados.

**Correção:** Eliminadas 116 apólices órfãs e 206 pagamentos associados.

### 4. Apólices duplicadas eliminadas (Corrigido)

**Problema:** Existiam **17 apólices duplicadas** — a mesma apólice com diferentes formatos de número (ex: `07/57022` e `07/057022`).

**Causa:** Importações consecutivas com formatos de número diferentes criaram registos duplicados.

**Correção:** Eliminados todos os duplicados, mantendo o registo original com a atribuição de agente correta.

### 5. Formato de número de apólice normalizado (Corrigido)

**Problema:** **102 apólices** tinham números com menos de 6 dígitos após a barra (ex: `07/93996` em vez de `07/093996`), mais 2 casos especiais (`91/91/078039` e `7/164748`).

**Correção:** Todos os números normalizados para o formato XX/XXXXXX (6 dígitos com zero à esquerda). Isto garante correspondência correta com os ficheiros RVS nas futuras importações.

### 6. Apólice com agente incorreto (Corrigido)

**Problema:** A apólice `07/153854` estava atribuída a Luís Bicho, mas no ficheiro Excel pertence a João Marques.

**Correção:** Agente corrigido conforme o ficheiro Excel.

### 7. Apólices com dupla atribuição no ficheiro Excel (REQUER VALIDAÇÃO DO CLIENTE)

**Problema:** Foram detetadas **11 apólices** que aparecem em **duas folhas de agente diferentes** no ficheiro Excel "Carteira dos Mediadores 2026.xlsx". Por exemplo, a apólice `07/093996` aparece tanto na folha do Francisco Barbosa como na do Tiago Teixeira, com exatamente os mesmos valores.

A plataforma só suporta um proprietário por apólice. Neste momento, estas apólices foram atribuídas ao **primeiro agente** (o que aparece primeiro no ficheiro).

| Apólice | Agente 1 (atribuído) | Agente 2 |
|---------|---------------------|----------|
| 07/093996 | Francisco Barbosa | Tiago Teixeira |
| 07/094258 | Francisco Barbosa | Tiago Teixeira |
| 07/144884 | Francisco Barbosa | João Marques |
| 07/068455 | Triunfo Maximo | Hugo Vilhena |
| 08/032379 | João Marques | Carla Sofia Ferreira |
| 07/116661 | Aníbal Conceição | Paula Rita Carvalho |
| 91/055384 | Rui Enes | Marco Faria |
| 07/159839 | Rui Enes | Rui Almeida Brás |
| 07/170002 | Catarina Oliveira | Arlindo Quitério |
| 93/076063 | Catarina Oliveira | Arlindo Quitério |
| 07/180893 | Marcelo Aguiar | Rui Pingo |

**Pedimos que confirmem se estas atribuições estão corretas, ou se alguma deve ser alterada.**

### 8. Formulário de geração de comissões — Bugs corrigidos

- **Upload múltiplo de ficheiros:** Ao carregar os 5 ficheiros RVS de uma só vez, apenas o último era guardado. Corrigido.
- **Classificação de ficheiros com caracteres especiais:** Ficheiros com "ç" ou "ã" no nome (ex: "cobrança", "anulação") não eram reconhecidos no macOS. Corrigido.
- **Etiquetas em inglês no resumo:** "Paid Receipts", "In Collection", etc. foram traduzidas para PT-PT no modal de resumo da importação.

---

## Verificação Final (25/03)

Validação completa do ficheiro "Carteira dos Mediadores 2026.xlsx" contra a base de dados:

| Verificação | Resultado |
|-------------|-----------|
| Apólices do Excel correspondidas na BD | **1.265 / 1.265 (100%)** |
| Apólices órfãs | **0** |
| Apólices duplicadas | **0** |
| Formato de número incorreto | **0** |
| Agente incorreto | **0** |
| Dupla atribuição → Agente 1 | **11/11** |
| Total de apólices na BD | **1.329** |

### Valores da Carteira (após correções)

| Métrica | Valor |
|---------|-------|
| Valor Total em Carteira | **765.234€** |
| Valor em Carteira (em dia) | **371.657€** |
| Francisco Barbosa | **103.383€** (130 apólices) |
| Tiago Teixeira | **53.013€** (75 apólices) |
| Luís Bicho | **52.430€** (89 apólices) |

**Nota sobre a diferença de valores face ao Excel:** A plataforma utiliza o "Prémio Comercial" dos ficheiros RVS (valor total do seguro), enquanto o ficheiro Excel utiliza o "Valor Cobrado" (valor cobrado ao cliente). São métricas diferentes — o Prémio Comercial é sempre superior ao Valor Cobrado.

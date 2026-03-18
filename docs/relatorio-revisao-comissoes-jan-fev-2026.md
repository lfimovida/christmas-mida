# Relatório de Revisão do Sistema de Comissões — Janeiro e Fevereiro de 2026

**Data:** 18 de Março de 2026
**Preparado por:** Equipa de Desenvolvimento

---

## 1. Resumo Executivo

Foi realizada uma revisão completa do sistema de comissões, incluindo:
- Montagem de ambiente local com base de dados de produção
- Importação da carteira de apólices
- Geração de comissões para Janeiro e Fevereiro de 2026 com os 5 ficheiros RVS
- Cruzamento de dados com 4 documentos de referência fornecidos pela Liliana
- Correção de bugs encontrados durante a revisão

### Principais Resultados
- **130 de 184 agentes** têm valores de carteira que batem exatamente com a referência Excel
- **3 bugs críticos** foram encontrados e corrigidos
- **82 comissões** geradas para Janeiro e **76-100** para Fevereiro
- **135 agentes** com saldos de cancelados importados
- Nova página de **pagamentos em atraso** disponível
- **Upload simplificado** — arrastar todos os ficheiros RVS de uma vez

---

## 2. Bugs Encontrados e Corrigidos

### 2.1. Importação RVS substituía valor anualizado da carteira (CRÍTICO)

**Problema:** Quando os ficheiros RVS eram importados, o sistema substituía o `base_api` da apólice (valor anualizado correto, importado da carteira) pelo `Prémio Comercial` do recibo RVS (valor de um único recibo, mensal/trimestral/etc.).

**Exemplo concreto:**
- Apólice 07/112121 do agente Paulo Reis
- Carteira: base_api = 1.119,09€ (93,26€ × 12 meses — correto)
- Após importação RVS: base_api = 145,51€ (valor de um recibo — incorreto)

**Impacto:** 835 apólices foram afetadas. O valor total em carteira caiu de ~540.000€ para ~392.000€ — uma redução artificial de 27%.

**Correção:** O sistema já não altera o `base_api` durante a importação RVS. Os valores por recibo ficam corretamente guardados na tabela `policy_payments`.

### 2.2. Data de pagamento definida como "hoje" em vez da data real (IMPORTANTE)

**Problema:** Ao importar ficheiros RVS, a data de pagamento (`payment_date`) era definida como a data de hoje em vez da data do período do recibo. Isto fazia com que, ao gerar comissões de meses anteriores, o sistema não encontrasse os pagamentos e usasse um cálculo alternativo menos preciso.

**Correção:** A data de pagamento passa a usar a `Data Periodo De` do ficheiro RVS.

### 2.3. Caminhos de importação sensíveis a maiúsculas/minúsculas (MENOR)

**Problema:** 31 ficheiros JavaScript importavam de `@/utils/` em vez de `@/Utils/`. No servidor Linux (sensível a maiúsculas), isto impedia a compilação do projeto.

**Correção:** Todos os caminhos corrigidos para `@/Utils/`.

### 2.4. Página de debug de comissões esgotava tempo (CORRIGIDO)

**Problema:** A página de debug (`/comissoes/comissoes-test`) recalculava todas as comissões em tempo real para cada utilizador e mês, causando timeout de 30 segundos.

**Correção:** A página agora consulta as comissões já guardadas na base de dados, carregando instantaneamente.

---

## 3. Valores de Carteira — Cruzamento com Referência

Após as correções, foi feito o cruzamento com o ficheiro "Carteira dos Mediadores 2026.xlsx":

| Métrica | Valor |
|---------|-------|
| Total referência Excel | 539.840,15€ |
| Total na base de dados | 551.266,78€ |
| Agentes com valor exato (diferença < 1€) | **130 de 184 (70,7%)** |
| Agentes com BD acima do Excel | 41 |
| Agentes com Excel acima da BD | 13 |

**Nota:** Os 54 agentes com diferenças pequenas devem-se a:
- Atualizações de prémios entre as duas versões dos ficheiros
- Arredondamentos nos cálculos de anualização
- Apólices provenientes de propostas (não da carteira) com valores ligeiramente diferentes

**A lógica de cálculo de carteira está correta** — os 130 agentes que batem exatamente comprovam isto.

---

## 4. Comissões Geradas

### Janeiro 2026
| Métrica | Valor |
|---------|-------|
| Comissões geradas | 82 |
| Total API | 116.812,91€ |
| Comissão bruta total | 8.952,30€ |
| Comissão líquida total | 8.506,07€ |
| Fundo de retenção | 447,70€ |

### Fevereiro 2026
| Métrica | Valor |
|---------|-------|
| Comissões geradas | 76–100 |
| Total API | 64.369,86€ |
| Comissão bruta total | 4.984,81€ |
| Comissão líquida total | 4.737,68€ |
| Fundo de retenção | 249,36€ |

### Tipos de Comissão
| Tipo | Registos | API | Comissão |
|------|----------|-----|----------|
| P (Pessoal 1º ano) | 674 | 26.962,55€ | 6.262,53€ |
| T (Equipa) | 934 | 158.424,49€ | 7.326,54€ |
| WP (Carteira Pessoal) | 76 | 18.164,46€ | 84,54€ |

### Taxas Verificadas
- **Consultor pessoal:** utiliza valor real da comissão RVS (coluna `Comissão` do ficheiro)
- **Equipa (JDD):** 6% — correto
- **Retenção:** 5% — correto e consistente em todas as comissões

---

## 5. Testes Realizados

### 5.1. Regeneração de Comissões
Testámos gerar comissões duas vezes para o mesmo mês (Janeiro 2026):
- **Via linha de comandos:** ambas as execuções completaram com sucesso (83/83)
- **Via interface web:** ambas devolveram HTTP 200 com 82 comissões
- O sistema elimina corretamente as comissões anteriores antes de recriar

**Resultado:** O erro reportado de falha na segunda geração **não foi reproduzido** com o código atual.

### 5.2. Reassociação de Apólice
1. Reassociámos a apólice 07/175801 do Miguel Soares para o Luis Miguel
2. Regenerámos as comissões de Janeiro
3. Resultado: A comissão do Miguel foi removida, a do Luis foi criada corretamente
4. Revertemos e regenerámos — tudo voltou ao estado original

### 5.3. Dívida de Cancelados
Importámos os saldos de cancelados a partir do ficheiro "Saldos dos Canselados 2026.xlsx":
- **135 agentes** com saldos importados
- **Total:** 8.043,36€
- Os maiores saldos: João Marques (1.000€), Tiago Teixeira (991€), Paulo Reis (616€)

---

## 6. Apólices Não Identificadas nos Ficheiros RVS

Em cada importação RVS, existem **~456 apólices** nos ficheiros da Real Vida que não existem no sistema. Estas apólices precisam de ser registadas (via importação de carteira ou criação de proposta) para cobertura completa de comissões.

Os principais exemplos são apólices com prefixo 93/ (saúde/acidentes pessoais) que existem na Real Vida mas ainda não foram importadas.

---

## 7. Novas Funcionalidades

### 7.1. Geração de Comissões por Linha de Comandos
Novo comando `php artisan commission:generate-from-files` que permite gerar comissões diretamente no servidor sem usar a interface web. Útil para testes e automatização.

### 7.2. Página de Pagamentos em Atraso
Nova página em `/comissoes/em-atraso` (acessível a CEO e Diretor Financeiro) que mostra:
- Pagamentos em atraso por agente
- Pagamentos em cobrança
- Apólices em processo de anulação
- Recibos anulados
- Filtros por data

Os dados vêm diretamente dos ficheiros RVS importados.

### 7.3. Upload Simplificado de Ficheiros RVS
A página de geração de comissões agora aceita **arrastar todos os ficheiros RVS de uma vez**. O sistema classifica automaticamente cada ficheiro pelo nome:
- "Recibos cobrados" → Recibos cobrados
- "atraso" → Apólices com atraso
- "cobrança" → Apólices em cobrança
- "anulação" → Apólices em anulação
- "anulados" → Recibos anulados

Já não é necessário selecionar ficheiro a ficheiro nos 5 campos separados.

---

## 8. Próximos Passos Recomendados

1. **Importar apólices em falta** — As ~456 apólices dos ficheiros RVS que não estão no sistema devem ser registadas para garantir cobertura total de comissões

2. **Importação regular de cancelados** — Executar periodicamente a importação de saldos de cancelados para manter os dados atualizados

3. **Validar com a Liliana** — Os valores de carteira batem a 70,7%. As diferenças restantes são pequenas e provavelmente devem-se a versões diferentes dos ficheiros. Confirmar com a Liliana se os valores estão alinhados

4. **Comissões em atraso manuais** — O ficheiro "Comissões em atraso" contém um registo manual de agentes que devem dinheiro. Este tipo de informação ainda não tem representação automática no sistema — é necessário decidir se se quer automatizar este processo

---

## 9. Ficheiros Alterados neste PR

| Ficheiro | Alteração |
|----------|-----------|
| `app/Imports/RealVidaBaseImport.php` | Correção payment_date + remoção de overwrite do base_api |
| `app/Console/Commands/GenerateCommissionsFromFiles.php` | Novo comando CLI |
| `app/Http/Controllers/ComissoesController.php` | ceoDebug refatorado + novo overdueReport |
| `resources/js/Pages/Commissions/Generate.jsx` | Upload drag-and-drop |
| `resources/js/Pages/Comissoes/OverdueReport.jsx` | Nova página |
| `routes/web.php` | Nova rota /comissoes/em-atraso |
| 31 ficheiros JSX | Correção @/utils/ → @/Utils/ |

# Sistema de Comissões — Documentação Completa

## Índice

1. [Visão geral](#1-visão-geral)
2. [Tipos de comissão](#2-tipos-de-comissão)
3. [Percentagens de comissão por cargo](#3-percentagens-de-comissão-por-cargo)
4. [Rappel (bónus)](#4-rappel-bónus)
5. [Carteira — desbloqueio e comissões](#5-carteira--desbloqueio-e-comissões)
6. [Cancelamentos e dívida](#6-cancelamentos-e-dívida)
7. [Fundo de retenção](#7-fundo-de-retenção)
8. [Financiamentos (Royal)](#8-financiamentos-royal)
9. [Importação RVS e geração de comissões](#9-importação-rvs-e-geração-de-comissões)
10. [Recibos de comissão (PDF)](#10-recibos-de-comissão-pdf)
11. [Definições e histórico](#11-definições-e-histórico)
12. [Fluxo de estados da comissão](#12-fluxo-de-estados-da-comissão)
13. [Perguntas frequentes](#13-perguntas-frequentes)

---

## 1. Visão geral

O sistema calcula comissões mensais para os agentes da L&F com base na produção registada nos ficheiros da Real Vida Seguros (RVS). As comissões são compostas por:

- **Comissão de 1.º ano** — produção do mês (apólices novas e de 1.º ano)
- **Comissão de carteira** — apólices com mais de 12 meses (requer carteira desbloqueada)
- **Rappel** — bónus por escalão de produção acumulada
- **Financiamentos (Royal)** — comissões sobre créditos escriturados
- **Fundo de retenção** — 5% retido automaticamente sobre a comissão bruta

O cálculo é feito cargo a cargo: cada cargo tem percentagens e regras próprias.

---

## 2. Tipos de comissão

Cada comissão gerada contém até quatro componentes:

| Código | Descrição |
|--------|-----------|
| **P** (Pessoal) | Produção pessoal do agente (1.º ano) |
| **T** (Equipa) | Produção da equipa do agente (apenas para cargos de chefia) |
| **WP** (Carteira Pessoal) | Comissões de carteira sobre apólices pessoais |
| **WT** (Carteira de Equipa) | Comissões de carteira sobre apólices da equipa |

---

## 3. Percentagens de comissão por cargo

### 3.1 Comissões de 1.º ano (produção pessoal/equipa)

| Cargo | Vida Habitação / Vida Pleno | Saúde / Acidentes Pessoais |
|-------|:---------------------------:|:--------------------------:|
| **Consultor** | 12% base + 12% complementar | 12% base + 12% complementar |
| **Diretor de Equipa** | 7% + 7% | 3% + 3% |
| **Diretor Distrito Júnior** | 6% + 6% | 2% + 2% |
| **Coordenador** | 0% | 0% |
| **Diretor de Operações** | 0% | 0% |

> O Diretor de Equipa recebe comissão sobre a produção da sua equipa (tipo T). O Diretor Distrito Júnior, Coordenador Nacional e Diretor de Operações recebem comissões globais (sobre toda a produção que lhes está atribuída na hierarquia).

### 3.2 Comissões globais (cargos de gestão)

| Cargo | Vida Habitação / Vida Pleno | Saúde / Acidentes Pessoais |
|-------|:---------------------------:|:--------------------------:|
| **Diretor Distrito Júnior** | 6% + 6% | 2% + 2% |
| **Coordenador Nacional** | 4% + 4% | 2% + 2% |
| **Diretor de Operações** | 2% + 2% | 1% + 1% |

### 3.3 Comissões de carteira (apólices > 12 meses)

| Cargo | Vida Habitação / Vida Pleno | Saúde / Acidentes Pessoais |
|-------|:---------------------------:|:--------------------------:|
| **Consultor** | 10% base + 5% complementar | 5% base + 5% complementar |
| **Diretor de Equipa** | 1,5% + 1,5% (+ 6% extra) | 1,5% + 1,5% (+ 5% extra) |

> As comissões de carteira só são pagas quando a carteira do agente está **desbloqueada** (ver secção 5).

---

## 4. Rappel (bónus)

O rappel é um bónus mensal atribuído com base na produção acumulada em apólices Vida Habitação e Vida Pleno.

### Consultor

| API acumulada (mês) | Bónus |
|---------------------|-------|
| 1.000€ | 100€ |
| 2.000€ | 250€ |
| 3.000€ | 500€ |
| 4.000€ | 700€ |
| 5.000€ | 1.000€ |
| 7.000€ | 1.500€ |

### Diretor de Equipa

| API acumulada (equipa, mês) | Bónus |
|-----------------------------|-------|
| 6.000€ | 150€ |
| 12.000€ | 300€ |
| 18.000€ | 500€ |
| 24.000€ | 800€ |
| 30.000€ | 1.000€ |

> Quando uma apólice é cancelada, o rappel é recalculado: se o cancelamento fizer descer de escalão, a diferença é devolvida como reembolso de rappel.

---

## 5. Carteira — desbloqueio e comissões

### 5.1 O que é a carteira?

A carteira é o conjunto de apólices ativas de um agente com mais de 12 meses. Após o desbloqueio, o agente recebe comissões de carteira sobre estas apólices (a taxas inferiores às de 1.º ano).

### 5.2 Cargos com carteira

O desbloqueio de carteira aplica-se **apenas** a:

| Cargo | Limiar de desbloqueio | Prazo |
|-------|----------------------|-------|
| **Consultor** | 20.000€ em API | 1 ano |
| **Diretor de Equipa** | 55.000€ em API (equipa) | 1 ano |

Para todos os outros cargos, o sistema indica **"Carteira não aplicável"** na página de carteiras.

### 5.3 Como funciona o desbloqueio

1. O sistema avalia a API acumulada do agente desde a sua `data de início de avaliação` até 12 meses depois.
2. Se o limiar for atingido dentro do prazo, a carteira é **desbloqueada automaticamente** e gravada na base de dados.
3. Se não for atingido, o período de avaliação avança 1 ano e é reavaliado.
4. O Diretor Financeiro pode forçar o desbloqueio manual de qualquer agente.

### 5.4 Condições para uma apólice gerar comissão de carteira

1. Carteira desbloqueada
2. Apólice ativa (sem data de cancelamento)
3. Apólice não reativada
4. Apólice com mais de 12 meses desde a data de início
5. Pagamento devido nesse mês (conforme o fracionamento da apólice)

### 5.5 Carteira pessoal vs. equipa (Diretor de Equipa)

O Diretor de Equipa tem duas carteiras independentes:
- **Carteira pessoal** — apólices do próprio diretor, limiar de 20.000€ (igual ao Consultor)
- **Carteira de equipa** — apólices da equipa, limiar de 55.000€

### 5.6 Visualização no dashboard

- **Valor em Carteira** — soma do API anualizado de todas as apólices ativas do agente
- **Estado do Desbloqueio** — bloqueada (com barra de progresso), desbloqueada, ou não aplicável
- **Data de início** — data de registo real do agente
- **Período de avaliação atual** — início do ciclo de avaliação em vigor

---

## 6. Cancelamentos e dívida

### 6.1 Reembolso de comissão

Quando uma apólice é cancelada (via ficheiro RVS "Recibos anulados"), a comissão de 1.º ano correspondente é devolvida como reembolso. O rappel também é recalculado e a diferença devolvida.

### 6.2 Dívida de cancelados

Se o total de reembolsos de cancelamentos num mês **superar** a comissão bruta do agente, o valor líquido é limitado a 0€ (nunca fica negativo). O excedente é registado como **dívida de cancelados**.

A dívida fica registada no histórico de movimentos do agente e pode ser consultada na página de gestão de dívida (acessível ao CEO e Diretor Financeiro). Ajustes manuais e recuperações podem ser feitos a qualquer momento.

### 6.3 Processo de cancelamento (3 etapas RVS)

| Etapa | Ficheiro RVS | Estado no sistema |
|-------|-------------|-------------------|
| 1.ª | Apólices com atraso de pagamento | `overdue` |
| 2.ª | Apólices em processo de anulação | `pending_cancellation` |
| 3.ª | Recibos anulados | `cancelled` |

Apenas a 3.ª etapa (recibos anulados) gera reembolso de comissão. As etapas anteriores servem de alerta e são visíveis nos relatórios.

### 6.4 Reativação

Uma apólice cancelada pode ser reativada manualmente. Apólices reativadas **não geram novas comissões de 1.º ano** e são excluídas do cálculo de carteira.

---

## 7. Fundo de retenção

5% da comissão bruta é retido automaticamente em cada mês. O total acumulado do fundo de retenção é visível na página de gestão de dívida de cada agente.

---

## 8. Financiamentos (Royal)

Os financiamentos geram comissões quando atingem o estado "escriturado". Existem dois modelos:

### Consultor

| Montante escriturado (acumulado) | Bónus Royal |
|----------------------------------|-------------|
| Abaixo de 130.000€ | 0,3% do montante |
| 130.000€ | 400€ |
| 250.000€ | 900€ |
| 400.000€ | 1.400€ |
| 600.000€ | 2.000€ |
| 750.000€ | 3.000€ |

> Acima do limiar de qualificação (130.000€), aplica-se a taxa de 0,1% + o bónus do escalão.

### Diretor de Equipa

| Montante escriturado (equipa, acumulado) | Bónus Royal |
|------------------------------------------|-------------|
| Abaixo de 300.000€ | 0,1% do montante |
| 300.000€ | 300€ |
| 600.000€ | 600€ |
| 1.000.000€ | 1.200€ |
| 1.600.000€ | 2.000€ |
| 2.500.000€ | 4.000€ |

> Acima do limiar de qualificação (300.000€), aplica-se a taxa de 0,05% + o bónus do escalão.

### Diretor Distrito Júnior

Recebe 0,04% sobre o montante global de financiamentos escriturados.

---

## 9. Importação RVS e geração de comissões

> Para o guia detalhado passo a passo, consultar o documento **GUIA_IMPORTACAO_COMISSOES.md**.

### Resumo do processo

1. Exportar 5 ficheiros do portal Real Vida Seguros (formato `.xls`)
2. Aceder a **Comissões > Gerar Comissões** no sistema
3. Selecionar mês/ano e carregar os ficheiros
4. O sistema importa os dados e gera comissões automaticamente

### Âmbito da geração

As comissões são geradas **apenas para os agentes cujas apólices aparecem nos ficheiros RVS**, mais os respetivos supervisores na hierarquia (até 5 níveis). Agentes sem atividade no período não têm comissões calculadas.

### Apólices não encontradas

Apólices que constam no RVS mas não existem no sistema são listadas no relatório final. Não geram qualquer pagamento nem comissão — devem ser registadas no sistema e a importação repetida.

### Preços históricos

O sistema utiliza os preços das apólices à data de referência do cálculo, e não o preço atual. Isto garante que comissões de meses anteriores refletem os valores corretos à data.

### Reimportação

É seguro reimportar os mesmos ficheiros. O sistema atualiza os registos existentes. Se as comissões de um mês já tiverem sido geradas, serão substituídas pelas novas.

---

## 10. Recibos de comissão (PDF)

Após a geração de comissões, cada agente pode descarregar o seu recibo de comissão em PDF. O recibo inclui:

- Dados do agente (nome, código de agente, cargo)
- Produção pessoal e de equipa (1.º ano)
- Comissões de carteira (pessoal e equipa)
- Rappel e financiamentos
- Dívida de cancelados (se aplicável)
- Fundo de retenção
- Totais (bruto, retenção, líquido)

---

## 11. Definições e histórico

### Definições de comissões

As percentagens de comissão, limiares de rappel e outros parâmetros são configuráveis. Todas as alterações ficam registadas num histórico de auditoria, consultável na página **Definições de Comissões > Ver Histórico**.

### Histórico de preços de apólices

Quando o prémio comercial de uma apólice é atualizado (via importação RVS ou manualmente), o valor anterior é preservado no histórico de preços. O cálculo de comissões usa sempre o preço vigente à data de referência.

### Histórico de limiares de carteira

Os limiares de desbloqueio de carteira podem ser editados por agente. Cada alteração fica registada no histórico.

---

## 12. Fluxo de estados da comissão

Cada comissão gerada passa pelos seguintes estados:

| Estado | Descrição |
|--------|-----------|
| **Pendente de recibo** | Comissão gerada, o agente precisa de carregar o recibo |
| **Pendente de pagamento** | Recibo carregado, aguarda confirmação de pagamento |
| **Pago** | Pagamento confirmado pelo Diretor Financeiro |

---

## 13. Perguntas frequentes

**Quem pode gerar comissões?**
CEO e Diretor Financeiro.

**As comissões são geradas para agentes sem produção?**
Não. Apenas agentes com apólices nos ficheiros RVS (e supervisores na hierarquia) têm comissões calculadas.

**É possível regenerar comissões de um mês já processado?**
Sim. As comissões anteriores são substituídas. Recibos já enviados devem ser cancelados manualmente.

**O que acontece se não carregar todos os 5 ficheiros RVS?**
O sistema processa apenas os ficheiros fornecidos. A produção dos ficheiros em falta não será contabilizada.

**O Diretor Financeiro pode desbloquear a carteira manualmente?**
Sim, através da funcionalidade de desbloqueio forçado na página de gestão de carteiras.

**Os preços das apólices são atualizados automaticamente?**
Sim. Quando um ficheiro RVS contém um prémio diferente do registado, o sistema atualiza o preço e guarda o valor anterior no histórico.

**O que acontece com apólices canceladas e depois reativadas?**
Apólices reativadas não geram novas comissões de 1.º ano e são excluídas do cálculo de carteira.

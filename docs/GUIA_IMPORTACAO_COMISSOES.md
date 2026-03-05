# Guia de Importação e Geração de Comissões

## Visão Geral

O processo de geração de comissões divide-se em dois passos:

1. **Importação dos ficheiros RVS** — os ficheiros exportados do portal Real Vida Seguros são carregados para o sistema, registando os pagamentos recebidos, pendentes e anulados de cada apólice.
2. **Geração de comissões** — com base nos dados importados, o sistema calcula e guarda automaticamente as comissões de todos os agentes com atividade nesse mês.

> **Importante:** As comissões **só são geradas para os agentes cujas apólices aparecem nos ficheiros RVS** desse mês. Agentes sem atividade no período não terão comissões calculadas.

---

## Pré-requisitos

- Sessão iniciada como **CEO** ou **Director Financeiro**
- Todos os agentes e apólices já registados no sistema
- Os 5 ficheiros exportados do portal Real Vida Seguros para o mês pretendido

---

## Passo 1 — Exportar ficheiros do portal RVS

No portal Real Vida Seguros, exportar os seguintes relatórios (formato `.xls`):

| Ficheiro | Descrição |
|----------|-----------|
| `Recibos cobrados.xls` | Recibos pagos no período |
| `Apólices com atraso de pagamento.xls` | Recibos em atraso |
| `Apólices com recibos em cobrança.xls` | Recibos em cobrança activa |
| `Apólices em processo de anulação.xls` | Apólices em processo de anulação |
| `Recibos anulados.xls` | Recibos cancelados (geram reembolso de comissão) |

> Todos os ficheiros são opcionais — é possível importar apenas os que estiverem disponíveis. O cálculo de comissões reflectirá apenas os dados importados.

---

## Passo 2 — Importar os ficheiros no sistema

1. Aceder a **Comissões > Gerar Comissões** (`/comissoes/gerar`)
2. Seleccionar o **Mês** e **Ano** do relatório
3. Carregar cada ficheiro no campo correspondente
4. Clicar em **Gerar Comissões**

O sistema processará os ficheiros na seguinte ordem:
1. Faz a correspondência de cada registo com as apólices existentes no sistema
2. Cria ou actualiza os registos de pagamento de cada apólice
3. Gera as comissões apenas para os agentes com atividade no período

---

## O que acontece durante a importação

### Correspondência de apólices
O sistema tenta encontrar cada apólice do ficheiro RVS pelo número da apólice. Se não encontrar correspondência, regista a apólice como **não encontrada** (ver relatório no final).

O sistema tenta também variantes com zeros à esquerda (ex: `7/12345` → `07/12345`).

### Actualização de preços
Se o prémio comercial de uma apólice diferir do valor registado no sistema, o histórico de preços é actualizado automaticamente.

### Data de cancelamento
Para apólices no ficheiro de recibos anulados, a data de cancelamento é registada automaticamente na apólice (se ainda não tiver sido definida).

---

## Geração de comissões

Após a importação, o sistema gera comissões para:

- **Agentes com apólices nos ficheiros RVS** — consultores, directores de equipa e outros agentes cuja produção aparece nos relatórios
- **Supervisores da hierarquia** — directores e coordenadores que ganham comissões pela produção das suas equipas são incluídos automaticamente, mesmo que não tenham produção pessoal nesse mês

### Dívida de cancelamentos

Quando o total de reembolsos de comissão de cancelamentos supera a comissão bruta de um agente, o valor negativo é registado como **dívida de cancelados** (não é permitido um valor líquido negativo). Este saldo fica registado no histórico de movimentos do agente e poderá ser abatido manualmente em meses futuros.

### Desbloqueio de carteira

O desbloqueio de carteira aplica-se apenas aos seguintes cargos:

- **Consultor** — necessita de acumular 20.000€ em API no prazo de 1 ano
- **Diretor de Equipa** — a equipa necessita de acumular 55.000€ em API no prazo de 1 ano

Para todos os outros cargos (Diretor de Distrito Júnior, Coordenador, etc.), a carteira **não é aplicável** — o sistema indicará "Carteira não aplicável" na página de carteiras.

### Fundo de retenção

5% da comissão bruta é retido automaticamente. O total acumulado é visível na página de gestão de dívida de cada agente.

---

## Resultado e relatório

Após a geração, o sistema apresenta:

- Número de comissões geradas
- Estatísticas de importação por ficheiro (apólices encontradas, pagamentos criados/actualizados, apólices não encontradas)
- Lista de **apólices não encontradas** — apólices que constam no RVS mas não existem no sistema

### Apólices não encontradas

As apólices não encontradas **não geram qualquer registo de pagamento nem comissão** — são ignoradas para efeitos de cálculo. Se uma apólice do RVS não existir no sistema, o agente correspondente não terá essa produção contabilizada nas suas comissões desse mês.

Se existirem apólices não encontradas, é necessário verificar se as apólices foram registadas no sistema com o número correcto. As apólices podem ser criadas/actualizadas na secção de gestão de apólices antes de repetir a importação.

---

## Erros e conflitos

### Conflitos de dados
Se o mesmo recibo for importado de dois ficheiros com valores diferentes (ex: estado de pagamento diferente), o sistema detecta o conflito e **não avança** para a geração de comissões até os conflitos serem resolvidos.

### Reimportação
É seguro reimportar os mesmos ficheiros. O sistema actualiza os registos existentes em vez de criar duplicados. Se as comissões de um mês já tiverem sido geradas, serão **substituídas** pelas novas (os recibos de comissão já enviados devem ser cancelados manualmente).

---

## Perguntas frequentes

**Posso importar ficheiros de meses anteriores?**
Sim. Seleccione o mês e ano correcto antes de carregar os ficheiros. O sistema filtra os registos pela data do período de cobrança de cada recibo.

**O que acontece se não carregar todos os ficheiros?**
O sistema processa apenas os ficheiros fornecidos. Os recibos dos ficheiros em falta não serão registados e não influenciarão as comissões desse mês.

**As comissões são geradas para agentes sem produção?**
Não. Apenas os agentes com apólices nos ficheiros RVS (e os seus supervisores na hierarquia) têm comissões calculadas.

**Posso regenerar as comissões de um mês já processado?**
Sim. Ao gerar comissões para um mês já existente, as comissões anteriores são apagadas e recalculadas. As entradas de dívida de cancelados associadas às comissões antigas são também removidas e recriadas correctamente.

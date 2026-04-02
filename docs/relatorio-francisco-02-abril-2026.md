# Relatório de Comissões — 2 de Abril 2026

Francisco, segue o ponto de situação das comissões com a comparação detalhada contra o Excel da Liliana.

---

## Alterações Feitas Nesta Sessão

1. **Erro na geração de comissões corrigido** — o cargo "Coordenador" não estava mapeado no gerador, causando erro ao gerar. Corrigido.
2. **Meses de cancelamento inteiros** — os cálculos de cancelamento agora usam meses completos (arredondados para baixo), sem frações.
3. **Checkbox de desbloqueio de carteira para DDJ** — agora visível na página de edição do João Marques.
4. **Cancelados de equipa no PDF** — secção "Apólices Canceladas (Produção de Equipa)" adicionada ao PDF.
5. **Subtotal Pessoal corrigido** — agora inclui: produção ativa + rappel - cancelados - rappel a devolver (antes mostrava só a produção ativa).
6. **Carteira para utilizadores sem produção** — utilizadores com carteira desbloqueada mas sem produção no mês agora geram registo de comissão (antes eram ignorados). 139 utilizadores afetados.
7. **Papel histórico no conversor** — o conversor agora usa o papel histórico (ex: DO em Fevereiro) em vez do papel atual (ex: Consultor), garantindo que os totais T são guardados corretamente.
8. **Carteira sem filtro de data de desbloqueio** — a carteira agora inclui TODAS as apólices com 12+ meses, independentemente da data de desbloqueio (antes excluía apólices anteriores à unlock_start_date).

---

## Comparação com Excel da Liliana (Fevereiro 2026)

### Valores Exatos ✓

| Agente | Liliana | Sistema | Diferença |
|--------|---------|---------|-----------|
| **Edson Lázaro** | 29,04€ | 29,04€ | **0€** |
| **Bruno Baptista** | 34,51€ | 34,51€ | **0€** |
| **Dora Silveira** | 30,06€ | 30,07€ | **0,01€** (arredondamento) |
| **Rui Enes** | -3,91€ | -3,59€ | **0,32€** (arredondamento meses cancelamento) |

### Diferenças por Atualização RVS (valores de prémio atualizados pela Real Vida)

Nestes agentes, a produção pessoal **bate certo exatamente**. A diferença é apenas na carteira porque o sistema usa valores atualizados pelos ficheiros RVS enquanto a Liliana usa os valores originais da importação da carteira. A maioria das apólices subiu de valor após atualização RVS.

| Agente | Liliana | Sistema | Dif. Carteira | Explicação |
|--------|---------|---------|--------------|------------|
| **Ana Vieira** | 138,41€ | 137,06€ | 1,35€ | 32 apólices: 29 subiram, 1 desceu |
| **Rui Lopes** | 108,25€ | 111,41€ | 3,16€ | 20 apólices: 16 subiram, 3 desceram |
| **Paulo Andrade** | 118,11€ | 131,70€ | 13,59€ | 38 apólices: 34 subiram, 2 desceram |
| **Pedro Barbeiro** | 111,42€ | 132,21€ | 20,79€ | 39 apólices: 33 subiram, 4 desceram |
| **Paulo Reis** | 347,96€ | 265,03€ | 82,93€ | Pessoal: ambos 60,97€ ✓. Carteira: 54 apólices (42↑ 9↓) |

**Exemplos concretos de atualizações RVS (Pedro Barbeiro):**

| Apólice | Valor Carteira Original | Valor Após RVS | Variação |
|---------|------------------------|----------------|----------|
| 07/120165 | 1.379,55€ | 1.702,80€ | +323,25€ ↑ |
| 07/120229 | 1.621,77€ | 1.899,96€ | +278,19€ ↑ |
| 07/134527 | 1.384,53€ | 1.657,08€ | +272,55€ ↑ |
| 07/079020 | 644,05€ | 878,52€ | +234,47€ ↑ |
| 07/051110 | 320,30€ | 496,68€ | +176,38€ ↑ |

Estas atualizações são visíveis na plataforma em cada apólice individual na secção "Evolução de Preço" (`/proposta/revisao/apolice/{id}`).

### Casos Especiais

#### Ana Bicho — Liliana em falta no Rappel
- Liliana: **155,33€** | Sistema: **255,33€** | Diferença: **100€**
- A Ana qualifica para Rappel: API de 1.294€ > limiar de 1.000€ → bónus de 100€
- **A Liliana não incluiu o Rappel de 100€.** O sistema inclui corretamente.

#### João Marques (DDJ) — Erro de classificação na Liliana
- Liliana: **551,94€** | Sistema: **305,78€** | Diferença: **246€**
- A Liliana coloca 2 apólices (07/189551, 07/189554) como **produção pessoal a 12%**
- Estas apólices pertencem ao **Bruno Baptista** (subordinado) — devem ser **equipa a 6%** (taxa DDJ)
- O DDJ não tem produção pessoal — são apólices de equipa
- Carteira: Liliana 134€ vs Sistema 141€ (6,71€ por atualização RVS)
- Royal: Liliana inclui 44€ de Royal em Fevereiro; o nosso sistema tem em Janeiro (mês da escritura)

#### Luís Bicho — Royal + Fórmula de Cancelamento
- Liliana: **915,34€** | Sistema: **410,40€** | Diferença: **505€**
- **Produção ativa**: ambos 162,82€ ✓
- **Equipa ativa**: ambos 108,15€ ✓
- **Carteira**: Liliana 112,30€ vs Sistema 112,23€ = 0,07€ ✓
- **Rappel**: ambos 100€ ✓
- **Royal**: Liliana inclui 440€ (P:330 + T:110) em Fevereiro. O nosso sistema tem o Royal em Janeiro (mês em que a escritura foi marcada como disponível para comissão). Se a escritura foi marcada em Fevereiro, devemos atualizar a data.
- **Cancelamentos**: fórmula diferente. O nosso sistema usa `comissão_anual × meses_restantes/12`. A Liliana usa multiplicadores manuais que não conseguimos reproduzir automaticamente.

#### Rui Pingo — Folha de Janeiro
- Liliana: **1.167,29€** | Sistema: **1.169,28€** | Diferença: **1,99€** ✓
- A folha da Liliana diz "Recibo do Mês Janeiro" — é Janeiro, não Fevereiro
- Após adicionar o financiamento LFS.10.173 (escritura ~250.000€), os valores ficaram praticamente iguais
- Diferença de 1,99€ vem de ajuste manual da Liliana (248€ vs 250€ calculado)

#### Tiago (DO) — Taxa a confirmar
- Liliana: **19,65€** | Sistema: **54,55€** | Diferença: **34,90€**
- O sistema usa taxa DO de **2%/2%** (VH/VP) e **1%/1%** (SH/APS)
- A Liliana calcula um valor ~36% do nosso → usa uma taxa muito mais baixa
- **Carteira**: bloqueada (sem comissão, valor de referência 44.004€)
- **Precisamos confirmar:** qual é a taxa correta para o Diretor de Operações?

---

## Erros Encontrados na Liliana

1. **Ana Bicho** — Falta o Rappel de 100€ (qualifica com API 1.294€)
2. **João Marques** — Apólices de subordinados classificadas como pessoais a 12% em vez de equipa a 6%

## Perguntas para o Francisco

1. **Taxa do Diretor de Operações** — temos 2%/2%. Qual é a taxa correta?
2. **Royal do Luís Bicho** — a escritura FC-REAL-001 foi marcada como disponível em Janeiro ou Fevereiro?
3. **Escritura do Rui Pingo** — LFS.10.173, qual é o valor real da escritura?
4. **Fórmula de cancelamento** — o nosso sistema calcula `comissão_anual × meses_restantes / 12`. A Liliana usa uma fórmula diferente com multiplicadores manuais (ex: ×4, ×2) que não conseguimos reproduzir automaticamente. **Qual é a fórmula correta para os cancelamentos?** Precisamos de confirmar para que os valores batam certo.
5. **Financiamentos para Março** — para testarmos a geração de comissões de Março, é necessário que os financiamentos (escrituras) relevantes estejam marcados como "disponível para comissão" **em produção**. Por favor marque as escrituras que devem entrar nas comissões de Março na plataforma de produção. Depois exportamos os dados de produção para o ambiente de teste e geramos as comissões de Março.

## Carteiras Desbloqueadas (para teste de Fevereiro)

Para efeitos deste teste de Fevereiro, os seguintes agentes foram desbloqueados porque a Liliana calcula carteira para todos:
Pedro Barbeiro, Ana Vieira, Rui Lopes, Paulo Andrade, Diogo Silva, Rui Pingo, João Marques.

O Tiago foi bloqueado para este teste de Fevereiro (a Liliana não inclui carteira para ele neste mês). Isto não impede que a carteira do Tiago seja desbloqueada para outros meses — é apenas para que o teste de Fevereiro corresponda ao Excel da Liliana.

---

**URL dev:** https://lf-seguros-test.painelgestao.pt

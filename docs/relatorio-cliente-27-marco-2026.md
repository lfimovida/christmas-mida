# Relatório de Desenvolvimento — 27 de Março 2026

Francisco, segue o resumo do trabalho realizado com base no feedback da reunião de 26 de Março.

---

## 1. Organograma

Nova página que mostra a hierarquia da equipa, construída a partir das relações de supervisão. Cada nível tem cor diferente por cargo. Os nós são colapsáveis com indicador de quantas pessoas estão abaixo.

**URL:** `/organograma`

![Organograma](screenshots/handoff/01-organograma.png)

---

## 2. Vista em Tabela das Apólices

Na página de Produção, no separador "Apólices", há agora um botão para alternar entre vista de grelha (ícones) e vista de tabela. A tabela mostra: número, tipo de seguro, data de início, estado, API base/complementar/total, e consultor.

**URL:** `/proposta/revisao` → Apólices → ícone de lista

![Vista Tabela](screenshots/handoff/02-policy-table-view.png)

---

## 3. Evolução de Preço das Apólices

Na página de detalhe de cada apólice, é agora visível o histórico de alterações de preço. Mostra a data efetiva, API base, API complementar, total, e a fonte da alteração (importação de carteira, importação RVS, manual).

**URL:** `/proposta/revisao/apolice/{id}`

![Evolução de Preço](screenshots/handoff/03-policy-price-history.png)

---

## 4. Correção das Taxas no PDF (Produção Pessoal vs Equipa)

**Problema anterior:** O Luís Bicho (Diretor de Equipa) mostrava as mesmas apólices em Produção Pessoal e Produção de Equipa, ambas a 7%.

**Correção:**
- **Produção Pessoal:** Usa taxas de Consultor (12%/12%) — comissão pessoal do DE
- **Produção de Equipa:** Usa taxas de Equipa (7%/7%) — apenas apólices dos subordinados
- As apólices do próprio DE já não aparecem duplicadas na secção de Equipa

![PDF com notas detalhadas](screenshots/handoff/06-pdf-detailed-notes.png)

---

## 5. Notas Explicativas no PDF

### Cancelamentos
Cada apólice cancelada mostra agora o cálculo detalhado:
> "Comissão anual original: 35,29€ | 10 meses pagos de 12 | Restantes: 2 meses | Devolução: 35,29€ × 2/12 = 5,50€"

### Rappel a Devolver
Explica o recálculo:
> "Recálculo proporcional do rappel dos meses originais das apólices canceladas. O rappel do mês de início de cada apólice foi recalculado sem essa apólice e a diferença é devolvida proporcionalmente aos meses restantes."

### Subtotais corrigidos
A coluna "Valor Cobrado" nos subtotais mostra agora a soma dos valores cobrados (não a comissão duplicada).

---

## 6. Toggle de Taxas Atuais na Geração de Comissões

Na página de geração de comissões, há agora uma opção "Usar taxas atuais (ignorar histórico)". Por defeito está desativada — as comissões usam as taxas que estavam em vigor no mês selecionado. Quando ativada, usa as taxas atuais da base de dados.

**Exemplo:** A taxa de carteira Vida Pleno foi alterada de 10% para 5% em 19 de Fevereiro de 2026. Para comissões de Janeiro, o sistema usa 10% (taxa da altura). Com o toggle ativado, usaria 5%.

**URL:** `/comissoes/gerar`

![Toggle Taxas](screenshots/handoff/04-rate-override-toggle.png)

---

## 7. Histórico de Supervisão

Na página de edição de cada membro da equipa, é agora visível o histórico de supervisão — quem supervisionou quem, quando, e se é a supervisão atual.

**URL:** `/equipa/{id}/editar`

![Histórico Supervisão](screenshots/handoff/05-supervision-history.png)

---

## 8. Apólices em Falta Corrigidas

**Problema anterior:** O Luís Bicho tinha 5 apólices a iniciar em Janeiro 2026, mas o PDF só mostrava 1 (apenas a que tinha recibo pago em Janeiro).

**Correção:** O modelo de comissão é anual antecipado — a comissão é devida na emissão da apólice, independentemente de quando o primeiro recibo é pago. Agora todas as 5 apólices aparecem.

---

## 9. Royal no PDF

O Royal (prémio de qualificação dos financiamentos) era calculado mas não aparecia no PDF. Agora aparece, separado por Financiamentos Pessoais e de Equipa.

---

## 10. Mês no Cabeçalho do PDF

O PDF mostrava o mês em que foi gerado (ex: "Março 2026") em vez do mês da comissão (ex: "Janeiro 2026"). Corrigido.

---

## 11. Histórico de Status das Apólices

Nova tabela `policy_status_histories` que regista quando uma apólice muda de estado (ativa → cancelada → reativada). Permite:
- Calcular comissões de equipa com base na supervisão histórica (quem supervisionava quem naquele mês)
- Recuperar meses de carteira em falta quando uma apólice é reativada após cancelamento

---

## Validação Cruzada

Foram validadas todas as comissões de Janeiro e Fevereiro 2026 (19 no total):
- ✓ Todas as fórmulas de comissão bruta batem certo
- ✓ Todas as apólices pessoais, de equipa e de carteira conferem com a base de dados
- ✓ 1349 recibos pagos do RVS todos associados a apólices (0 sem correspondência)
- ✓ Taxas verificadas: 12% pessoal, 7% equipa, 10/5% carteira VH, 5/5% carteira VP

**Nota:** Encontrada duplicação da apólice 91/078039 (aparece como `91/91/078039` e `91/078039`) — bug de importação com zero-padding.

---

## Teste

**URL dev:** `http://localhost:8000`
**Login CEO:** `francisco.barbosa@lfimovida.pt` / `Kp7#xM2qLf`

Cumprimentos,
André

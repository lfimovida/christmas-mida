# Update de Comissões — 23 a 25 de Março de 2026

---

## Correções Críticas

### 1. Comissões calculadas com taxas da LF (não da Real Vida) — CRÍTICO

**Problema:** Quando existiam dados dos ficheiros RVS, o sistema usava o valor de comissão da Real Vida (`Comissão` no Excel) para calcular a comissão do agente. Mas esse valor é a comissão que a Real Vida paga à LF (~3-40% variável por produto), **não** a comissão que a LF paga ao agente (ex: 12% para Consultor).

**Impacto:** Alguns agentes estavam a ser pagos a mais (40% em vez de 12%), outros a menos (3% em vez de 12%).

**Correção:** O sistema agora usa os dados RVS apenas para saber quais apólices tiveram pagamentos no mês. As taxas de comissão são **sempre** as configuradas no sistema LF por cargo e tipo de seguro:
- Consultor: 12% base + 12% complementar (VH/VP)
- Diretor de Equipa (equipa): 7% base + 7% complementar (VH/VP), 3% (SH/IA)
- Diretor de Distrito Júnior: 6% base
- Etc.

### 2. Valor de carteira por agente incluía apenas apólices pagas — CORRIGIDO

**Problema:** O Luís Bicho aparecia com 16.999€ (31 apólices) em vez de 52.430€ (89 apólices) porque só contava apólices com estado `all_paid`.

**Correção:** A carteira inclui agora todas as apólices ativas não canceladas. O "Valor em Carteira (em dia)" continua separado.

### 3. Rappel usava valor mensal em vez de anualizado — CORRIGIDO

**Problema:** O rappel (bónus) acumulava o prémio mensal (~50€) em vez do API anualizado (~600€) para comparar com os patamares (1.000€, 2.000€, etc.). O rappel quase nunca era atribuído.

**Correção:** O rappel usa agora o valor API anualizado de cada apólice.

### 4. Taxas de comissão mostravam 0% no PDF — CORRIGIDO

**Problema:** Os recibos PDF mostravam "B: 0,00€ (0%)" porque o sistema usava a comissão da Real Vida sem calcular a taxa.

**Correção:** As taxas configuradas da LF são agora mostradas no PDF (ex: 12%, 7%, 3%).

### 5. Classificação de ficheiros drag-and-drop — CORRIGIDO

Melhorada a classificação automática de ficheiros RVS por nome e etiquetas em PT-PT.

### 6. Consultas de carteira alinhadas — CORRIGIDO

As queries de carteira no `StaffController` e `CommissionController` estavam desalinhadas com o `DashboardController`. Todas agora incluem apólices ativas independentemente do estado de pagamento.

### 7. Valor de carteira duplicava o complementar — CORRIGIDO

**Problema:** O `Premio Comercial` dos ficheiros RVS já inclui base + complementar juntos. Quando o sistema anualizava este valor e o guardava como `base_api`, o `complementary_api` da importação de carteira ficava a mais — duplicando a componente complementar.

**Impacto:** O valor total em carteira estava inflacionado em ~176.000€ (ex: 786K em vez de 623K).

**Correção:** Ao atualizar com dados RVS, o valor anualizado é agora dividido proporcionalmente entre base e complementar usando o rácio original da carteira importada. Ex: se a carteira tinha 65% base / 35% comp, o valor RVS é dividido na mesma proporção.

---

## Validação com Base de Dados de Produção

Importámos a base de dados de produção mais recente (com os utilizadores criados pelo Alexandre) e executámos todo o processo:

| Métrica | Valor |
|---------|-------|
| Utilizadores | 392 (inclui criações do Alexandre) |
| Apólices ativas | 1.283 |
| Valor total em carteira | **623.302€** |
| Valor em carteira (em dia) | 316.717€ |
| Referência RVS do cliente (Janeiro) | **627.547€** |
| **Diferença** | **-4.245€ (0,7%)** |
| Comissões Janeiro | 122 (0 erros) |
| Comissões Fevereiro | 141 (0 erros) |
| Apólices não identificadas (Jan) | 72 |
| Descontos de cancelados (Jan) | 89 agentes |
| Descontos de cancelados (Fev) | 16 agentes |

### Verificação de Taxas (validado no ambiente de testes)

| Cargo | Taxa configurada | Taxa verificada |
|-------|-----------------|-----------------|
| Consultor (VH/VP) | 12% base + 12% comp | 12% base + 12% comp ✓ |
| Dir. Equipa — pessoal | 12% base + 12% comp | 12% ✓ |
| Dir. Equipa — equipa (VH/VP) | 7% base + 7% comp | 7% ✓ |
| Dir. Equipa — equipa (SH/IA) | 3% | 3% ✓ |
| Dir. Equipa — carteira | 10% base + 5% comp | 10% + 5% ✓ |

### Verificação de Funcionalidades (validado no ambiente de testes)

| Funcionalidade | Estado |
|----------------|--------|
| Carteira total | 623.302€ ✓ |
| Carteira "em dia" | 316.717€ ✓ |
| Debug comissões (sem timeout) | 227 comissões, carrega instantaneamente ✓ |
| Divisão de apólices no PDF (P/T/WP) | Exclusivo: 63, Ligado: 106, Personal Wallet: 33 ✓ |
| Financiamentos no PDF | FC-2026-001 + FC-2026-002 ✓ |
| Desconto de cancelados | Luís Bicho: 378,60€ descontado ✓ |
| Upload drag-and-drop | ✓ |

### Nota: Algumas apólices com taxa 0%

Algumas apólices do Luís Bicho (tipo Exclusivo) aparecem com taxa 0%. Isto acontece em apólices cujo tipo de seguro não tem taxa configurada no sistema ou cuja data de início é anterior ao registo do agente. A investigar na próxima iteração.

---

## Outras Correções de Código

| # | Correção |
|---|---------|
| 1 | `active_api` da carteira global já não é sobrescrito pelo subconjunto elegível para carteira |
| 2 | Assinatura de método `calculateTotalToReceiveFromWallet()` corrigida |
| 3 | Tipo de entrada de desconto automático: `commission_deduction` (em vez de `manual_recovery`) |
| 4 | Deteção de conflitos na importação RVS: janela de 5 minutos removida — conflitos sempre sinalizados |
| 5 | Valor RVS dividido proporcionalmente entre base e complementar (sem duplicação) |

---

## Dados de Demonstração

| Dado | Descrição |
|------|-----------|
| FC-2026-001 | Financiamento fictício 150.000€ (PDF Luís Bicho Jan 2026) |
| FC-2026-002 | Financiamento fictício 200.000€ (PDF Luís Bicho Jan 2026) |

Todos os restantes dados são reais, calculados com a BD de produção.

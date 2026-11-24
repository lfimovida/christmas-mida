# Página do ticket — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tirar a «Análise complementar MIDA» da página do ticket e dar ao gestor um cartão «Resposta» com «Fechar ticket» / «Atribuir a mim», mantendo a vista simples para quem não gere.

**Architecture:** Só front-end. `resources/js/Pages/Tickets/Show.jsx` continua a decidir a vista por `canManage`. A caixa de estado da automação passa a um componente novo `TicketResponseCard.jsx`; as duas ações chamam a rota existente `admin.tickets.update` (PATCH) com `router.patch`. Sem rotas, migrações nem mudanças de servidor.

**Tech Stack:** React 18 + Inertia (`@inertiajs/react`), Tailwind com tokens 2.0 (DESIGN.md), testes `node --test` com esbuild + `renderToStaticMarkup` (padrão de `tests/js/midaTicketFeedback.test.mjs`).

**Spec:** `docs/superpowers/specs/2026-11-24-tickets-pagina-design.md`

## Global Constraints
- Cores só com tokens 2.0; `node --test tests/js/designTokensGuard.test.mjs` verde (nada de `amber-*`, `blue-*`, `green-*`, `neutral-*` novos).
- Estados possíveis: `aberto`, `em_analise`, `resolvido`, `fechado` (`SupportTicket::STATUSES`). Sem «Arquivar».
- `admin.tickets.update` exige `status`; `assigned_to` só muda se vier no pedido (`SupportTicketController::update`, `$request->has('assigned_to')`).
- Copy (PT-PT, exata): título do cartão «Resposta»; «Respondido pela MIDA»; «Precisa de resposta da equipa»; botões «Fechar ticket» e «Atribuir a mim»; etiqueta na resposta da MIDA «Autor: Resolvido» / «Autor: Não resolvido». Os botões do autor mantêm o texto atual «Resolveu» / «Não resolveu» (testes existentes).
- Quem não gere não vê «Gerir», «Contexto», o cartão «Resposta» nem a etiqueta «Autor: …».

## Review Focus
1. Ticket já fechado (`ticket.is_closed` ou `status === 'fechado'`) — não mostrar «Fechar ticket». (Task 2)
2. Passou a humano e já está atribuído a quem vê — não mostrar «Atribuir a mim». (Task 2)
3. Quem vê não está em `managers` (o servidor recusaria com 422) — não mostrar «Atribuir a mim». (Task 2)
4. Duplo clique em «Fechar ticket» — um só PATCH. (Task 2)
5. Respondido pela MIDA mas o autor ainda não escolheu — cartão diz «O autor ainda não respondeu», «Fechar ticket» continua disponível (o dev pode achar que está bem). (Task 2)

---

### Task 1: Tirar a «Análise complementar MIDA»

**Files:**
- Modify: `resources/js/Pages/Tickets/Show.jsx` (import da linha 5; render da linha ~133; props `midaDraftsEnabled`, `midaSuggestion` deixam de ser lidas)
- Delete: `resources/js/Components/Tickets/MidaTicketSuggestion.jsx`, `tests/js/midaTicketSuggestion.test.mjs` (só `Show.jsx` usa o componente — confirmar com `git grep MidaTicketSuggestion resources/js`)
- Modify: `tests/js/midaTicketFeedback.test.mjs` (remover o stub `@/Components/Tickets/MidaTicketSuggestion`)
- Test: `tests/js/ticketPageViews.test.mjs` (novo)

**Interfaces:**
- Produces: `tests/js/ticketPageViews.test.mjs` com `load()` (mesmo padrão de `midaTicketFeedback.test.mjs`, stubs incluindo `router.patch(url, data, options)` que empurra para `globalThis.__ticketPatches`) e `baseProps` — Tasks 2 e 3 acrescentam testes a este ficheiro.

- [ ] **Step 1: Write the failing test** — `test('no análise complementar for managers nor authors')`: render com `canManage: true, midaDraftsEnabled: true, midaSuggestion: { status: 'suggested', body: 'x' }` e com `canManage: false`; `assert.doesNotMatch(html, /Análise complementar/)` e `doesNotMatch(html, /Preparar sugestão/)` nos dois.
- [ ] **Step 2: Run** `node --test tests/js/ticketPageViews.test.mjs` — Expected: FAIL (o bundle ainda importa o componente real; o teste não o stub-a, por isso o texto aparece).
- [ ] **Step 3: Implement** — remover import, render e as duas props; apagar componente e o seu teste; tirar o stub do teste de feedback.
- [ ] **Step 4: Run** `node --test tests/js/ticketPageViews.test.mjs tests/js/midaTicketFeedback.test.mjs` — Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "LF-tickets: remove the «Análise complementar MIDA» draft panel from the ticket page"`

### Task 2: Cartão «Resposta» com «Fechar ticket» / «Atribuir a mim»

**Files:**
- Create: `resources/js/Components/Tickets/TicketResponseCard.jsx`
- Modify: `resources/js/Pages/Tickets/Show.jsx` (substituir a `<section>` da caixa de estado no `aside`, linhas ~201-210; o `automationLabel` sai)
- Test: `tests/js/ticketPageViews.test.mjs`

**Interfaces:**
- Consumes: `load()`/`baseProps` da Task 1.
- Produces: `export default function TicketResponseCard({ automation, authorFeedback, ticket, userId, managers, onClose, onAssignMe, busy })`
  - `automation`: o prop `midaAutomation` (`{ state: 'queued'|'answered'|'escalated'|'invalidated', explanation, completed_at }`) ou `null` → não renderiza nada.
  - `authorFeedback`: `'resolved' | 'unresolved' | null` — o `feedback` do último comentário `is_mida` com `feedback`; calculado em `Show.jsx`.
  - `onClose()` / `onAssignMe()`: em `Show.jsx`, `router.patch(route('admin.tickets.update', ticket.id), { status: 'fechado' }, { preserveScroll: true, onFinish })` e `router.patch(route('admin.tickets.update', ticket.id), { status: ticket.status, assigned_to: auth.user.id }, …)`, com toast «Ticket atualizado.» (igual ao `submitManage`).
  - `busy`: estado local em `Show.jsx` + `useRef` para coalescer cliques no mesmo tick (padrão de `submitFeedback`).

- [ ] **Step 1: Write the failing tests** (em `ticketPageViews.test.mjs`, todos com `canManage: true`, `auth.user.id = 7`, `managers: [{id:7,name:'Dev'}]`):
  - `answered + resolved`: `midaAutomation {state:'answered'}`, comentário MIDA com `feedback:'resolved'` → html tem «Resposta», «Respondido pela MIDA», «Autor: Resolvido» no cartão, botão «Fechar ticket»; não tem «Atribuir a mim».
  - `answered sem feedback` → «O autor ainda não respondeu» + «Fechar ticket».
  - `answered mas fechado` (`ticket.status:'fechado', is_closed:true`) → sem «Fechar ticket».
  - `escalated, por atribuir` → «Precisa de resposta da equipa», a `explanation`, botão «Atribuir a mim», sem «Fechar ticket».
  - `escalated já atribuído a 7` → sem «Atribuir a mim»; `managers: []` → sem «Atribuir a mim».
  - `queued` → texto «A MIDA está a analisar», sem botões.
  - cliques: clicar «Fechar ticket» duas vezes no mesmo tick (via `reactHarness` `act`) → `__ticketPatches.length === 1`, `data` = `{status:'fechado'}`, url contém `admin.tickets.update`; «Atribuir a mim» → `data` = `{status:'aberto', assigned_to:7}`.
  - não-gestor (`canManage:false`) com `midaAutomation` → sem «Resposta», sem «Gerir», sem «Contexto».
- [ ] **Step 2: Run** `node --test tests/js/ticketPageViews.test.mjs` — Expected: FAIL (cartão não existe).
- [ ] **Step 3: Implement `TicketResponseCard`** — `<section aria-label="Resposta">`; `answered` → `bg-surface-positive-subtle`, título `text-fg-positive`; `escalated` → `bg-surface-caution-subtle`, título `text-fg-caution`; `queued`/`invalidated` → `bg-white` com o texto atual. Botões com `PrimaryButton` (já é o dourado `action-primary`). Mostrar «Fechar ticket» só se `!ticket.is_closed && ticket.status !== 'fechado'`; «Atribuir a mim» só se `state==='escalated' && ticket.assigned_to !== userId && managers.some(m => m.id === userId)`.
- [ ] **Step 4: Run** `node --test tests/js/ticketPageViews.test.mjs tests/js/midaTicketFeedback.test.mjs tests/js/designTokensGuard.test.mjs` — Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "LF-tickets: «Resposta» card for managers with Fechar ticket / Atribuir a mim"`

### Task 3: «Autor: …» na resposta da MIDA e cores LF na conversa

**Files:**
- Modify: `resources/js/Pages/Tickets/Show.jsx` (lista de comentários, linhas ~140-170)
- Test: `tests/js/ticketPageViews.test.mjs`

**Interfaces:**
- Consumes: `load()`/`baseProps` da Task 1.

- [ ] **Step 1: Write the failing tests** — gestor com comentário MIDA `feedback:'unresolved'` → html contém «Autor: Não resolvido» dentro do comentário; não-gestor com o mesmo comentário → não contém «Autor:» (mantém o texto existente «equipa de suporte vai continuar»); o comentário MIDA tem a classe `bg-surface-accent-subtle` e a etiqueta MIDA deixa de usar `bg-blue-100`/`text-blue-800`.
- [ ] **Step 2: Run** `node --test tests/js/ticketPageViews.test.mjs` — Expected: FAIL.
- [ ] **Step 3: Implement** — para `canManage && c.is_mida && c.feedback`, um `<span>` «Autor: Resolvido»/«Autor: Não resolvido» com `text-fg-positive`/`text-fg-caution`; fundo do comentário MIDA `bg-surface-accent-subtle border-line-subtle`; etiqueta MIDA `bg-surface-accent-muted text-fg-accent`.
- [ ] **Step 4: Run** `node --test tests/js/ticketPageViews.test.mjs tests/js/midaTicketFeedback.test.mjs tests/js/designTokensGuard.test.mjs` — Expected: PASS; depois `npm run build` sem erros.
- [ ] **Step 5: Commit** `git commit -m "LF-tickets: author's verdict on the MIDA reply for managers; LF tokens on the conversation"`

### Fecho
- [ ] Ver no browser (DEV ou fran-int depois do deploy): TK-143 (respondido) e TK-144 (passou a humano) como gestor; um ticket do designer+Consultant como não-gestor.
- [ ] Nota de deploy no PR: desligar `MIDA_TICKET_DRAFTS_ENABLED` no DEV (o painel já não aparece; a flag só controla o servidor).

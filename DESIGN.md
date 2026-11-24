# DESIGN.md — regras de design da plataforma (lf-seguros-web)

Regras que o código segue hoje e para onde vai a **Plataforma 2.0** (Figma «Plataforma 2.0», ficheiro L&FMOVIDA, Design System · Fundamentos, node `703-845`). Nasceu da auditoria LF-100369 (DESIGN-proposta) e do card LF-100710 (épico LF-1680).

**Como verificar (um comando):**

```sh
node tests/js/designTokensGuard.test.mjs
```

Corre também em cada PR para `main` (`azure-pipelines-pr.yml`), sem base de dados e sem segredos.

## 1. Cor

Os valores vivem num só ficheiro, `design-tokens.js`, lido pelo `tailwind.config.js` e pela guarda. Nunca `[#hex]` numa classe: se falta uma cor, falta um token.

### 1.1 Tokens 2.0 (usar em código novo)

O Figma proíbe usar primitivos (âmbar 500, vermelho 700…) direto nos componentes: um componente pede sempre um token semântico. Os nomes do Figma (`bg/page`, `text/primary`…) colidem com nomes antigos (`text-primary` é usado em 1175 sítios), por isso cada grupo tem um prefixo no Tailwind:

| Figma | Grupo no Tailwind | Exemplo |
|---|---|---|
| `bg/*` | `surface` | `bg-surface-page` |
| `text/*` | `fg` | `text-fg-secondary` |
| `border/*` | `line` | `border-line`, `border-line-strong` |
| `action/*` | `action` | `bg-action-primary hover:bg-action-primary-hover` |
| `status/*` | `status` | `bg-status-positive` (pontos e barras; texto usa `fg-*`) |
| `chart/*` | `chart` | `bg-chart-bar-active` |
| `icon/*` | `icon` | `text-icon-secondary` |

Todos os tokens 2.0 (modo claro). A guarda confirma que esta tabela e o `design-tokens.js` dizem o mesmo:

<!-- tokens-2.0:start -->
| Token | Figma | Valor | Classe típica |
|---|---|---|---|
| `surface` | bg/surface | #F8F4F4 | `bg-surface` |
| `surface-page` | bg/page | #EAE7E7 | `bg-surface-page` |
| `surface-raised` | bg/surface-raised | #FFFFFF | `bg-surface-raised` |
| `surface-subtle` | bg/subtle | #EAE7E7 | `bg-surface-subtle` |
| `surface-muted` | bg/muted | #F3F2F2 | `bg-surface-muted` |
| `surface-hover` | bg/hover | #D9D6D3 | `bg-surface-hover` |
| `surface-inverse` | bg/inverse | #201E1D | `bg-surface-inverse` |
| `surface-band` | bg/band | #161514 | `bg-surface-band` |
| `surface-band-glow` | bg/band-glow | #E3A50029 | `bg-surface-band-glow` |
| `surface-on-band` | bg/on-band | #F3F2F214 | `bg-surface-on-band` |
| `surface-on-band-hover` | bg/on-band-hover | #F3F2F229 | `bg-surface-on-band-hover` |
| `surface-on-band-selected` | bg/on-band-selected | #F3F2F2 | `bg-surface-on-band-selected` |
| `surface-scrim` | bg/scrim | #16151499 | `bg-surface-scrim` |
| `surface-accent` | bg/accent | #E3A500 | `bg-surface-accent` |
| `surface-accent-subtle` | bg/accent-subtle | #FDF5DC | `bg-surface-accent-subtle` |
| `surface-accent-muted` | bg/accent-muted | #FAEAB8 | `bg-surface-accent-muted` |
| `surface-positive-subtle` | bg/positive-subtle | #E2F2E7 | `bg-surface-positive-subtle` |
| `surface-negative-subtle` | bg/negative-subtle | #FBE4E0 | `bg-surface-negative-subtle` |
| `surface-caution-subtle` | bg/caution-subtle | #FDEBDC | `bg-surface-caution-subtle` |
| `surface-info-subtle` | bg/info-subtle | #E4ECFA | `bg-surface-info-subtle` |
| `fg-primary` | text/primary | #201E1D | `text-fg-primary` |
| `fg-secondary` | text/secondary | #605D5D | `text-fg-secondary` |
| `fg-tertiary` | text/tertiary | #A8A49F | `text-fg-tertiary` |
| `fg-inverse` | text/inverse | #F3F2F2 | `text-fg-inverse` |
| `fg-on-band` | text/on-band | #F3F2F2 | `text-fg-on-band` |
| `fg-on-band-secondary` | text/on-band-secondary | #F3F2F299 | `text-fg-on-band-secondary` |
| `fg-on-accent` | text/on-accent | #201E1D | `text-fg-on-accent` |
| `fg-accent` | text/accent | #8F6500 | `text-fg-accent` |
| `fg-positive` | text/positive | #1F5A31 | `text-fg-positive` |
| `fg-negative` | text/negative | #8A2517 | `text-fg-negative` |
| `fg-danger` | text/danger | #B42E17 | `text-fg-danger` |
| `fg-caution` | text/caution | #8A3F0C | `text-fg-caution` |
| `fg-info` | text/info | #1D3E7E | `text-fg-info` |
| `line-subtle` | border/subtle | #EBEBEB | `border-line-subtle` |
| `line` | border/default | #D9D6D3 | `border-line` |
| `line-strong` | border/strong | #A8A49F | `border-line-strong` |
| `line-focus` | border/focus | #E3A500 | `border-line-focus` |
| `line-on-band` | border/on-band | #F3F2F21F | `border-line-on-band` |
| `action-primary` | action/primary | #E3A500 | `bg-action-primary` |
| `action-primary-hover` | action/primary-hover | #C99200 | `bg-action-primary-hover` |
| `action-secondary` | action/secondary | #EAE7E7 | `bg-action-secondary` |
| `action-secondary-hover` | action/secondary-hover | #D9D6D3 | `bg-action-secondary-hover` |
| `action-selected` | action/selected | #201E1D | `bg-action-selected` |
| `action-danger` | action/danger | #C8361C | `bg-action-danger` |
| `action-danger-hover` | action/danger-hover | #B42E17 | `bg-action-danger-hover` |
| `status-positive` | status/positive | #3E9B5A | `bg-status-positive` |
| `status-caution` | status/caution | #E8782A | `bg-status-caution` |
| `status-negative` | status/negative | #D64534 | `bg-status-negative` |
| `status-neutral` | status/neutral | #A8A49F | `bg-status-neutral` |
| `status-accent` | status/accent | #E3A500 | `bg-status-accent` |
| `status-info` | status/info | #3B6FD8 | `bg-status-info` |
| `chart-bar` | chart/bar | #D9D6D3 | `bg-chart-bar` |
| `chart-bar-active` | chart/bar-active | #E3A500 | `bg-chart-bar-active` |
| `chart-track` | chart/track | #EAE7E7 | `bg-chart-track` |
| `icon-primary` | icon/primary | #201E1D | `text-icon-primary` |
| `icon-secondary` | icon/secondary | #6F6B68 | `text-icon-secondary` |
<!-- tokens-2.0:end -->

Contraste (WCAG, medido): `fg-primary` 16,6:1 sobre branco e 13,5:1 sobre `surface-page`; `fg-secondary` 6,5 / 5,3; `fg-accent` 5,2:1 sobre branco mas **4,2:1 sobre `surface-page`** (só texto grande ou negrito ≥ 18,66 px aí); `fg-tertiary` 2,5:1, **só** para texto desactivado ou decorativo. Texto sobre o dourado: `fg-on-accent` (7,6:1 sobre `action-primary`), nunca branco.

### 1.2 Nomes antigos (aliases, continuam a funcionar)

`primary`, `secondary`, `accent` (+ `hover`, `light`, `ink`, `foreground`), `neutral-50…950`, `white`, `success`, `warning`, `error`, `danger`, `info` ficam como estavam no nome. No A1 (LF-100710) só os **neutros** mudaram de valor, para o passo mais próximo da escala quente do 2.0:

| Antigo | Era | Agora |
|---|---|---|
| `neutral-900`, `accent-foreground` | #212121 | #201E1D |
| `neutral-800`, `primary` | #333333 | #2D2B2A |
| `neutral-700`, `primary-hover` | #4A4A4A / #404040 | #444141 |
| `neutral-600` | #616161 | #605D5D |
| `neutral-500` | #787878 | #6F6B68 |
| `neutral-400` | #9E9E9E | #A8A49F |
| `neutral-300` | #BDBDBD | #BAB6B6 |
| `neutral-200`, `secondary-hover` | #D4D4D4 | #D9D6D3 |
| `neutral-100`, `secondary` | #E6E6E6 | #E4E2DF |
| `neutral-50`, `primary-light`, `secondary-light` | #F5F5F5 / #F0F0F0 | #F3F2F2 |
| `neutral-950` | #0A0A0A (omissão do Tailwind) | #161514 |

Escolha dos passos: não é sempre o hexadecimal mais próximo. `neutral-50` (fundo dos campos) ficou no 100 #F3F2F2 e não no 50 #F8F4F4, que puxa para o rosa e é o `surface` do 2.0; `neutral-100` (fundo de página) ficou no 250 #E4E2DF e não no 200 #EAE7E7, para o campo continuar a destacar-se do fundo (1,16:1 em vez de 1,07:1 hoje).

Nenhum texto desce abaixo de 4,5:1 com a troca: `neutral-600` sobre `neutral-100` passou de 4,96 para 5,04; `accent-ink` sobre `neutral-100` de 5,06 para 4,89; `neutral-500` sobre branco de 4,42 para 5,28. O único contraste que piora é o de `neutral-400` (2,68 → 2,48 sobre branco), que já falhava e não é permitido para texto (31 usos antigos como texto, a corrigir ecrã a ecrã).

O dourado (`accent` #EAB849 → 2.0 #E3A500), as cores de estado (`success` #15803D → `fg-positive` #1F5A31, …) e o fundo de página (`surface-page` com a banda escura) ainda **não** mudaram: são visíveis e vêm nos cards seguintes do épico, cada um atrás de uma flag.

Regras que continuam:
- Texto nunca abaixo de `neutral-600` (ou `fg-secondary`). `neutral-400/500` só ícones e bordas.
- `accent` é só fundo; texto dourado sobre claro usa `accent-ink` (ou `fg-accent`).
- Neutros só da escala `neutral` ou dos tokens 2.0: `gray`, `slate`, `zinc`, `stone` são recusados pela guarda.
- Cores de marcas de terceiros: `brand.*` (WhatsApp, LinkedIn, Multibanco, navy do folheto).
- Mapa de estados: `resources/js/lib/statusStyles.js`.

Valores escritos à mão fora das classes (não migrados no A1, diferença invisível): `Components/Chart.jsx`, os ícones `IoMdArrowDropdown` dos seletores de datas, os PDF (`pdfGenerator.jsx`, `InsurancePdfGenerator.jsx`), `lib/socialPost.js` e o e-mail `gold-email.blade.php`.

### 1.3 Cores de estado: por significado, não por tonalidade (LF-101048)

Vermelho, âmbar, verde, azul… do Tailwind (`text-red-700`, `bg-green-50`, `border-amber-300`) não entram em código novo: a guarda recusa-os (`cor-do-tailwind-fora-dos-tokens`) fora de `Components/ui/` e de `lib/statusStyles.js`. Escolhe a cor pelo que ela **diz**:

| Significado | Texto | Fundo suave | Ponto / barra | Botão | Nome antigo (ainda válido) | Substitui |
|---|---|---|---|---|---|---|
| Erro, recusado, em atraso, apagar | `fg-negative` | `surface-negative-subtle` | `status-negative` | `action-danger` | `danger` / `error` (+ `-light`) | `red-*`, `rose-*` |
| Aviso, pendente, a aguardar | `fg-caution` | `surface-caution-subtle` | `status-caution` | não há | `warning` (+ `-light`) | `amber-*`, `orange-*`, `yellow-*` com sentido de aviso |
| Certo, pago, concluído | `fg-positive` | `surface-positive-subtle` | `status-positive` | não há | `success` (+ `-light`) | `green-*`, `emerald-*`, `lime-*`, `teal-*` |
| Informação, em curso | `fg-info` | `surface-info-subtle` | `status-info` | não há | `info` (+ `-light`) | `blue-*`, `sky-*`, `cyan-*` |
| Destaque, dourado da marca | `fg-accent` | `surface-accent-subtle` | `status-accent` | `action-primary` | `accent` (+ `-light`, `-ink`) | `yellow-*` com sentido de destaque |
| Sem significado (decorativo) | `fg-secondary` | `surface-muted` | `status-neutral` | não há | `neutral-*` | `purple-*`, `indigo-*`, `violet-*`, `fuchsia-*`, `pink-*`: cada uso é uma decisão (quase sempre neutro ou dourado) |
| Gráficos | não há | `chart-track` | `chart-bar`, `chart-bar-active` | não há | não há | cores de séries: `chart-*` novos se faltarem (um token, nunca um tom do Tailwind) |

- O mesmo significado tem sempre a mesma cor em toda a plataforma: um «pago» não é `green-600` num ecrã e `emerald-700` noutro.
- Texto de estado sempre `fg-*` sobre `surface-*-subtle` (≥ 4,5:1). O `status-*` serve só para pontos e barras.
- Badges de estado de uma entidade (comissão, lead, apólice) passam pelo `lib/statusStyles.js` (`statusBadge`, `TONES`), não por classes soltas.
- O que já existe está na baseline da guarda e sai lote a lote (LF-101048: badges e alertas, depois botões e links, depois os decorativos). Cada lote mostra antes e depois a 1440 e 390 px.

## 2. Tipografia

Hoje: **BwModelica** (`font-sans`), pesos 400 / 500 / 700 (`font-semibold` = 700: não há ficheiro 600). Tamanhos da escala do Tailwind (`text-xs` 12 … `text-6xl` 60); nada de `text-[10px]` e afins.

2.0: uma família, **Geist** (SIL OFL), pesos 400 / 500 / 600, escala Display / Heading / Body / Label / Caption / Overline / Numeric (ver o Figma). A troca de fonte é visível para todos e é o card A2 (LF-1681); não está no A1.

## 3. Espaçamento

Escala de 4 px: `0, 1, 2, 3, 4, 6, 8, 12, 16` (0–64 px). O 2.0 acrescenta meios-passos (2, 6, 10, 14, 18 px) para componentes densos; entram com os componentes (A3).

## 4. Raios e sombras

| Hoje (a guarda impõe) | Uso | 2.0 |
|---|---|---|
| `rounded-none` | tabelas, divisores | — |
| `rounded-lg` (8 px, `--radius`) | células, menus, campos de texto | md 10 (itens de menu), lg 12 (campos, badges) |
| `rounded-2xl` (16 px) | cartões, modais | xl 16 (cartões), 2xl 20 (modais, gavetas) |
| `rounded-full` | botões, pílulas, avatares | full |
| — | — | xs 4 (kbd), sm 6 (checkbox) |

Sombras: `shadow-sm` (cartões) e `shadow-lg` (modais, menus, toasts); `shadow-none`. O 2.0 tem 3 elevações (cartão, menu/barra flutuante, modal), anel de foco escuro de 2 px e o destaque da visita guiada.

Os raios e sombras do 2.0 **não** entram no A1: mudar `lg` de 8 para 12 px, ou dar valores 2.0 a `sm`/`md`/`xl` (que já aparecem no código antigo da baseline), mexe em todos os ecrãs. A escala da guarda muda no mesmo PR que os componentes base (A3, LF-1682).

## 5. Botão (`Components/ui/button.jsx`)

Um componente, 6 variantes (`primary`, `secondary`, `dark`, `danger`, `ghost`, `link`) e 4 tamanhos (`sm` 32 px, `md` 40 px, `lg` 48 px, `icon`), todos `rounded-full`. Texto escuro sobre o dourado; foco só por teclado (`focus-visible`, anel 2 px com offset); desactivado a 50 % sem hover; só a cor transita (150 ms), nada com `prefers-reduced-motion`. `PrimaryButton`, `SecondaryButton`, `DangerButton` e `NeutralButton` são invólucros dele; ecrãs migram um a um, quando o seu redesenho 2.0 chega. A guarda recusa uma variante ou tamanho que não exista.

## 5a. Componentes base 2.0 (`Components/ui/v2`, LF-1682)

Só com tokens 2.0 (a guarda recusa cores antigas ou da paleta do Tailwind nesta pasta). Ainda não usados em ecrãs: entram com a casca (B) e as páginas iniciais (C), atrás de uma flag. O `ui/card.jsx` (shadcn) continua para os ecrãs de hoje.

| Componente | Para quê | Notas |
|---|---|---|
| `Card` | cartão 2.0: `surface-raised`, `rounded-2xl`, 16/20 px de folga; título, subtítulo e lado direito opcionais | `<section aria-labelledby>`; `headingLevel` 2–6 (o `h1` é da página) |
| `KpiTile` | indicador: rótulo, valor, nota, variação (`up`/`down`/`flat`) e linha de tendência | a linha é decorativa; a variação diz-se por palavras ao leitor de ecrã; `delta.tone` (`positive`/`negative`/`neutral`) quando subir não é bom; sem variação, a linha é neutra |
| `ActionRow` | linha do «Precisa de ti»: título, contexto e UM botão (`href` → Link, `onAction` → button) | nome acessível = «Ação: título» (só com texto; com JSX, `actionAriaLabel`, que tem de começar pelo texto visível do botão: WCAG 2.5.3) |
| `StatusPill` | pastilha de estado: `positive`, `caution`, `negative`, `info`, `accent`, `neutral`; ponto opcional | texto ≥ 4,5:1 sobre o fundo de cada tom (testado) |
| `WithAside` | coluna principal + lateral de 360 px a partir de `lg`; abaixo disso a lateral passa para baixo | ordem do HTML = ordem de leitura |
| `DataTable` (LF-100728) | a tabela comum (Figma «Common table G-03»): colunas `{ key, header, cell?, align?, sortable?, primary? }`, ordenação (`sort` + `onSort`), seleção (`selection.selected` + `onChange`), link por linha (`rowHref`), ações por linha (`rowActions`), texto de vazio | só desenha: não ordena, não filtra, não pagina. A coluna `primary` é `<th scope="row">` e leva o único link da linha; `aria-sort` só na coluna ativa; o «selecionar todas» mexe só nas linhas visíveis. Quando a célula primary é JSX (nome + avatar), passe `selection.rowLabel(row)` (e, se quiser, `allLabel`): sem texto, a caixa chama-se «Selecionar <chave>». Com `mobileRow(row)`, abaixo de `md` vira lista de `ListRow`; sem ele, desliza na horizontal |
| `ListRow` (LF-100728) | a linha de lista do telemóvel: `leading`, título, subtítulo, `aside` (estado) e `meta` | com `href` a linha inteira abre o registo (um só link, esticado); a caixa de seleção fica por cima e seleciona sem navegar. As ações por linha no telemóvel esperam pela Action Sheet |
| `SelectBox` (LF-100728) | caixa de seleção nativa, com estado misto (`indeterminate`) | 20 px, área de toque de 44 px; cantos retos até haver o raio `sm` 6 px (F2) — o `rounded-lg` numa caixa de 20 px fica redondo e parece rádio |
| `TablePager` (LF-100728) | paginação compacta «1–25 de 1.382 ‹ ›» para o cabeçalho do cartão | mesmas contas do `Pagination` (lib/clientPagination); números com `formatCountPt` (agrupa os 4 dígitos, como o PHP); com uma só página não desenha nada |
| `Banner` (LF-100729) | aviso dentro de uma página ou cartão: `tone` (`positive`/`caution`/`negative`/`info`/`accent`), `title`, texto (children), ação opcional (`actionLabel` + `href`/`onAction`) | um por cartão, no máximo (Figma). Título e texto ≥ 4,5:1 sobre o fundo de cada tom (testado); ícone decorativo, o tom diz-se pelas palavras. Sem role por omissão; `live="polite"`/`"assertive"` só para avisos que surgem depois de uma ação |
| `EmptyState` (LF-100729) | estado vazio: ícone (lupa por omissão; `icon={null}` tira-o), título, explicação e uma ação («Limpar filtros») | explica porquê e dá o passo seguinte; `headingLevel` 2–6 quando deve ser um título. Na `DataTable`, `empty={<EmptyState …/>}` entra sem a folga da frase simples, dentro de `role="status"` |
| `DetailList` + `DetailRow` (LF-100729) | pares rótulo → valor de um registo (pré-visualização da lead, intervenientes) | `<dl>` com `<div><dt><dd>`; sem valor escreve «—» (o 0 é valor); `numeric` para montantes e taxas. Não é para campos editáveis |
| `ActionButton` (LF-100729) | a cápsula secundária pequena partilhada pelo `ActionRow`, `Banner` e `EmptyState` | `href` → Link, `onClick` → button, nenhum → nada |
| `Sparkline` (LF-100731) | a linha de tendência pequena (saiu do `KpiTile`, que a usa) | decorativa por omissão; com `label` é role="img" com nome; menos de 2 números → nada; tons `positive`/`negative`/`neutral`/`accent` |
| `ProgressBar` (LF-100731) | barra de 4 px sobre `chart/track`; tons `accent`/`positive`/`negative`/`caution`/`inverse` | role="progressbar" com nome (`label` ou `labelledBy`); valor limitado a 0–100 (`max` converte); sem valor → sem `aria-valuenow`; o número escreve-se sempre ao lado |
| `BarColumns` (LF-100731) | colunas por mês em CSS, a ativa a dourado (`chart/bar-active`), o valor por cima e o mês por baixo | lista com nome (`caption`), cada item lê «mês: valor»; escala do zero ao maior; sem valor → «—»; gráficos com eixos ou várias séries continuam no chart.js |

Foco por teclado: `FOCUS_RING` (anel escuro de 2 px, `fg-primary`, com folga), como no Design System. Testes: `node tests/js/uiV2Components.test.mjs`, `node tests/js/uiV2DataTable.test.mjs`, `node tests/js/uiV2Feedback.test.mjs` e `node tests/js/uiV2Charts.test.mjs`.

## 6. Campos

Estilo único em `resources/js/lib/fieldStyles.js`: pílula, fundo `neutral-50`, texto 16 px (menos faz o iOS ampliar), placeholder `neutral-600`, foco com borda escura + anel dourado, erro com borda `danger`, desactivado em `neutral-100`.

## 7. Overlays

Modais, gavetas e diálogos só pelo `Components/Modal` ou `ui/dialog` / `ui/sheet` (foco preso, Esc, foco devolvido). A guarda recusa um `fixed inset-0` feito à mão fora da lista de exceções que ela própria documenta.

## 8. Modo escuro

Não existe na plataforma: a guarda recusa `dark:`. O Figma 2.0 define-o (valores em `/root/Shared/lf-team/design-tokens-2.0.md`), mas não está pedido para a v1.

## 9. A guarda

`tests/js/designTokensGuard.test.mjs` lê cada ficheiro de `resources/js` com o parser do babel e só olha para literais (onde vivem as classes). Recusa: cinzentos fora da escala, cores do Tailwind no lugar dos tokens de estado (§1.3), `[#hex]` em classes, raios fora dos 4, sombras fora das 2, `dark:`, overlays feitos à mão, variantes do `Button` que não existem; e confirma que este ficheiro lista os tokens 2.0 do `design-tokens.js`, que os aliases antigos continuam lá e que os neutros são da escala quente.

Código antigo que ainda não cumpre está em `tests/js/fixtures/designTokensGuard.main-baseline.json` (por ficheiro + regra + texto). A baseline só encolhe: ao corrigir uma entrada, apaga-a (a guarda avisa quando uma entrada já não existe); nunca acrescentes uma.

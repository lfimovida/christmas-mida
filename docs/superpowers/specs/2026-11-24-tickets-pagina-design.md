# Página do ticket (`/tickets/{id}`) — desenho

Aprovado por Francisco, 24/11/2026.

## Porquê
Desde que a MIDA responde sozinha aos tickets (LF-100457: #914, #1014), a página mostra a Mida em três
sítios: o rascunho interno «Análise complementar MIDA», a resposta publicada na conversa e a caixa de estado
na lateral. O rascunho repete o que a automação já fez e diz «nenhuma resposta é enviada automaticamente»,
o que contradiz o ecrã. Cada pessoa deve ver só o que precisa.

## Objetivos
- **Quem não gere tickets** (o autor normal): vista simples — a pergunta, a resposta da MIDA com a fonte e
  «Resolvido / Não resolvido», e por baixo o chat com a equipa. (Já é quase assim hoje: `canManage` esconde
  «Gerir», «Contexto» e a caixa de estado.)
- **Quem gere** (equipa de dev; também nos tickets que o próprio gestor criou): página completa, com:
  - a «Análise complementar MIDA» **removida**;
  - a caixa de estado da automação transformada num cartão **«Resposta»**:
    - respondido pela MIDA (tom positivo): «Respondido pela MIDA», com o manual/hora, o que o autor
      escolheu (Resolvido / Não resolvido / ainda nada) e o botão **«Fechar ticket»**;
    - passou a humano (tom caution): «Precisa de resposta da equipa», o motivo (`explanation`) e o botão
      **«Atribuir a mim»** (só se ainda não estiver atribuído a quem vê);
    - em análise / invalidado: como hoje (texto), sem botões novos;
  - na conversa, a resposta da MIDA mostra «Autor: Resolvido» / «Autor: Não resolvido» quando há feedback;
  - «Gerir» e «Contexto» ficam como estão.
- Cores só com tokens 2.0 (DESIGN.md): ações principais `action-primary`, cartão da MIDA
  `surface-accent-subtle`, cartão «Resposta» `surface-positive-subtle`/`fg-positive` e
  `surface-caution-subtle`/`fg-caution`. `designTokensGuard` verde.

## Não-objetivos
- Novo estado «Arquivar» (decidido: não; estados continuam aberto, resolvido, fechado).
- A lista `/admin/tickets`, as rotas, as permissões, a automação (`MidaAutomaticTicketSupport`) e o
  código de servidor dos rascunhos (`MidaTicketSuggestionService`, rota de análise): ficam; tirá-los é outro PR.
- Duas páginas separadas por papel (rejeitado: duplica código e muda links das notificações/ProjectsTasks).

## Anti-objetivos
- Um não-gestor ver «Gerir», o motivo interno da automação ou o rascunho.
- «Fechar ticket» / «Atribuir a mim» com outra regra de permissão que não a do «Gerir» atual.

## Abordagens consideradas
1. **Ajustar `Tickets/Show.jsx`** (escolhida): a vista decide-se por `canManage`, como hoje; o cartão
   «Resposta» reutiliza a rota de gestão existente (`admin.tickets.update`, o `PATCH` do formulário
   «Gerir») para fechar e atribuir — sem rotas novas.
2. Duas páginas separadas (autor / gestor) com rotas próprias — rejeitada (acima).

## Decisões de implementação (do construtor)
- Remover o render de `MidaTicketSuggestion` em `Show.jsx` (o componente pode ficar no repo se outro sítio o
  usar; senão, remover também). Desligar `MIDA_TICKET_DRAFTS_ENABLED` no DEV fica como nota de deploy.
- «Fechar ticket» = enviar o formulário de gestão com `status=fechado` (mantendo `assigned_to`).
- «Atribuir a mim» = enviar o formulário de gestão com `assigned_to=auth.user.id` (mantendo `status`).
- O feedback do autor já vem em `comments[].feedback` (`resolved`/`unresolved`).

## Testes
- Só muda o front-end, por isso a prova é JS (`node --test`, padrão de `tests/js/midaTicketFeedback.test.mjs`):
  o que gestor e não-gestor veem, o cartão «Resposta» por estado (answered com/sem feedback, fechado,
  escalated atribuído/por atribuir, queued), os PATCH de «Fechar ticket» / «Atribuir a mim» e a etiqueta
  «Autor: …». A autorização das ações é a de `admin.tickets.update`, já coberta pelos testes PHP existentes.
- `designTokensGuard` verde.

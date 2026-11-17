# LF-100457 — V1 de sugestões de resposta a tickets

Estado atual e validação: [LF-100457-validation.md](LF-100457-validation.md). O restante documento preserva o histórico da V1.

> Handoff histórico da V1 preservada no commit `18f37e03f`. O fluxo principal
> foi posteriormente corrigido para criação → job → resposta ou suporte humano.
> O comportamento atual está em [LF-100457-automatic-support.md](LF-100457-automatic-support.md).

## A. Estado recuperado

Baseline: `origin/main`, `6e1c395afe0e1f409f85b626d9738dcefaee6401`.
O fluxo de tickets LF-100391 já existe. A baseline não contém geração de
respostas/sugestões MIDA para tickets. Não foi possível recuperar o card
LF-100457 nem o exemplo anterior do André: pesquisas pelo identificador no
Notion, issues/PRs GitHub e handoffs locais não encontraram esses documentos.
O estado formal do card, os requisitos adicionais e a decisão do André não
foram confirmados. Esta implementação usa os requisitos fornecidos na tarefa.

## B. Funcionalidades reutilizadas

- `SupportTicket`: autor ou CEO/SuperAdmin; terceiros não veem o ticket.
- `SupportTicketController`: conversa, atribuição, estados, anexos privados,
  notificações e sincronização ProjectsTasks existentes.
- `MidaAccess`: configuração e audiência MIDA existentes, sem novos papéis.
- `MidaManualService::search`: manual publicado, incluído na MIDA e filtrado
  pelos papéis atuais do autor do ticket, nunca pelos privilégios do gestor.
- `MidaProvider`: provider Azure existente; sem alterações ao chat normal.
- `RgpdConsentWithdrawalService::anonymiseSupportTickets`: purga do rascunho.

As ferramentas de processos, seguros, navegação e fontes externas existentes
não são expostas ao modelo deste fluxo. A V1 limita a resposta a documentação
de utilização da plataforma. Não altera fontes ou permissões existentes.

## C. Implementação e utilização

Está desligada por omissão: `MIDA_TICKET_DRAFTS_ENABLED=false`.
Após migração e ativação explícita em DEV, um gestor que já tem acesso à MIDA
encontra «Sugestão MIDA» no detalhe de um ticket aberto/em análise. «Preparar
análise» chama `POST /admin/tickets/{ticket}/mida-sugestao`.
O painel apresenta orientação do manual ou necessidade de intervenção humana
com motivo. O autor do ticket não recebe nem vê este rascunho interno.

Uma coluna JSON nullable `support_tickets.mida_suggestion` guarda classificação,
resultado, motivo, fonte(s), versões, fingerprint e data. Sem novas tabelas
`mida_*`, relações FK, dependências, jobs ou alterações a conversas MIDA.
O rollback remove apenas esta coluna e os seus rascunhos.

Ficheiros alterados:

- `.env.example`, `config/services.php`: flag desligada por omissão.
- `app/Models/SupportTicket.php`: cast do rascunho JSON.
- `app/Services/Tickets/MidaTicketSuggestionService.php`: análise, guardas e deduplicação.
- `app/Http/Controllers/SupportTicketController.php`, `routes/web.php`: endpoint e apresentação autorizada.
- `database/migrations/2026_10_14_160000_add_mida_suggestion_to_support_tickets.php`: persistência nullable.
- `resources/js/Components/Tickets/MidaTicketSuggestion.jsx`, `resources/js/Pages/Tickets/Show.jsx`: painel interno.
- `app/Services/RgpdConsentWithdrawalService.php`: limpeza explícita.
- `tests/Feature/MidaTicketSuggestionTest.php`, `tests/Feature/RgpdRetentionInventoryTest.php`: regressões e inventário.
- `docs/mida/LF-100457-ticket-suggestions.md`: este handoff.

Não há publicação automática nem endpoint de aprovação/envio. Para responder,
o gestor revê a orientação, redige a resposta e usa o formulário humano já
existente. Gerar uma análise não cria comentário, aviso, email ou card,
não atribui, não resolve e não altera o estado ou `updated_at` do ticket.

## D. Validação

Os testes usam exclusivamente tickets e artigos sintéticos, provider e pesquisa
simulados, e proíbem HTTP não simulado. A validação local verifica a conexão
efetiva antes de PHPUnit: `APP_ENV=testing`, `DB_CONNECTION=mysql`,
`DB_DATABASE=test_lf_seguros` e `SELECT DATABASE() = test_lf_seguros`.

Comandos locais (runner ignorado em `tmp/`, reaproveita dependências da workspace):

```powershell
rtk php tmp/run-tests.php --preflight
rtk php -d memory_limit=512M tmp/run-tests.php tests/Feature/MidaTicketSuggestionTest.php
rtk php -d memory_limit=512M tmp/run-tests.php --filter 'SupportTicketTest|MidaProcessLinkTest|MidaVisibilityTest|MidaCapabilityRolesTest|MidaRoleNavigationTest|RgpdRetentionInventoryTest'
rtk npm run build
rtk php vendor/bin/pint --test app/Services/Tickets/MidaTicketSuggestionService.php database/migrations/2026_10_14_160000_add_mida_suggestion_to_support_tickets.php tests/Feature/MidaTicketSuggestionTest.php
```

Resultados finais: 19 testes novos / 104 asserções; 90 testes de regressão /
1470 asserções, incluindo `MidaProcessLinkTest`. Sem falhas no resultado final.
Pint dos três ficheiros novos PHP, sintaxe dos cinco ficheiros PHP existentes
alterados, `git diff --check` e build frontend passaram.
A primeira execução das regressões atingiu o limite local de 128 MB durante
a descoberta; a execução com 512 MB passou. Houve 81 avisos de depreciação
de metadata em doc-comments de testes existentes. O build emitiu avisos de
referências a assets estáticos e tamanhos de chunks, sem falhar.

Os testes de decisões do modelo
verificam as guardas determinísticas sobre respostas simuladas; não medem a
qualidade de classificação de um modelo real. Não foram usados tickets reais,
dados de clientes nem chamadas ao modelo real.
Não foi efetuado teste interativo em browser nem piloto com Azure real. O runner
e logs ficam ignorados em `tmp/`; os testes e critérios ficam versionados.

## E. Decisão entre orientação e escalamento

| Situação | Resultado |
| --- | --- |
| Dúvida simples de utilização, fonte autorizada, informação suficiente, confiança alta, sem sinais de risco | Rascunho composto com conteúdo literal de um artigo vivo e título da fonte |
| Processo referenciado/ligado, possíveis identificadores pessoais ou dados de outro utilizador | Análise humana antes de consultar o modelo |
| Anexo ou conversa posterior à abertura | Análise humana do contexto |
| Categoria de bug/técnica | Investigação técnica |
| Categoria que não seja dúvida simples | Avaliação de impacto por humano |
| Segurança, acessos, autorização ou manipulação de instruções reconhecida | Intervenção humana |
| Sem fontes autorizadas suficientes ou pedido ambíguo | Falta de informação |
| Modelo sinaliza fontes contraditórias/desatualizadas | Intervenção humana |
| Modelo sinaliza ação necessária, segurança, impacto ou baixa confiança | Intervenção humana |
| Falha, JSON inválido, resposta truncada, ferramenta solicitada ou fonte inventada | Intervenção humana; não se executa ferramenta alguma |

O modelo recebe ticket e fontes como dados não confiáveis. Só devolve decisão
estruturada e identificador de fonte. Texto livre produzido pelo modelo é
ignorado. A indicação de confiança alta não constitui prova de resolução;
a revisão humana é sempre obrigatória. Contradições e relevância semântica
dependem da classificação e da revisão; não existe uma garantia de deteção de
todos os erros documentais. As heurísticas de identificadores não são um DLP.

Escalar significa sinalizar o motivo ao gestor no fluxo atual. Não altera
automaticamente o responsável, prioridade, estado nem notifica outra equipa.

## F. Privacidade, autorização, invalidação e deduplicação

Endpoint exige gestor existente + acesso MIDA + flag. A verificação é repetida
após o modelo. A pesquisa e a autorização de cada artigo usam os papéis atuais
do autor. Só conteúdo publicado e incluído na MIDA é aceite.
O corpo da resposta é composto a partir do artigo atual, evitando reutilizar
texto de um índice desatualizado. Fontes privadas de outro papel são rejeitadas
mesmo se a pesquisa as devolver por erro.

Nenhuma consulta a dados de processos/clientes é executada. Não se introduz
ferramenta de dados de processos; `mida_message_proposals` mantém-se intacto.
Tickets ligados a processos são encaminhados antes do modelo. Não se carregam
anexos, comentários ou dados de conta para o modelo. O serviço não escreve
conteúdo do ticket nem exceções do provider em logs.

Fingerprint de ticket, conversa, papéis, inventário de artigos autorizados e
configuração evita voltar a gerar a mesma sugestão. Fontes têm versões hash e
são revalidadas antes da gravação e apresentação. Mudanças no contexto ou fontes
impedem guardar/apresentar rascunhos antigos. A validade máxima é uma hora;
falhas de dependências admitem nova tentativa imediata.
Lock de cache durante a geração evita pedidos concorrentes. Resultados tardios
após perda/expiração do lock são descartados com 409. Requer cache
persistente partilhada entre workers (database/Redis em várias instâncias);
cache `array` apenas nos testes. Gravação condicional protege contra alterações
concorrentes do ticket. Um conflito responde 409 e exige nova análise.
A limpeza RGPD existente remove explicitamente `mida_suggestion` dos tickets
ligados ao processo purgado. Não há novos cascades de base de dados.

## G. Decisões pendentes do André

- Confirmar card, exemplo anterior e critérios editoriais da resposta.
- Confirmar o gatilho: geração a pedido do gestor nesta V1 ou futura geração
  de rascunho na abertura, com orçamento e execução definidos.
- Confirmar se o manual autorizado é suficiente para o piloto e que outras
  fontes/ferramentas poderão ser admitidas posteriormente.
- Confirmar responsáveis/prioridades/notificações para escalamento efetivo.
- Decidir o modo de publicação futura. Envio automático permanece bloqueado;
  não há implementação nem opção que o ative nesta entrega.

## H. Isolamento

Branch: `codex/lf-100457-ticket-drafts-14oct`.
Worktree: `C:/Users/franc/Documents/GitHub/lf-100457-ticket-drafts`.
Commits exclusivamente locais. Sem push, merge, deploy ou alterações a PRs.
Fireworks, LF-100059 e MIDA Meetings não fazem parte do diff.

## I. Próximos passos

1. Recuperar card/exemplo e reconciliar requisitos com André.
2. Rever este diff e critérios do piloto.
3. Com autorização, migrar e ativar sugestões apenas em DEV, usando documentação
   aprovada e tickets sintéticos; validar a qualidade do provider real e a UI.
4. Ajustar conteúdo/editorial e políticas de escalamento a partir desse piloto.
5. Tratar aprovação/publicação futura separadamente, mantendo bloqueado o envio
   automático até decisão explícita.

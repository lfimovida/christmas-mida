# LF-100457 — Primeira linha automática de suporte

## A. Fluxo implementado

Esta extensão preserva a V1 `18f37e03f` e reutiliza a classificação, consulta do
manual, verificação de fontes, rascunho, fingerprints e guardas RGPD existentes.
O gestor deixa de ser o gatilho: `SupportTicketController::store()` guarda o
ticket/anexo normalmente e agenda `AnalyzeSupportTicket`, com payload de ID e
hash, após commit. O pedido HTTP não consulta embeddings nem o LLM.

O job trabalha na ligação `mida_tickets`, fila `mida-tickets`, com driver database.
A fila global permanece `sync`; as notificações existentes mantêm o comportamento.
Sem aprovação, `MIDA_TICKET_AUTO_SUPPORT_ENABLED=false` impede agendamento,
análise e publicação. Desligar a flag impede também um job já enfileirado de
publicar. Nenhum worker foi iniciado nesta execução.

O job classifica e consulta apenas o manual autorizado. Quando elegível, publica
a orientação na conversa e avisa o autor no sino. Nos restantes casos, sinaliza
a necessidade de suporte humano. O painel manual passa a ser complementar.

## B. Decisão e evidência

As guardas da V1 rejeitam antes do modelo referências de processos, anexos,
conversa existente, segurança, identificadores pessoais e manipulação reconhecida.
A pesquisa continua filtrada pelos papéis atuais do **autor**, nunca por um CEO
ou utilizador de sistema. Artigos são relidos na versão publicada/incluída na MIDA.
O modelo recebe zero ferramentas, ticket e fontes como dados não confiáveis.
Pedidos automáticos fora das perguntas completas revistas são encaminhados antes
de embeddings/LLM; não se transmite esse texto livre potencialmente pessoal.

Para publicação, são exigidos em conjunto:

1. Uma regra explicitamente revista em `config/mida_ticket_support.php`.
2. Correspondência do pedido **completo** (título + descrição; apenas normalização
   de maiúsculas/espaços) com uma pergunta autorizada, e categoria permitida.
3. Artigo selecionado autorizado, publicado, incluído na MIDA e com o hash SHA-256
   do corpo atual exatamente igual à versão revista da regra.
4. Conteúdo revisto em português de Portugal (`language=pt-PT`).
5. Decisão estruturada `how_to`, informação suficiente, sem ação administrativa,
   dados de terceiros, contradição/desatualização ou baixa confiança.
6. Ticket e fonte(s) revalidados imediatamente antes da publicação; o rascunho
   publicado tem de ser exatamente o mesmo que passou esta validação.

As regras começam **vazias**. Não se aprovou documentação real nesta execução.
Uma regra técnica revista permite orientar um problema simples com instruções
conhecidas. Bugs fora destas regras exigem investigação. `confidence=high`
isoladamente nunca qualifica uma resposta. Pedidos fora das variantes revistas
encaminham para humanos; esta V1 privilegia um âmbito estreito verificável.

Exemplo de estrutura, exclusivamente ilustrativo (não ativado):

```php
[
    'id' => 'orientacao-revista-v1',
    'categories' => ['duvida'],
    'questions' => ['Título completo Descrição completa'],
    'article_slug' => 'artigo-revisto',
    'article_sha256' => '<sha256 do corpo atual trimado>',
    'language' => 'pt-PT',
]
```

## C. Publicação automática

Reutiliza `support_ticket_comments` e a notificação `SupportTicketSiteAlertNotification::REPLY`.
A MIDA é identificada explicitamente: `user_id=null`, `mida_key` único e
`mida_provenance`. Não se cria uma conta nem se atribui papel/permissão.
A interface mostra autoria MIDA e assistência automática.

O corpo é composto em português com o texto literal do artigo vivo e a fonte.
Não se aceita prosa livre do modelo, não se inventam procedimentos nem se afirma
ter corrigido um bug. O ticket continua aberto; a MIDA nunca o fecha ou resolve.
A proveniência guarda regra, versões das fontes, classificação, fingerprint,
hash da resposta e estado observado (origem e destino iguais). A resposta e auditoria são gravadas na
mesma transação, com lock da linha do ticket e chave única de idempotência.

As notificações automáticas são **apenas no sino**, com IDs determinísticos
distintos por evento e destinatário. Emails automáticos não são introduzidos.
Emails das respostas humanas continuam a respeitar as configurações existentes.
Falha do sino permite retomar a entrega sem repetir comentário ou chamada ao LLM.
Só referência, estado e link ficam nas notificações; nunca título/descrição/corpo.

## D. Escalamento efetivo

Falta de informação, bug/investigação, segurança/privacidade, impacto relevante,
ação não autorizada, contradição/desatualização, baixa confiança, regra ausente
ou falha do modelo/ferramentas encaminham para suporte humano.

Decisão do André de 22/10/2026 (MED-1 resolvida): a MIDA preserva sempre o estado
e a atribuição, tanto na resposta como no escalamento e nos retries. O feedback
«não resolveu» também encaminha sem mudar estado/atribuição. A confirmação
explícita «resolveu» pelo autor continua a ser uma ação humana.
O motivo e a proveniência ficam na auditoria `mida_automation`. A lista e detalhe
mostram «Suporte humano necessário» com motivo, independentemente da visibilidade
do widget MIDA. O responsável atribuído, se ainda for gestor válido, recebe o
evento `support_ticket_escalated`; sem responsável válido, recebem CEO/SuperAdmin.
O evento abre o ticket através do fluxo existente do sino. A sincronização
ProjectsTasks existente mantém o seu fluxo normal; o job não executa ações
administrativas ou consultas a processos.

Se `MIDA_TICKET_INFORM_ESCALATION=true` também tiver sido aprovado, publica-se
uma mensagem genérica de continuidade pela equipa e avisa-se o autor. A flag
começa `false`. Não se publica uma solução especulativa.

Se a própria fila falhar durante a criação, apenas se grava o motivo/badge de
escalamento. O ticket permanece no fluxo humano normal e os avisos de criação
já enviados aos gestores continuam válidos. Não se executa o job, o LLM, locks
de cache ou notificações adicionais nesse pedido. Não se perde o ticket.

## E. Segurança, concorrência, invalidação e RGPD

- O job é interno e sujeito à flag; não usa a sessão de um gestor nem suplanta
  um autor. O autor vê apenas o próprio ticket; gestão continua CEO/SuperAdmin.
- Reutiliza o lock da V1 e acrescenta um lock de execução por ticket. Locks
  expirados não permitem publicar resultados tardios. Cache partilhada entre
  workers é obrigatória na ativação.
- A gravação final revalida conteúdo, categoria, estado, responsável, referências,
  anexo, conversa, autorização, fontes, regra e rascunho. Metadados de integração
  ProjectsTasks/`updated_at` por si só não cancelam um pedido semanticamente igual.
- Resposta humana ou alteração de estado/atribuição invalida trabalho pendente.
  As escritas humanas e automáticas serializam no mesmo lock de linha do ticket.
  Mudança de contexto durante o modelo descarta o resultado.
- Um audit terminal e a chave única dos comentários impedem duplicação em retries
  e jobs repetidos. Um claim atómico impede agendamento duplicado ou reinício da
  auditoria concluída. A entrega do sino retoma separadamente com IDs determinísticos.
- Timeout: job 240 s, lock 600 s, `retry_after=660`. Se a última tentativa morrer
  com lock ainda ocupado, agenda-se um encaminhamento sem modelo após 610 s.
- `failed_jobs` recebe apenas ID/hash e erros genéricos. Não se propagam exceções
  do provider ou SQL com conteúdo do ticket para esse histórico.
- A migration verifica e assegura InnoDB **apenas** em `support_tickets` e
  `support_ticket_comments`, preservando linhas, para suportar a atomicidade.
  Não altera `mida_*`, não adiciona FKs nem depende de cascades.
- O rollback recusa remover autoria/proveniência enquanto existirem comentários
  de sistema. Não converte as tabelas novamente para MyISAM.
- A retirada de consentimento limpa rascunho, auditoria e proveniência, e expurga
  corpos/anexos pelos mecanismos existentes. A entrega de notificações relê o
  ticket com lock para não restaurar auditoria depois de uma purga concorrente.
  A chave técnica de deduplicação permanece, sem texto pessoal.

Não se introduz ferramenta de dados de processos; tickets ligados a processos
continuam encaminhados antes do modelo. `mida_message_proposals` permanece intacto.
As heurísticas não são DLP. A qualidade semântica do classificador/documentação
ainda exige piloto controlado; os hashes provam versões, não correção editorial.

## F. Testes e resultados

Tickets, utilizadores, artigos, modelos e filas são sintéticos. Mail é fake,
HTTP não simulado é proibido, e a maioria das notificações é fake. Um teste de
deduplicação utiliza apenas o canal database na base isolada e destinatários
sintéticos; nenhuma notificação sai para uma pessoa real.

O runner local ignorado em `tmp/` verifica `APP_ENV=testing`, driver/ligação mysql,
`DB_DATABASE=test_lf_seguros` e `SELECT DATABASE() = test_lf_seguros` antes de testes.
Credenciais Azure e DSN de telemetria são esvaziados; flags novas são false no
ambiente e só alteradas nos fixtures. Nenhuma alteração de flag em DEV/produção.

```powershell
rtk php -d memory_limit=512M tmp/run-tests.php --preflight
rtk php -d memory_limit=512M tmp/run-tests.php --filter 'MidaAutomaticTicketSupportTest|MidaTicketSuggestionTest|SupportTicketTest|MidaProcessLinkTest|MidaVisibilityTest|MidaCapabilityRolesTest|MidaRoleNavigationTest|RgpdRetentionInventoryTest'
rtk php -d memory_limit=512M tmp/run-tests.php tests/Feature/MidaAutomaticTicketSupportTest.php --filter 'test_timeout_with_an_occupied_lock|test_queue_failure_history'
rtk php -d memory_limit=512M tmp/run-tests.php tests/Feature/MidaAutomaticTicketSupportTest.php
rtk npm run build
```

Resultados finais: **141 testes / 1 721 asserções passaram** (138 no conjunto
focado de regressões e três casos adicionais de timeout/erros sanitizados/
agendamento idempotente). A suite automática completa final passou separadamente
com 32 testes / 141 asserções. Inclui os 19 testes da V1 e 90 regressões existentes.
`MidaProcessLinkTest`, papéis/capacidades, visibilidade, navegação, tickets humanos
e inventário RGPD passaram. Pint em oito ficheiros PHP novos/estendidos, sintaxe
do controller e limpeza RGPD, `git diff --check` e build frontend passaram.
Os 81 avisos de depreciação de doc-comments em testes existentes e avisos de
assets/chunks do build não impediram o resultado. Não se alteraram esses testes
ou assets fora do âmbito para eliminar os avisos.

Inclui os dois percursos
completos desde o endpoint de criação até execução do job: resposta e escalamento,
sem clique inicial de um gestor. Não foram chamados Azure real nem worker externo.
Os checks JavaScript de entrada de tickets passaram. A regressão de cliques de
notificações existente falhou inicialmente por interpolação de caminhos Windows
no seu harness. Uma cópia temporária em `tmp/`, apenas com caminhos normalizados,
passou os quatro checks Chromium; o teste original não foi alterado. Não se fez
validação interativa do percurso completo em browser ou carga com workers
distribuídos; essa validação e a qualidade do modelo real ficam para o piloto.

## G. Branch, worktree e commits

Branch `codex/lf-100457-ticket-drafts-14oct`.
Worktree `C:/Users/franc/Documents/GitHub/lf-100457-ticket-drafts`.
V1 `18f37e03f` preservada; esta extensão será um novo commit local.
Sem push, merge, deploy ou alterações de PRs. Meetings e LF-100059 fora do diff.

## H. O que falta para ativação segura

1. Aprovação explícita do André para automatização e critérios editoriais.
2. Selecionar/rever as regras e variantes de perguntas, fontes pt-PT e hashes;
   começar por um conjunto pequeno aprovado. Regras vazias encaminham tudo.
3. Rever/aplicar migrations numa janela apropriada: conversão de engine pode
   bloquear DDL em tabelas grandes; `jobs`/`failed_jobs` já têm migration existente.
4. **MED-2: requisito de deploy/ativação antes de ligar a flag.** Confirmar cache
   persistente partilhada e worker exclusivo da ligação/fila, com consumo e
   recuperação de falhas validados. Sem worker, os jobs ficam pendentes; a
   existência da configuração da queue não assegura processamento. Exemplo de
   comando para operação futura, **não executado nesta tarefa**:

```text
php artisan queue:work mida_tickets --queue=mida-tickets --timeout=240 --tries=3
```

   Propõe-se um container worker separado, com a mesma imagem/release da aplicação
   e acesso à mesma base/cache. Permite reinício, supervisão e escala independentes
   do servidor HTTP e isola chamadas demoradas ao modelo. Deve suportar timeout
   de 240 s (inferior a `retry_after=660`), encerramento gracioso, restart em cada
   release e monitorização de backlog/failed_jobs. É apenas proposta: não se
   implementa infraestrutura nem se provisiona produção nesta ronda.

   Até validação operacional e autorização de ativação, manter
   `MIDA_TICKET_AUTO_SUPPORT_ENABLED=false` por omissão e nos ambientes.

5. Confirmar suporte a timeouts do worker, acompanhamento de falhas/backlog e
   comportamento sob falha de fila; preservar `QUEUE_CONNECTION=sync` global.
6. Piloto aprovado com documentação/tickets sintéticos em DEV, avaliação do modelo
   real, permissões e interface em browser. Staging com `MIDA_ENABLED=false` não
   serve para validar IA; não reativar MIDA noutro ambiente só para testar.
7. Ativação limitada, observação e possibilidade de desligar a flag. Nenhuma
   ativação ou migração sobre a base de desenvolvimento real ocorreu aqui.

## I. Decisões pendentes do André

- Autorizar a ativação de publicação automática e o âmbito inicial de regras.
- Rever conteúdo pt-PT, fontes, variantes e política de confiança/contradições.
- Autorizar ou manter desligada a mensagem genérica ao autor no escalamento.
- Confirmar capacidade operacional do worker, quotas, acompanhamento e SLA humano.
- Confirmar se serão necessários emails automáticos; nesta V1 só há sino automático.
- Recuperar/reconciliar o card e exemplo original com este fluxo corrigido.

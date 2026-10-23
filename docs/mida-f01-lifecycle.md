# LF-100444 — MIDA F01 V1

## Âmbito e proveniência

O servidor atribui a proveniência, nunca o modelo. Uma síntese A+B depende da
união das fontes realmente fornecidas ao provider; retirar A invalida a síntese
indivisível. Linhas B produzidas pelo servidor têm dependência individual e
sobrevivem. Não existe geração LLM adicional por processo. Fontes gerais não
recebem uma origem privada fictícia para tornar o expurgo aparentemente seletivo.

As preferências persistentes continuam em `mida_memories`, privadas por
`user_id`; não existe uma nova memória global partilhada. A informação geral de
uma resposta é um fragmento da conversa do seu dono, não uma memória global.
Turnos com contexto de processos não podem criar memórias persistentes. Os
metadados de memória registam ids/versões, nunca duplicam os valores privados.

Texto legado misto não tem proveniência separável: expurga-se a mensagem inteira.
Fragmentos independentes de outros processos e de informação geral sobrevivem.
A conversa mantém-se; títulos potencialmente derivados dos dados expurgados são
substituídos por `Removido`.

Uma operação normal de remember/forget/eviction invalida apenas mensagens com
`memory_ids` explícitos. A data de criação de uma memória não prova que mensagens
posteriores dependem dela. O matching RGPD de mensagens usa os bytes persistidos,
incluindo conversas de colaboradores Inactive ou eliminados; não usa o accessor
de visibilidade. Histórico opaco e memórias sem lifecycle comprovado ficam
ocultos e fora de prompts; os bytes não são eliminados globalmente. Títulos de
conversas privadas/opacas são apresentados genericamente. Na resposta TalkBawt
de 21/10, a quarentena foi aceite, com a mesma retenção das conversas e sem prazo
separado mais longo. A decisão de 22/10 fixa **90 dias por omissão**, depois dos
quais a limpeza é automática. `MIDA_CONVERSATION_RETENTION_DAYS` mantém a configuração
explícita existente; valores inválidos são recusados, sem coerção. O comando
`mida:prune-private-history --dry-run` conta sem eliminar nem revogar memórias.
Sem `--dry-run`, o scheduler preparado executa-o diariamente às 03:30 de Lisboa,
mesmo com a interface MIDA desligada. Esta alteração não faz deploy nem ativa um
scheduler em produção. A retenção conta a atividade
mais recente da conversa (timestamps da conversa e criação das mensagens). A decisão
definitiva de 23/10 usa, para a quarentena de memórias, a última alteração real do
conteúdo. `mida_memories.retention_started_at` é um `DATETIME` UTC independente,
inicializado na criação e renovado quando mudam chave, valor
ou dono. Uma substituição legítima reinicia os 90 dias. Triggers MySQL/MariaDB cobrem
Eloquent, Query Builder e escritores antigos; uma atualização operacional conserva
o relógio, incluindo alteração isolada de `source` (proveniência). `markUsed()`,
`last_used_at`, leituras e `updated_at` genérico não iniciam
nem prolongam a quarentena.
Não existe uma coluna de conversa de origem na memória; referências `memory_ids`
nas mensagens comprovam utilização, não criação. Não se inventa uma origem a partir
delas. Preferências com lifecycle validado ativo conservam remember/forget/eviction;
histórico e derivados ligados à conversa acompanham a atividade da conversa.
O limite é inclusivo: exatamente 90 dias é elegível, menos de 90 dias é preservado.
O cutoff subtrai 90 dias de calendário no fuso configurado da aplicação; a comparação
com o relógio das memórias converte esse instante para UTC. Os timestamps existentes
das conversas continuam interpretados no fuso da aplicação. Datas ausentes, zero,
inválidas ou ambíguas na hora repetida de DST das conversas são preservadas e
reportadas por IDs técnicos/contagens, sem valores ou conteúdo. O relógio UTC das
memórias não tem ambiguidade DST. Datas inválidas nele também são preservadas e
reportadas, sem fallback para `updated_at` ou `created_at`.

No legado, os timestamps genéricos não permitem provar a última alteração do
conteúdo: `updated_at` também foi renovado por utilização, e `created_at` pode
anteceder substituições. A migration `2026_10_23_100000` persiste uma única referência
UTC de deploy em `mida_memory_retention_state.deployed_at`, preenche apenas relógios
ausentes e preserva referências independentes já existentes. Todas as linhas sem
essa prova recebem o mesmo início conservador do deploy; não se inventam datas
históricas. Reexecução ou recuperação de uma migration interrompida reutiliza a
referência persistida. Não altera conteúdo, timestamps genéricos ou histórico, nem
elimina linhas. O comando diário nunca preenche ou renova esse relógio. Schema,
triggers ou marcador `ready` incompletos impedem qualquer eliminação pelo comando.
Eliminar explicitamente uma conversa mantém o hook conservador existente: elimina toda
a quarentena do seu dono. A expiração automática não usa esse hook para apagar memórias
jovens: aplica a cada memória a sua data própria. Revogações já persistidas após uma
falha de DELETE são novamente elegíveis para retry; não são confundidas com preferências
ativas. Os locks de dono, rechecagem e revogação antes da mutação permanecem.
Antes de integrar, #643 deve entrar primeiro, preservando os seus hunks de fingerprints.

O accessor recarrega conteúdo/metadados atuais: um model antigo ou preparado
não restitui bytes após expurgo. `readMessages($messages, $callback, $owner)`
materializa/serializa lotes sob a fence dos donos. O cache preparado só vale
dentro dessa chamada; o controller codifica o JSON nesse âmbito. Consumidores
não devem emitir conteúdo bruto nem conservar bytes para depois da fence.

As listas de processos têm apresentação determinística por linha, sem geração
LLM por processo; preservam links e fragmentos individuais. O carry considera
apenas a última resposta, não todos os processos visitados. Pedidos claramente
gerais não herdam esse contexto. As restantes consultas fazem uma síntese
agregada após a descoberta das fontes; não há chamada adicional por processo.

## Contratos de leitura e permissões

Leitores de processos, FINE, documentos, listas de processos, leads e
notificações capturam versões antes de ler dados privados. O chat conserva esse
token e revalida antes do provider, emissão e escrita; uma origem descoberta
apenas depois recebe versão zero. A remoção de um titular que volte a autorizar
o processo não valida bytes anteriores. Leads/notificações sem processo rastreável
usam comprovativos individuais da linha autorizada, sem inventar um processo.

As tools mantêm os guards nativos e seguem também a oferta da página da
plataforma para o cargo atual. Não existe desativação ampla de tools. Leituras
privadas sem lifecycle de processo usam comprovativos exclusivos do servidor:
dono, cargo, identificadores e hash do resultado autorizado. Antes de reutilizar
uma resposta, repete-se apenas a consulta local sem efeitos laterais e compara-se
o resultado. Alteração, eliminação ou perda de autorização invalida o derivado.
Leads/notificações têm comprovativos por linha; retirar A remove a síntese A+B
e conserva a linha B. Uma lead convertida posteriormente também participa no
plano RGPD através do seu id original.

Os argumentos necessários a essas leituras são cifrados nos metadados da própria
mensagem, com a mesma retenção. Argumentos gerados a partir de um processo herdam
as suas origens e são removidos no expurgo. Uma pesquisa que não encontrou um
processo pode ainda conter o seu número ou o nome completo do titular nos
argumentos cifrados. O plano RGPD descobre esses recibos sem origem ancorada antes
da anonimização, guarda apenas IDs e hashes do ciphertext, revoga-os e apaga o
ciphertext e os fragmentos dependentes no retry. Os hashes de revogação permanecem
em `mida_process_lifecycles.revoked_receipts` depois de limpar o plano: um turno
antigo não pode reutilizar um recibo de pesquisa vazia cujo resultado não mudou.
São hashes do ciphertext aleatório, nunca do nome ou texto da pesquisa.
Fragmentos independentes sobrevivem. Revogar uma memória também remove os
argumentos recuperáveis dos fragmentos que a utilizaram. Metadados das linhas
independentes contêm apenas identificadores e hash, sem cópia do conteúdo.

No manual, o comprovativo captura o estado dos artigos, chunks e permissões antes
da leitura; uma alteração durante ou depois dela invalida o resultado. A validação
é local e não repete embeddings ou pesquisas externas. Nas mutações, só se
revalida o preview `dry_run=true` e o registo resultante; nunca se repete uma
escrita. `remember`/`forget` seguem exclusivamente o lifecycle de memórias.

O chat revalida antes de cada tool, incluindo pesquisas externas, para impedir
que argumentos derivados de um prompt entretanto revogado sejam enviados a uma
nova fonte. Respostas com estes comprovativos ficam buffered até à validação
final. Quando se deteta um comprovativo inválido na leitura, removem-se também
os bytes e os argumentos cifrados; não há reconstrução ao restaurar a fonte.
Para fontes fora do processo, esta limpeza física acontece na leitura validada,
sem worker novo. Os caminhos RGPD de processos fazem limpeza explícita no plano.

Uma escrita validada de `remember` regista a origem; leituras nunca tornam uma
memória antiga confiável. Recall lê o lifecycle na conexão independente, evitando
o snapshot antigo da transação de conteúdo. `memory_ids` sem versões não autoriza
histórico. Memórias e planeamento exclusivamente baseados nelas permanecem
buffered até à validação final, pois remember/forget pode invalidar o próprio prompt.

O turno captura uma identidade independente com os cargos autorizantes. Alterar
cargos invalida o contexto em curso e os fragmentos privados persistidos com esse
fingerprint, mesmo quando o processo continua legível no novo cargo. Histórico
privado anterior sem esse comprovativo exige permissões documentais conservadoras.
A leitura de processos também exige elegibilidade para a tool e acesso à área,
além do scope de linhas. Ter criado um processo não concede acesso a um cargo
excluído das tools de negócio.

## Retenção e inventário

| Artefacto | Política e mecanismo |
| --- | --- |
| `mida_message_fragments` | Acompanha a mensagem/conversa existente. `content` do processo é colocado a NULL e `state=purged` no withdrawal e nos dois caminhos de hard-delete. A eliminação da conversa elimina explicitamente os fragmentos. Não é atribuído um novo prazo em dias. |
| `mida_messages.content_format` | Indicador técnico `legacy/fragments`; acompanha a retenção da mensagem. Não contém texto pessoal. |
| `mida_process_lifecycles` | Fence durável por id de processo: versão, revogação e timestamps, sem conteúdo de clientes. Mantém-se após hard-delete para recusar escritores antigos; não é reconstruído a partir de históricos. |
| `mida_memory_lifecycles` | Fence durável por id de memória: versão, revogação e timestamps, sem cópia da chave/valor. Mantém-se após eliminação/expurgo/eviction para invalidar prompts e históricos antigos. |
| Memórias privadas (`mida_memories`, tabela existente) | Preferências validadas mantêm remember/forget/eviction. Quarentena sem lifecycle ativo usa 90 dias por omissão desde `retention_started_at`, incluindo donos sem conversas. Uso e timestamps operacionais não renovam o prazo. |
| `mida_memory_retention_state` | Singleton técnico com origem UTC de deploy e conclusão da migration; sem referências a pessoas nem conteúdo de memórias. Persiste em rollback para impedir reinício do prazo legado. |

Todas as tabelas novas e as colunas textuais novas estão classificadas no
`RgpdRetentionInventoryTest`. Os lifecycles são estados atuais, não um histórico
ilimitado de revisões/eventos. Ids técnicos continuam potencialmente relacionáveis
com outros registos; ausência de texto pessoal não equivale a anonimização legal.

**Política aprovada pelo André (mensagens TalkBawt #23 e #28):** 90 dias por omissão;
quarentena de memórias desde a última alteração real do conteúdo, com origem de
deploy persistida uma única vez para legado incerto. A implementação local não
significa ativação em produção. Validar primeiro o `--dry-run` no ambiente autorizado,
seguindo a [checklist de deploy](mida-retention90-deploy.md). A compactação dos tombstones é uma decisão
separada. Não há prazo fundamentado no repositório que permita eliminar
os fences automaticamente. Uma política futura não pode remover fences enquanto
existirem escritores, históricos ou reconstruções que dependam deles.

## MyISAM, falhas e recuperação

A migration de lifecycle cria as três tabelas em InnoDB, sem qualquer foreign key para
ou de tabelas `mida_*`. Os registos legados podem continuar em MyISAM; limpeza,
links e índices são tratados explicitamente pela aplicação.

Escrita/expurgo/mutação de memória e a eliminação de conversas pelo controller
usam named locks MySQL por processo e dono, com namespace da base, ordem estável,
reentrância scoped e release em `finally`. As esperas são limitadas a dois
segundos; recursos independentes não partilham um mutex global. As
versões e revogações usam uma ligação independente em autocommit: sobrevivem ao
rollback de uma transação externa que envolva conteúdo legado. A escrita e a
leitura revalidam fonte, versão, existência e autorização. O serviço valida o
dono da conversa antes de montar o prompt. Deltas de processos são incrementais
e cada emissão valida todas as fontes sob a fence; revogação durante geração
invalida o resultado e impede bytes posteriores.
Conversas novas sem dependências de processos ou memórias podem emitir deltas
incrementais, com verificação do dono e do estado do utilizador antes de cada
emissão. Histórico sem proveniência não entra no prompt nem na apresentação.

Uma escrita publica o formato e as ligações de expurgo antes dos bytes privados;
a repetição substitui o conjunto anterior, incluindo posições e links excedentes.
Uma falha não deixa conteúdo
privado sem representação nem ligação de descoberta. O expurgo grava primeiro o
fence e mantém as ligações até terminar também a limpeza de memórias/títulos
legados. Na retirada de consentimento, um plano `kind=consent_withdrawal` e a
revogação monotónica são publicados na conexão independente sem esperar pelos
named locks MIDA. A rejeição e os restantes expurgos deixam de depender desses
locks. Depois da transação tenta-se a limpeza MIDA; uma falha temporária não
propaga um HTTP 500 nem desfaz a retirada aceite.

Se a limpeza falhar, os fences ocultam imediatamente os derivados associados;
o plano persiste para retry. `mida:retry-withdrawal-purges --limit=25` corre a cada
minuto no scheduler existente, independentemente da flag MIDA; dispensa um novo
queue worker. Tentativas ficam ordenadas pela última tentativa persistida para
não bloquear processos posteriores. Só um cleanup completo e commitado pode
limpar o plano por comparação de versão/token; a revogação permanece. Um rollback
antigo de hard-delete nunca reativa uma retirada posterior. Ocultar não substitui
apagar os bytes: confirmar a limpeza física no retry. Não se promete atomicidade
global dos restantes artefactos RGPD MyISAM.

A publicação da revogação pode ocorrer enquanto uma leitura detém o lock do dono.
Lotes verificam o epoch antes da captura e depois da materialização; descartam
resultados se mudou, sem repetir callbacks. A emissão usa uma releitura atual
imediatamente antes da entrega. Bytes já entregues ou uma unidade já em emissão
não podem ser retirados retroativamente. Leituras de fragments/metadados usam
current reads para não recuperar conteúdo antigo depois de o plano ser limpo.

A migration de `pending_erasure` tem guards de tabela/coluna e recusa rollback
com planos pendentes. A migration de `revoked_receipts` também é idempotente e
recusa eliminar tombstones existentes; rollback preferido conserva estes fences.
O `ALTER mida_messages` da migration anterior pode copiar e
bloquear uma tabela MyISAM: verificar engine/tamanho, drenar MIDA e reservar janela
operacional antes de a aplicar. Não se convertem tabelas legadas automaticamente
nem se promete eliminar esse bloqueio com um guard de PHP.

`ProcessErasureService::collectFor()` suspende agora a fonte antes de apagar
titulares/details. A versão revogada e `pending_erasure` são duráveis numa
ligação independente. O plano guarda apenas IDs de mensagens/títulos/memórias,
versão anterior e fingerprint da fonte; nunca nomes, conteúdo ou prompts.
Os bytes e discovery links ficam preservados até ao resultado da transação.
Durante a suspensão, mensagens e memórias dependentes não entram no prompt nem
são emitidas. Não se mantêm locks de recursos durante Azure; a lease de eliminação
é específica do processo e cobre apenas a operação local de eliminação.

Após commit, o plano elimina os bytes de forma idempotente antes de retirar o
marcador. Num rollback de fonte inalterada, só fragmentos ainda `active` são
revalidados com uma versão nova; tokens antigos e bytes `purged` nunca voltam.
Uma fonte alterada parcialmente em MyISAM é expurgada antes de voltar a ser
acessível; uma fonte eliminada ou retirada permanece revogada. Uma withdrawal
mais recente troca a versão/ownership e impede a restauração pela operação antiga.

`SecondHolderService::remove()` reutiliza esta coordenação. Uma transação externa
continua a determinar commit/rollback; não se finaliza só porque o savepoint
interno terminou. Em V1, um fragmento ligado ao processo A é indivisível entre
titulares: invalida-se A, preservando B/gerais. Memórias e texto não ligados só
são expurgados pelas dependências/identificadores reais do titular removido.

Se o processo falhar após commit ou o pedido morrer, `pending_erasure` conserva
o plano e o fence mantém-se fechado. Recuperação operacional explícita:
`app(MidaFragmentStore::class)->reconcileErasure($proposalId)` no contexto da
mesma base. A operação recusa adquirir a lease de outra conexão ativa; depois
verifica fonte/versão e repete a limpeza ou recupera o rollback. Não existe worker
automático nem expiração/compactação de fences nesta V1. Aplicar a migration
`2026_10_10_120000` antes do código e resolver operações pendentes antes de qualquer
downgrade. A validação desta coordenação consta do relatório da ronda 2.

Os novos fragmentos não criam índices vetoriais de processos. Os índices de
documentação geral existentes não são fontes de reconstrução de fragmentos
expurgados. Reconstruções futuras têm de respeitar os mesmos fences.

## Transporte e orçamento do turno

O Azure recebe o deadline restante e um callback de validação por clone
`withTurnBudget`, sem alterar o provider partilhado ou os contratos existentes.
Timeouts de pedido, conexão e leitura são limitados ao orçamento restante;
retries que não cabem são recusados. Há verificações antes/depois do transporte,
leituras e frames SSE, com fechamento de readers em `finally` também em erro de
emissão. Cancelamento e fontes inválidas abortam sem novos bytes privados.

O teto de 96 000 bytes é defensivo, não um tokenizer do deployment. Um read PSR
bloqueado ou um flush SSE arbitrariamente lento pode exceder o deadline até
devolver controlo ao código verificável. Não se promete cancelamento duro de
código externo nem se liberta a fence antes da entrega de bytes. Texto já
entregue antes da revogação não pode ser retirado do navegador.

## Observabilidade e sanitização

Os caminhos alterados não registam prompts, mensagens, conteúdos de memórias,
argumentos/valores de tools, NIF, contactos, nomes de clientes, corpos do provider,
SQL/bindings ou mensagens/chains de exceções arbitrárias. As queries privadas
desativam query logging/events. Falhas de concorrência MySQL 1205/1213 conservam
um QueryException sanitizado, sem SQL/bindings originais, para permitir o retry
do Laravel. As restantes falhas são normalizadas sem a cadeia privada original.

Pode permanecer nos logs locais: mensagem fixa da operação, classe da exceção,
ids internos de utilizador/conversa/processo/consentimento/documento, nomes de
tool/provider/etapa/chaves estritamente permitidos ou `[redacted]`, contagens,
estado HTTP, indicador streaming, tentativas e tempos de espera; no handler
global, ficheiro de código e linha. Esses ids destinam-se a diagnóstico interno,
não são dados anónimos e seguem os controlos/retenção dos logs existentes.

O tratamento Laravel/Sentry dos restantes módulos segue o comportamento original.
A sanitização específica aplica-se aos eventos MIDA: mensagem genérica, classe
da exceção, stack de ficheiros/linhas/funções sem argumentos nem código fonte,
nível, environment/release, ferramenta/etapa permitidas, status HTTP e streaming.
Ids técnicos positivos de utilizador/conversa podem permanecer no contexto MIDA.
Não herda request, user, SQL breadcrumbs ou contextos livres. Os avisos de withdrawal à equipa
reutilizam payloads sanitizados do processo; F01 não introduz novos sinos/push.

## Operação, validação e rollback

Integrar obrigatoriamente #643 antes de #589. Aplicar as migrations antes de servir o código novo. Avaliar em DEV o tempo/locking
do ALTER em `mida_messages` e disponibilidade de GET_LOCK/ligação independente.
Não habilitar MIDA em staging se estiver desativada. Validação automatizada usa
MySQL isolado com fontes sintéticas e provider/transporte fakes; validação DEV
com provider real e motores da instalação continua separada.

Rollback preferido: suspender a purga temporal, desativar MIDA e manter schema,
relógios e fences, depois corrigir em
frente. Para rollback de schema, parar e drenar todos os pedidos/workers MIDA;
`down()` recompõe apenas conteúdo ainda válido antes de remover as tabelas. Não
restaurar dumps com dados expurgados nem remover fences com pedidos em curso.
Voltar ao código anterior perde as garantias F01; requer avaliação explícita.
O `down()` do relógio de retenção recusa, enquanto existirem memórias, remover as origens persistidas e os
triggers. Não executar o comando antigo de retenção num rollback: usa timestamps
genéricos. O procedimento específico está na [checklist de deploy](mida-retention90-deploy.md).

LF-100455 (#561) e Email Context V1 pertencem a PRs independentes, após as duas
revisões adversariais do SHA exato da F01 e resolução dos bloqueios relevantes.

As rondas [2](mida-f01-opus-round-2.md), [3](mida-f01-opus-round-3.md) e a
[primeira revisão de 22/10](mida-f01-review-2026-10-22.md) são evidência histórica.
Não validam automaticamente a continuação adversarial posterior a `e25041dc5`.
Os resultados dessa continuação acompanham o handoff de revisão/cartão. A checklist
de retenção documenta os passos operacionais preparados, sem afirmar que foram executados.

# LF-100455 — resumos de emails de processos

Validação final, dependências e passos de DEV/rollback: [lf-100455-validation.md](lf-100455-validation.md).

## Âmbito

Esta funcionalidade resume apenas corpos locais de emails pertencentes a processos autorizados e logs de envio elegíveis da plataforma. Emails genéricos sem processo, anexos e conteúdo obtido por IMAP ficam fora do resumo. Não há uma nova fonte IMAP. A branch conserva também a integração de contexto de emails e os pré-requisitos F01 já presentes no PR; a respetiva dependência de revisão #589 está descrita em `lf-100455-validation.md`.

O resumo de um período usa o conjunto aprovado de processos autorizados, sem prometer que corresponde à caixa própria ou a todos os filtros da mailbox. A cobertura indica quando existem fontes sem corpo utilizável ou quando o resultado é parcial. O intervalo manual começa nas últimas **24 horas**, até ao instante da visita atual, e preserva a seleção manual recuperada por utilizador. «Desde a última visita» mantém o seu intervalo próprio. O endpoint continua a exigir limites explícitos com fuso horário.

## Limites e execução

- Até 40 emails por operação.
- Payload até 60 000 caracteres.
- Assunto limitado a 300 caracteres.
- Corpo limitado a 2 000 caracteres.
- O pedido é assíncrono através de `afterResponse`; não existe uma fila durável nem um worker persistente dedicado.
- A lease de estado `pending` de 10 minutos é operacional e não constitui TTL de retenção.
- Snapshots da última visita usam UTC, são cifrados e ficam ligados ao utilizador.

O polling, retry, cache e recuperação após F5 permanecem limitados ao utilizador e ao contexto do resumo. Os logs podem conter apenas metadata técnica, como classe/código de erro, estado HTTP, tentativas, espera, latência e identificadores técnicos. Não devem conter assunto, corpo, prompt, resposta, payload ou dados privados.

A versão interna de cache é `lf-100455-v1.2`. Resumos anteriores não são reutilizados nem restaurados por polling/F5 com as regras novas de seleção e cobertura. Uma leitura de versão antiga devolve 404 e limpa o texto; pedidos novos usam uma chave nova, mantendo o expurgo das versões antigas associado ao lifecycle das respetivas fontes.

## Retenção e expurgo

As tabelas `email_ai_summaries`, `email_ai_summary_sources` e `email_mailbox_visits` são InnoDB e não têm foreign keys. As tabelas legadas relacionadas com processos podem ser MyISAM; a limpeza é explícita na aplicação e não depende de cascades.

`email_ai_summaries` e `email_ai_summary_sources` são derivados dos processos/fontes. Seguem o lifecycle do processo e da fonte: withdrawal, hard delete ou unlink apaga o summary inteiro afetado e todos os seus links. Isto inclui um summary misto que usou a fonte retirada; summaries independentes são preservados.

`email_mailbox_visits` contém apenas `user_id` e `visited_at`, como metadata operacional da própria colaboradora. É classificada na mesma categoria de estado operacional da caixa. Desligar a caixa mantém os dados de processo e o marcador como estão; não há reset novo nem TTL adicional.

Quando uma conta é apagada ou perde elegibilidade, `EmailAiSummary::forgetUser(int)` remove os summaries, links e marcador dessa conta. `MailboxRetention::sweep` chama esse lifecycle mesmo quando a feature flag está desligada. O sweep da mailbox continua a tratar separadamente as linhas de índice sem processo.

Não existe ainda prazo máximo ou compactação para summaries/cache: essa decisão depende de Produto/RGPD. A lease de `pending` não substitui essa decisão.

## Verificação RGPD

O inventário RGPD classifica as três tabelas. A retirada de consentimento chama `EmailAiSummary::purgeProposal` e a verificação efetiva confirma que todos os links e o summary afetado desaparecem, enquanto um summary independente permanece.

Mantém-se o contrato existente de LF-100393 / PR #450: a flag
`PROCESS_EMAIL_AI_SUMMARIES` controla o envio explícito ao modelo e começa em
`false`; acesso, fontes e retirada de consentimento são revalidados antes do
envio e antes da gravação. Esta revisão não acrescenta uma nova política de
consentimento nem equipara a ausência de retirada à aprovação para ativar emails
reais. A validação Azure documentada usou mensagens fictícias e avalia qualidade.

**Bloqueios antes da ativação com emails reais:** confirmar a decisão de
Produto/RGPD aplicável ao envio ao modelo e decidir o prazo máximo/compactação
dos derivados, que continua explicitamente em falta. A lease técnica de 10
minutos não resolve a retenção. Enquanto essas decisões não estiverem
comprovadas, manter a flag desligada. Não foram criados prazos ou requisitos
de assinatura novos nesta ronda.

## Concorrência e ordem de expurgo

O cache derivado é apagado de forma durável antes das operações que podem apagar fontes em MyISAM. Se a operação da fonte falhar depois desse ponto, o cache pode ter desaparecido; isso é intencional e seguro para RGPD. Um resumo pode ser regenerado explicitamente quando as fontes autorizadas e válidas ainda existirem.

`EmailAiSummary::withProcessLocks()` usa `GET_LOCK` no connection scope da base, com nome derivado do processo e da base, timeout de 5 segundos, IDs ordenados numericamente e `RELEASE_LOCK` em `finally`. O lock cobre apenas seleção/escrita/cleanup de metadados; nunca cobre a chamada lenta ao provider. O request do summarizer bloqueia os processos das fontes antes de criar/ligar o summary e revalida o fingerprint. A escrita final volta a obter os processos das fontes e revalida autorização, ownership, consentimento e fingerprint antes de gravar o texto.

O unlink apaga primeiro o summary derivado e só depois entra na transação que altera a fonte. A retirada de consentimento faz o mesmo antes da transação exterior que pode tocar MyISAM. Os dois controllers de eliminação de processos fazem preflight de papel e setor, obtêm o lock do processo, purgam o cache antes de iniciar a transação exterior e mantêm o lifecycle de anexos/fontes existente.

Os locks de processo são adquiridos numa ordem única e libertados mesmo em exceções, reduzindo deadlocks entre pedidos de período, geração e cleanup. Continua a existir o limite operacional de uma única primary MySQL: `GET_LOCK` não coordena writers que usem outra instância/cluster ou outro servidor MySQL. As tabelas novas InnoDB têm rollback transacional; as tabelas legadas MyISAM não oferecem rollback transacional. Por isso uma falha física ou uma interrupção depois de uma mutação MyISAM pode deixar um lifecycle parcial que requer reconciliação operacional; não é apresentada como atomicidade entre engines.

Referência de operação dos locks: [MySQL — Locking Functions](https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html).

Os preflights mantêm as fronteiras de acesso: o endpoint exige elegibilidade para a mailbox, a seleção verifica processos autorizados e visibilidade das fontes, e a leitura do summary exige o utilizador proprietário. A autorização é revalidada antes do provider e antes da escrita final. Os deletes de processo continuam sujeitos aos papéis de eliminação existentes e à validação de que o registo é um processo de crédito.

## Operação e rollback

A migration original cria apenas as três tabelas InnoDB, sem alterar o motor de tabelas existentes nem acrescentar foreign keys. Deve ser aplicada antes de servir a versão nova da aplicação. Confirmar em DEV a disponibilidade de `GET_LOCK`, o motor destas três tabelas e a execução diária de `process-email:sweep-mailboxes`.

Desligar `PROCESS_EMAIL_AI_SUMMARIES` suspende os controlos e novos pedidos de resumos, mantendo schema e lifecycle de cleanup. Para rollback completo, restaurar primeiro a versão anterior da aplicação e só depois reverter esta migration, se necessário e autorizado: o `down()` apaga definitivamente cache, links e marcadores, sem tocar nos emails originais. A mailbox e o sweep desta versão usam as tabelas mesmo com o resumo desligado; não remover o schema mantendo este código ativo.

A validação operacional de qualidade do modelo e execução após resposta em Apache/FastCGI continua pendente em DEV, apenas com a caixa de teste autorizada. Não enviar emails reais nem utilizar caixas de gestoras; respeitar LF-100508 e o encaminhamento de DEV para a caixa de teste. A integração final com F01 depende das revisões dos dois PRs e deve voltar a validar os ficheiros partilhados de RGPD, retenção e provider.

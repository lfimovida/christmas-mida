# LF-100444 — checklist de deploy da retenção de 90 dias

Procedimento preparado para operadores autorizados. Esta checklist não executa
deploy, migrations, schedulers, workers, flags ou comandos contra dados reais.

## Antes da janela

- [ ] Integrar **#643 antes de #589**. Confirmar os SHAs revistos e preservar os
  mecanismos RGPD de fingerprints, inventário, revogação e recuperação do #643.
- [ ] Confirmar os resultados de revisão adversarial do SHA exato a publicar e
  revalidar a integração se `main` ou #643 mudarem.
- [ ] Inventariar engines e tamanhos de `mida_*`. Não converter tabelas nem criar
  foreign keys. Reservar janela para ALTER/backfill, sobretudo em MyISAM, onde DDL
  e alterações de conteúdo não têm rollback transacional.
- [ ] Verificar espaço livre, backups e procedimento de recuperação existente.
  Uma recuperação não pode voltar a expor conteúdo já expurgado ou apagar fences.
- [ ] Confirmar relógios sincronizados entre aplicação e base de dados. O novo
  `retention_started_at` é `DATETIME` UTC e os triggers usam `UTC_TIMESTAMP()`;
  não depende do timezone da sessão SQL. O cutoff usa dias de calendário no fuso
  da aplicação, que deve ser confirmado como `Europe/Lisbon`, e é convertido para
  UTC para comparar memórias. O scheduler tem explicitamente `Europe/Lisbon`.
- [ ] Verificar MySQL/MariaDB, disponibilidade de named locks e ligação
  `mida_lifecycle_gate`, privilégios de ALTER/CREATE/TRIGGER, visibilidade de
  `information_schema.TRIGGERS` para o utilizador do comando e permissões do
  definer dos triggers. Validar também restrições de binlog/replicação aplicáveis
  e persistência do definer após rotação de contas. Outros drivers são recusados.
- [ ] Suspender a execução de `mida:prune-private-history` durante a mudança e
  drenar pedidos/escritores MIDA e workers persistentes antes da migration.
  Não depender apenas de `MIDA_ENABLED=false`: o scheduler corre independentemente
  dessa flag. Não reativar processos antigos durante a janela entre ALTER e
  instalação dos triggers.

## Schema e código

- [ ] Aplicar primeiro as migrations do #643 e as migrations anteriores exigidas
  pelo #589, incluindo planos pendentes e `revoked_receipts`.
- [ ] Aplicar `2026_10_23_100000_add_retention_clock_to_mida_memories` antes de
  servir o novo comando. A sequência é: singleton InnoDB com origem UTC de deploy
  persistida; coluna nullable; triggers de INSERT/UPDATE; backfill apenas de NULL;
  marcador `ready=true`. A migration não elimina nem altera conteúdo/histórico.
- [ ] Confirmar que `mida_memory_retention_state` contém `id=1`, um `deployed_at`
  válido e `ready=true`; confirmar a coluna e ambos os triggers na tabela correta.
  Inspecionar as definições instaladas e o definer, sem remover/recriar triggers
  em funcionamento. Uma falha de permissões deve impedir a conclusão da migration.
- [ ] Validar contagens agregadas: clocks NULL/zero/inválidos, clocks futuros,
  total de memórias e número com origem igual a `deployed_at`. Não exportar valores,
  chaves de memórias, prompts, conteúdo pessoal ou dados de clientes para logs.
- [ ] Confirmar que timestamps genéricos, conteúdo e lifecycle das linhas legadas
  ficaram preservados. Não usar `created_at`, `updated_at` ou `last_used_at` para
  reconstruir a última alteração real do conteúdo.
- [ ] Publicar o código correspondente ao schema e substituir/reiniciar todos
  os workers persistentes pelo release aprovado antes de retomar escritores.
  Os triggers protegem escritores antigos após instalados, incluindo Query
  Builder; não substituem os fences e controlos RGPD do código novo.

**Legado incerto:** os 90 dias começam uma única vez no deploy, usando
`mida_memory_retention_state.deployed_at`. Só uma referência independente já
persistida pode ser preservada como origem comprovável. O schema histórico não
permite distinguir alterações de conteúdo de simples utilizações. Não inventar
datas passadas, apagar o singleton ou preencher clocks com a data de cada execução.

## Primeira execução e ativação posterior

- [ ] Rever `MIDA_CONVERSATION_RETENTION_DAYS`: default 90; configuração explícita
  existente deve ser positiva e válida. Recriar/validar o cache de configuração
  do release. Valores inválidos ou overflow provocam falha sem eliminações.
- [ ] Confirmar cache partilhado adequado a `onOneServer` e `withoutOverlapping`,
  scheduler diário às 03:30 de Lisboa, monitorização de `onFailure` e ausência de
  agendamentos duplicados. Não remover um mutex pertencente a execução ativa.
- [ ] Executar primeiro, apenas na janela autorizada:
  `php artisan mida:prune-private-history --dry-run`.
  O modo conta candidatos sem eliminar, revogar ou renovar relógios.
- [ ] Inspecionar `conversations`, `quarantined_memories`, `failures` e código de
  saída. Confirmar que as origens legadas incertas acabadas de migrar não entram
  prematuramente nos candidatos. Exatamente o limite dos 90 dias é elegível;
  alterações reais posteriores preservam a memória.
- [ ] Investigar anomalias antes da purga efetiva. Um clock inválido/ausente fica
  preservado e é reportado por ID técnico; corrigir apenas com evidência da origem.
  Schema, triggers ou `ready` incompletos fazem o comando falhar antes de qualquer
  eliminação, incluindo conversas.
- [ ] Só após validar contagens, anomalias e release, autorizar operacionalmente
  a primeira purga efetiva e retomar o agendamento. Esta checklist não a autoriza
  nem a executa por si.
- [ ] Monitorizar duração, failures, anomalias e contenção de locks; comparar
  contagens da primeira execução com o dry-run, admitindo alterações legítimas
  entretanto. Confirmar limpeza física e retries, com logs técnicos sanitizados.

## Falhas, reexecução e rollback

- [ ] Se a migration for interrompida, manter purga/escritores suspensos,
  inspecionar o estado e repetir a mesma migration. Não apagar a origem de deploy,
  a coluna ou triggers instalados. O processo retoma o `deployed_at` persistido e
  preserva clocks não NULL; não atribui outros 90 dias a cada tentativa.
- [ ] Se DELETE falhar após revogação, conservar o fence e repetir o comando após
  corrigir a causa. A próxima execução continua elegível; não restaurar lifecycle
  ativo nem conteúdo. Outros donos podem progredir e uma execução repetida não
  deve voltar a eliminar linhas já ausentes.
- [ ] Antes de rollback de aplicação, suspender a purga temporal e drenar
  processos. Manter schema aditivo, clocks, singleton e triggers. O `down()` desta
  migration recusa removê-los enquanto existirem memórias, para não perder a
  origem ou reiniciar o legado. Só instalações vazias admitem rollback do schema.
- [ ] Não executar o comando antigo no código revertido: a versão anterior
  calcula retenção a partir de timestamps genéricos. Preferir correção em frente
  e novo dry-run do release corrigido. Não restaurar bytes expurgados para resolver
  falhas operacionais.
- [ ] Reconfirmar schema, definição dos triggers, clocks, configuração/cache e
  processos do release aprovado antes de retomar escritores e agendamento.

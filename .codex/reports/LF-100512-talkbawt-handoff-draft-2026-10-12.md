# Draft — LF-100512 | Handoff ao agente do André

Registo histórico. A estratégia de publicação e o estado atual estão em [MIDA Meetings — PR #588](../../docs/mida-meetings-pr588-review.md); as recomendações abaixo não constituem instruções atuais.

**Para revisão do Francisco. Não enviado.** Data: 12/10/2026.

A integração da LF-100512 foi assumida pelo Francisco. Fechámos a continuação local das reuniões
para deixar um estado auditável e recuperável antes da prioridade seguinte, LF-100059 — benchmark Fireworks AI.

**Fase 1:** concluída localmente em `b826545a18307679613fe1021ebd8bf947876e73`,
preservando os checkpoints anteriores. PHP 55/55 (480 asserções), contas 8/8, duas conexões
MySQL PASS, worker 63/63, JS afetado/build/sintaxe/Pint/diff PASS. JS global 151/160;
as nove falhas foram reproduzidas no baseline. Existe bundle recuperável da Fase 1.

**Fase 2: PARTIAL; NOT READY para ativação.** Branch `codex/lf-100512-p3-integration`.
Main remota confirmada: `367ab1b1fff2e4600ec10d050846d763b29a5a8e`, já contida na branch;
a integração local de main respondeu Already up to date. Commit de código/testes:
`08e12890e402a7af37a16e1668cf39e303d990a3`.
Checkpoint final recuperável: tag **local** `lf-100512-phase2-2026-10-12`, com bundle e logs sintéticos.
Relatório versionado: `docs/lf-100512-phase2-validation.md`.

Estado consultado dos PRs originais:

- [#587](https://github.com/lfimovida/lf-seguros-web/pull/587): OPEN, MERGEABLE, tip `a1b3887e3`.
- [#588](https://github.com/lfimovida/lf-seguros-web/pull/588): OPEN, CONFLICTING, tip `3ee3e2c75`.
- [#604](https://github.com/lfimovida/lf-seguros-web/pull/604): OPEN, MERGEABLE, tip `fd208e838`.
  Não foi incorporado na branch. Preparámos o diff futuro e teste de ordem
  `processEmail → midaMeetings → myContract`, preservando contrato pós-promoção/read-only/PERSONAL_CARDS.
  As duas configurações de acesso a email e reuniões coexistem: ausência preserva, [] desativa.

Correções comprovadas nesta fase:

- Allowlist de origens de callbacks e hosts de media; DNS validado na ligação efetiva com socket
  fixado aos IPs públicos aprovados, TLS pelo hostname original, redirects recusados e deadlines/limites preservados.
- Purge das cópias reconhecidas por UUID, geração/hash e .part, mesmo sem paths atuais; retry após falha,
  sem retirar a proteção contra callbacks tardios nem alterar 30/90 dias ou atas sem prazo.
- Receipts/arquivos/JSON corrompidos preservados e bloqueados por reunião; outra reunião continua operacional.
  Atas inválidas deixam manifest failed com alerta seguro; falha de publicação conserva original e temporário.
- Testes explícitos para generation null histórica, arquivos antigos, isolamento, corrupção e retenção.

Validação final: **160 PHP / 2.730 asserções PASS; 75 worker PASS; 25 resultados TAP JS afetado PASS;
MyISAM e duas ligações independentes PASS; PHP lint, Pint dos quatro ficheiros próprios, build/manifest e diff PASS.**
Node efetivo nesta fase: 20.17.0 Windows; imagem declarada Node 24 ainda sem validação Linux.
JS global: 150/161, com os **11 ficheiros vermelhos reproduzidos na mesma main**. Dois adicionais
face à Fase 1 são falta de navigator no Node 20; restantes nove são os problemas Windows já documentados.
Pint do inventário legado também falha no seu conteúdo original, sem refactor geral.

Ainda pendente, sem declarar conformidade ou READY para produção:

- Egress operacional de Speech SDK/bot Recall/proxy/DNS e aprovação dos hosts efetivos.
- Prova de eliminação em fornecedores/backup; inventário de órfãos/nomes desconhecidos e retenção de tombstones.
  ACK/ausência não comprovados continuam a bloquear release/TTL; não foi removida essa proteção.
- Mapeamento aprovado de sessões instaladas e rollout/rollback conjunto com generation/ACK.
- Docker/Linux/volumes/UID/Speech/restart/carga e providers reais, exclusivamente após autorização.
- ProjectsTasks/Decisions original continua inacessível nesta sessão. Recuperámos o handoff seq 14
  da thread como contexto não verificado, sem o tratar como aprovação do novo tip.

Precisamos do André para confirmar: CEO pode também controlar todas? SuperAdmin excluído absolutamente
ou só por defeito? Fonte formal da retenção indefinida das atas/previous_minutes e tratamento das
cópias externas/tombstones? Fontes KB/assets aprovadas? Critérios e autorizações para ativar o worker,
rollout histórico, rede e teste real? O relatório separa cada dependência.

Publicação recomendada, **sujeita a GO**: preservar #587/#588/#604 e abrir um PR de correções
com base/dependências explícitas, ou acrescentar commits nos originais só mediante instrução específica.
Pedir duas revisões adversariais Opus sobre o **SHA final exato** publicado, com foco em egress/DNS,
retenção, corrupção, geração/ACK, MyISAM e compatibilidade. Nenhuma aprovação do novo tip foi verificada.
Merge/infra/ativação/reunião real são autorizações separadas, sem janela de versões incompatíveis.

Não houve push, merge remoto, deploy, alteração de DEV/produção/Coolify, migrations partilhadas,
bots reais, chamadas Azure/Recall com credenciais reais ou IMAP. Os PRs originais permanecem intactos.
O relatório também regista um estado Git transitório de #604, de origem não estabelecida,
que desapareceu sem merge concluído; não está no checkpoint.

O exportador KB fica para fase independente. **O próximo trabalho prioritário será LF-100059 — benchmark
Fireworks AI, sem esperar pela ativação das reuniões.** Este texto fica em draft para o Francisco rever.

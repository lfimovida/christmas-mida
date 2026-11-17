# LF-100512/513 — Recall local e configuração do primeiro Zoom

Estado mais recente: [configuração real local](./lf-100512-100513-real-config-2026-10-20.md), com Azure configurada e import seletivo dos providers. As limitações de carregamento/ausência Azure descritas nesta fase são históricas; a autoridade real continua pendente e 423 preservado.

Continuação: [ingress validado offline e proposta de autoridade do piloto](./lf-100512-100513-ingress-pilot-2026-10-20.md). A secção abaixo sobre ausência de binários/templates ainda não validados descreve a fase anterior; a nova fase disponibilizou ferramentas portáteis apenas na pasta ignorada e validou o proxy em loopback, sem abrir túneis.

**Recall autenticada em EU: CONFIGURED. Piloto Zoom real: NO-GO.** Esta continuação atualiza o [fecho V1](./lf-100512-100513-v1-2026-10-20.md) apenas com a validação de leitura autorizada agora e a preparação local. Os handoffs anteriores que dizem não ter havido APIs reais descrevem as fases anteriores: nesta intervenção houve exatamente **um GET autenticado**, sem criação de recursos, bots, reuniões, gravações ou chamadas Azure.

## Configuração e validação Recall

| Item | Estado |
|---|---|
| `RECALL_API_KEY` no `.env` desta worktree | `CONFIGURED` |
| `.env` ignorado pelo Git e não versionado | `CONFIGURED` |
| Endpoint EU usado e chave aceite nessa região | `CONFIGURED` |
| Carregamento seletivo pelo comando local novo | `CONFIGURED` |

A única chamada real foi `GET https://eu-central-1.recall.ai/api/v1/bot/`, com filtro de metadata aleatória que não identifica reuniões existentes: **HTTP 200, 569 ms**. O corpo não foi lido, impresso nem guardado; não foram seguidos links, redirecionamentos ou páginas adicionais. O relatório sanitizado está em `.local-validation/recall-access-2026-10-20.json`: estado, método, endpoint, HTTP status e duração, sem headers, chave ou payload do fornecedor.

O resultado confirma autenticação e acesso a **List Bots** no workspace EU. Não demonstra permissão de criação/início/paragem, quota, saldo, créditos, faturação, disponibilidade Zoom ou funcionamento de webhooks. Não se consultaram outros recursos para o demonstrar, nem se tentou outra região. A documentação explica que os recursos/credenciais são regionais; o 200 no endpoint EU confirma que esta chave funciona em EU. Uma chave independente continua a ter âmbito de workspace: não demonstra, por si só, isolamento de dados ou cobrança face a outras chaves do mesmo workspace. A chave/configuração do protótipo não foi lida nem utilizada.

## Carregamento do `.env`, sem alterar o Laravel

O worker normal (`npm start`) lia apenas `process.env`; não carregava o `.env` Laravel. Esse comportamento de produção mantém-se. Os novos comandos, em `tools/mida-meet`, são:

```powershell
# Usar Node 24; os comandos de check não iniciam servidores nem contactam fornecedores.
npm run check:recall
npm run check:local
# Preparado para utilização futura, depois da configuração/autorização; NÃO executado:
npm run start:local
```

`check:recall` valida presença/configuração, nunca a mostra. O argumento explícito `node scripts/check-local-recall.mjs --verify-read` permite uma única leitura autenticada; já foi executado uma vez, não é necessário repetir agora. Erros, respostas não-200 e redirecionamentos não provocam retry nem exposição de conteúdo.

`start:local` lê **só `RECALL_API_KEY` e `RECALL_BASE`** do `.env` da raiz, antes de importar a configuração ESM. A chave desse ficheiro prevalece sobre uma chave herdada do processo; não há fallback para outra chave. Chaves duplicadas, interpolação não resolvida, whitespace de chave e URLs de região não-EU, credenciais na URL ou caminhos/query inesperados bloqueiam. Tanto a origem EU simples como `/api/v1` são normalizadas para `https://eu-central-1.recall.ai/api/v1`, pois o adaptador acrescenta `/bot/...`.

Não se importam DB, SMTP, IMAP, `NODE_OPTIONS`, `APP_URL` ou restantes segredos Laravel. Azure, bearer e segredo de assinatura terão de ser injetados no processo local pelo caminho autorizado. O launcher fixa apenas o processo do worker em `127.0.0.1:8442`, máximo de uma reunião, `DATA_DIR=.local-validation/pilot-worker`, `ASSETS_DIR=.local-validation/pilot-assets`, IMAP/painel legado/unsigned/HTTP desligados. Não altera o `.env`, credenciais Laravel, volumes ou processos antigos. Não foi iniciado um worker com fornecedores reais.

O check local atual reporta `MISSING` para `MIDA_MEET_WORKER_TOKEN`, `WEBHOOK_SECRET`, `MIDA_AZURE_ENDPOINT`, `MIDA_AZURE_API_KEY`, `MIDA_AZURE_DEPLOYMENT`, `MIDA_SPEECH_KEY`, `PUBLIC_URL`, `MIDA_MEET_CALLBACK_ORIGINS` e `MIDA_MEET_MEDIA_HOSTS`. É o estado **do processo local preparado**, não uma conclusão de que essas configurações não existem no ambiente LF. Não se copiaram essas configurações de outro ambiente.

## HTTPS/WSS — proposta concreta para revisão, sem publicação

Estado de endpoints públicos ativos: `MISSING`. Os executáveis `cloudflared`, `ngrok`, `caddy`, `traefik` e `frp` não foram encontrados; não se instalaram, autenticaram ou iniciaram ferramentas de túnel. Nenhum DNS/hostname foi criado.

Proposta: **um hostname novo e controlado pela LF**, para um túnel nomeado Cloudflare até um Caddy em loopback que encaminha apenas as rotas necessárias. Templates sem segredos, ainda não validados pelos binários ausentes:

- [`Caddyfile.example`](../tools/mida-meet/local-pilot/Caddyfile.example)
- [`cloudflared.yml.example`](../tools/mida-meet/local-pilot/cloudflared.yml.example)

O domínio `mida-pilot.example.invalid` é deliberadamente fictício e deve ser substituído apenas depois da revisão. Não é o domínio do protótipo. O caminho de credenciais do túnel é igualmente um placeholder; credenciais reais ficam fora do Git e não são colocadas no template.

| Percurso | Destino preparado | Exposição/autenticação |
|---|---|---|
| UI Laravel | `127.0.0.1:8440` | Privada, sem túnel; login/policies LF |
| Laravel ↔ worker | `127.0.0.1:8442/api/*` | Privado; bearer do worker, geração e policy |
| `POST /api/mida-meet/{uuid}/{events,state,minutes}` | PHP callbacks `127.0.0.1:8444` | Público só neste percurso; bearer específico da reunião, geração, idempotência e throttle existentes |
| `POST /webhook/recall` | Worker `127.0.0.1:8442` | Público; HMAC com segredo EU `whsec_`, corpo bruto, timestamp ±300 s, replay e ligação ao bot/sid/geração |
| `GET /ws/recall` | Worker | Upgrade WSS; assinatura Recall, replay e vínculo da reunião |
| `GET /avatar`, `/ws/avatar` | Worker | Token específico da reunião e estado permitido; não é API administrativa |
| JS, cinco ficheiros Three.js e dois assets do avatar | Worker | Whitelist exata do template; assets aprovados e verificados pelo worker |
| Tudo o resto, incluindo `/api/meetings`, `/api/kb`, `/`, `/healthz`, login e ficheiros Laravel | Sem upstream público | 404 no proxy |

Configuração proposta **para processos do piloto, não aplicada ao `.env` existente**:

```dotenv
APP_URL=http://127.0.0.1:8440
MIDA_MEET_WORKER_URL=http://127.0.0.1:8442
MIDA_MEET_CALLBACK_ORIGIN=https://mida-pilot.example.invalid
PUBLIC_URL=https://mida-pilot.example.invalid
MIDA_MEET_CALLBACK_ORIGINS=https://mida-pilot.example.invalid
MIDA_MEET_MEDIA_HOSTS=<hosts exatos de download Recall EU a aprovar>
MIDA_STT_LANGUAGE=pt-PT
MIDA_SPEECH_VOICE=pt-PT-RaquelNeural
```

Foi acrescentada a configuração opcional **só de Meetings** `services.mida_meet.callback_origin` / `MIDA_MEET_CALLBACK_ORIGIN`: `WorkerClient::callbackUrl()` usa essa origem HTTPS canónica e rejeita credenciais, query, fragmentos e caminhos. Sem ela, o comportamento anterior não muda. Isto evita que o `url()` Laravel use a origem HTTP da UI privada num pedido web, mesmo quando o operador pensava ter configurado apenas `APP_URL`. Não é necessário publicar a plataforma inteira para resolver os callbacks. Os processos PHP de UI/callbacks/queue terão de partilhar a instalação/APP_KEY/base/storage **isolados do piloto**; o callback server deve poder tratar pedidos enquanto a UI/criação trabalha.

Antes de publicar, rever esta configuração com o operador: hostname/conta/controlo DNS, instalação das ferramentas, validação Caddy e regras de ingress Cloudflare, HTTPS/certificado, WSS e corpo/headers preservados. Desativar qualquer inspeção que retenha corpos, headers ou query tokens, não ativar access logs, não usar challenges interativos de browser nas rotas do fornecedor e não introduzir wildcard de origens ou de hosts de media. O proxy deve negar também os métodos não autorizados.

Riscos materiais a aceitar: os endpoints selecionados passam a ser alcançáveis pela Internet; o fornecedor do túnel passa a transportar áudio/callbacks e pode terminar TLS; o token do avatar está no query string e exige ausência de logs/inspeção e cache; uma interrupção do túnel/WSS não prova paragem no fornecedor. Uma configuração incorreta pode expor rotas administrativas. Os templates e a whitelist reduzem esse risco, mas **nenhum teste HTTPS/WSS público foi realizado**. Não se deve apontar o túnel diretamente para Laravel/worker sem o proxy restritivo, nem iniciar publicação antes da revisão/autorização do utilizador.

## Fonte de autoridade e bloqueio 423

O hook continua `verifyCaptureAuthority({operation, uuid, generation, botId})`. Está ausente de `defaultDeps()` (`tools/mida-meet/lib/meeting.js`); a API real verifica a sua existência antes de lançar o bot e `CaptureControl.trusted()` recusa quando falta. A chave Recall aceite não muda isso. Não foi instalado nenhum mock, flag de desbloqueio, aprovação genérica por cargo ou mecanismo baseado só na checkbox.

A fonte real necessária é um registo de aprovação **do servidor**, ligado à reunião/geração/janela e ao procedimento que a LF aprovar, com responsável, evidência, versão da política/informação, validade, revogação e cobertura de participantes. As declarações/notificações existentes são factos de informação que essa fonte deve verificar; não criam por si só autorização.

Integração posterior exata, depois dessa decisão: um adaptador autenticado do worker consulta essa fonte no servidor em cada `operation`; verifica a identidade do requerente, aprovação e avisos na plataforma, reunião/geração/janela e revogação. Para `join`, devolve admissão operacional só para o piloto fechado, sem captação; para `capture`, devolve a prova completa descrita no handoff de pré-captação (`evidenceHash`, `authorityId`, `policyVersion`, `noticeVersion`, `participantIds`, validade, `admissionsControlled`, `postProcessingAllowed`, bot ligado; opcionalmente identidades estáveis Zoom). Instalar esse adaptador em `defaultDeps()` só após testes com a fonte aprovada. Falta ainda implementar essa ligação: **não é apenas preencher configurações**. Não foi inventado aqui um novo subsistema jurídico ou endpoint de aprovação.

Permanece por demonstrar a correspondência fiável entre Francisco e o participante Zoom **antes** de iniciar. Os eventos Recall de participantes não oferecem nesta preparação uma fonte qualificada antes da gravação. Nome/email do convite não provam identidade; `conf_user_id` só ajuda quando fornecido por uma fonte confiável e com cobertura aprovada. A LF deve definir/demonstrar sala fechada, anfitrião, sala de espera/admissões e exclusão de desconhecidos. Um callback de entrada desconhecida permite parar reativamente, mas não desfaz áudio já recebido pelo fornecedor. Essa barreira não é dispensada por existir apenas um humano. Revogação externa ativa e duração/pós-processamento também dependem do procedimento aprovado.

## Validação local desta intervenção

- **254/254 testes worker PASS** com guard offline: HTTP, WSS assinado simulado, criação sintética, null recording config, início/paragem, gerações, replay, isolamento, participantes, recuperação; oito testes novos de env/probe e um de erros HTTP com segredo refletido fictício.
- **3/3 testes PHP, 15 asserções PASS** para origem de callback canónica, fallback preservado e rejeição de origens inseguras. Não usam `RefreshDatabase`. O runner verificou a base privada `test_lf_seguros`/porta 3416/datadir antes da execução.
- **11/11 grupos do ensaio integrado browser PASS**, com Laravel/queue/worker HTTP e WebSocket reais e fornecedores simulados: criação, informação, entrada sem captação, início/paragem, voz/avatar, transcrição/ata/PDFs/MP3, custos, isolamento, perfis e reinício sem retoma. Não foi repetida a auditoria geral nem a suíte de frontend/build já validada; não há alterações de interface nesta intervenção.
- Pint dos dois ficheiros PHP de comportamento/teste, `php -l` do harness/config e `git diff --check`: PASS.

O ensaio offline foi adaptado para coexistir com o `.env` real sem o mover, ler ou carregar: Laravel recebe uma diretoria de env explicitamente vazia antes do bootstrap; Node apaga chaves herdadas, recusa egress não-loopback e usa fornecedores sintéticos. A chave local é forçada a vazia no processo PHP do ensaio, e essa condição é verificada. A verificação de base privada e recusa de config cache mantêm-se. A evidência V1 anterior foi preservada em `.local-validation/integrated-v1-before-recall-validation`.

Foram removidos corpos de erro Recall/Azure e detalhes brutos de erros STT dos erros que podem chegar aos logs/eventos. O teste HTTP injeta respostas com um segredo **fictício**, preserva o status e comprova que o corpo não entra no erro. O probe nunca imprime erro bruto de rede/fornecedor nem resposta.

Evidência ignorada: `.local-validation/recall-preparation-{worker,callback-origin,integrated,pint}.log`, `recall-access-2026-10-20.json` e `integrated/result.json`/screenshots/receipts sintéticos. No fim, o harness foi encerrado e a base privada parada após verificar o datadir; portas 3416, 8431–8434 e 8440–8444 livres, `mysqld` original da estação preservado. Nenhum servidor real foi iniciado.

## Passos mínimos e roteiro futuro de cinco minutos

1. Utilizador/André reverem e aprovarem **o hostname/túnel/proxy acima antes de o publicar**. Depois, instalar e validar as ferramentas, provisionar os endpoints e provar externamente HTTPS/WSS/assinaturas sem criar bots. Não foi iniciada essa publicação nesta intervenção.
2. Disponibilizar, pelo secret store/caminho autorizado, bearer local Laravel↔worker, segredo de verificação **do mesmo workspace EU**, Azure OpenAI/Speech, hosts de media e assets/base de conhecimento sintética aprovados. Definir a instalação/base/storage/APP_KEY próprios do piloto; não usar a base DEV como destino de testes destrutivos nem o `test_lf_seguros` sujeito a resets como arquivo de um piloto real. Nada disso foi alterado automaticamente.
3. LF aprovar procedimento, evidência, roster/admissões, expiração/revogação/pós-processamento, orçamento/duração e operador de emergência; desenvolvimento ligar o adaptador real à fonte aprovada. Confirmar que `check:local` só apresenta `CONFIGURED` e que os controlos não são confundidos com um GO.
4. Após autorização explícita para o ensaio real, Francisco entra autenticado num Zoom privado novo e fechado. Registar informação/declaração/aviso no perfil e aprovação específica. Admitir um único bot com `recording_config: null`; confirmar ausência de captação/streams e `awaiting_authorization` / `in_call_not_recording`.
5. Só depois da prova server-side válida, pedir início uma vez e exigir `capturing` confirmado. Testar apresentação, voz/perguntas PT-PT e conhecimento sintético, uma decisão e uma tarefa fictícias durante aproximadamente cinco minutos. A gravação é apenas áudio; o avatar é output.
6. Pedir paragem e confirmar no fornecedor; retirar o bot/terminar a sala, sem retoma automática. Se não houver confirmação, executar o procedimento de emergência aprovado para **este bot**, não confiar no indicador local. Aguardar transcrição/ata/decisões/tarefas apenas dentro da autorização de pós-processamento, e consultar ficheiros privados na UI local.
7. Consultar quantidades/tempos por reunião e as cobranças Recall/Azure reais, mantendo montantes desconhecidos como desconhecidos até reconciliação. Confirmar orçamento, retenção e eliminação do conteúdo fictício. Nesta intervenção não há custo de reunião medido, nem prova de que créditos/saldo estão disponíveis.

**Próxima ação recomendada:** rever/aprovar a proposta de ingress e fornecer o segredo de verificação EU/configuração autorizada, em paralelo com a decisão LF sobre a fonte de autoridade/identidade. A autenticação Recall deixou de ser o bloqueio; o primeiro Zoom continua **NO-GO** até os pontos restantes serem concluídos. Protótipo, mailbox, produção e Coolify ficaram intactos; sem commit/push/merge/deploy.

## Referências oficiais

- [List Bots](https://docs.recall.ai/reference/bot_list): GET e filtro de metadata usados pelo probe.
- [Autenticação](https://docs.recall.ai/reference/authentication) e [regiões](https://docs.recall.ai/docs/regions): credenciais/workspace e separação regional.
- [Desenvolvimento local de webhooks](https://docs.recall.ai/docs/local-webhook-development): necessidade de endereço público estável; a proposta aqui mantém uma whitelist própria.
- [Cloudflare Tunnel: configuração/ingress](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/do-more-with-tunnels/local-management/configuration-file/) e [Caddy reverse_proxy](https://caddyserver.com/docs/caddyfile/directives/reverse_proxy): templates para revisão, sem publicação nem qualificação real destas ferramentas.

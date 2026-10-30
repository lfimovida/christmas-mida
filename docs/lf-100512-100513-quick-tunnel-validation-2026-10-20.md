# LF-100512 / LF-100513 — validação pública temporária do ingress

**Resultado final: PASS para ingress com fixtures sintéticas. Túnel e processos temporários encerrados. Primeiro Zoom real continua NO-GO.**

Execução autorizada expressamente por Francisco para a superfície do [plano preparado](./lf-100512-100513-quick-tunnel-2026-10-20.md), sem fornecedores reais. Worktree `lf-meetings-ready-20oct`, alterações anteriores preservadas. Não houve bots Recall, Zoom, gravação, chamadas pagas Recall/Azure, alterações a DEV/produção/Coolify/MariaDB 3306/protótipo/mailbox, commit/push/merge/deploy.

## Hostnames e execuções

| Execução | Hostname atribuído | Resultado |
|---|---|---|
| Primeira | `domain-tears-encountered-laura.trycloudflare.com` | Interrompida ao observar 500 numa rejeição WebSocket cujo resultado esperado era 401; encerramento local e público confirmado |
| Repetição final | `freelance-writings-rotary-hosts.trycloudflare.com` | 6 grupos locais + 7 grupos de validação pelo edge PASS; encerramento local e público confirmado |

Cada hostname foi validado como um nome exato de Quick Tunnel antes de iniciar as fixtures/proxy. Cada Caddyfile foi gerado e validado para o hostname dessa execução; não houve wildcard, hostname LF, DNS configurado pelo operador nem reaproveitamento de outro túnel. O proxy esteve fechado enquanto se obtinha o hostname.

Caddy 2.11.7 e cloudflared 2026.10.2 portáteis, com hashes previamente verificados contra releases oficiais e novamente verificados pelo controlador. Configuração vazia explícita, perfil e ambiente dos filhos isolados; nenhum segredo LF entrou no processo de fixtures. Caddy apenas `127.0.0.1:8443`, callbacks sintéticos em 8444 e worker sintético em 8442. MariaDB/UI existentes ficaram fora do túnel.

## Resultados por teste da repetição final

| Verificação | Resultado observado |
|---|---|
| HTTPS/certificado | PASS: pedidos HTTPS com validação normal da cadeia e hostname, `rejectUnauthorized=true` e socket TLS autorizado; sem exceções de certificado |
| Host, métodos e paths | PASS: hostname errado recusado em loopback; proxy configurado para o único host atribuído; métodos não autorizados devolvem 404 |
| UI/login/admin/API/storage/health públicos | PASS: `/`, `/iniciar-sessao`, `/admin/definicoes-gerais`, `/api/meetings`, `/api/kb/reload`, `/healthz`, `/up`, `/.env`, `/storage/private`, manifest privado e POST administrativo recusados com 404 |
| Oito recursos estáticos autorizados | PASS: oito respostas 200, com GLB/PNG estritamente sintéticos e módulos Three instalados/verificados pelo mecanismo de assets |
| Avatar HTTP | PASS: token sintético válido 200; token inválido 403 |
| HMAC Recall HTTP | PASS: assinatura sintética sobre corpo bruto preservado recebe 200; corpo alterado, assinatura ausente e timestamp expirado recebem 401 |
| Replay HTTP | PASS: repetição exata recebe ACK 200 sem segundo dispatch; contagem de dispatches confirma uma entrega por probe |
| Reunião/bot/geração | PASS: geração incorreta e bot estranho recebem 400 no webhook; não são associados à sessão sintética |
| Três callbacks | PASS: eventos/state/minutes chegam ao recetor sintético, com bearer/geração/UUID/delivery; válidos 200, duplicados 409, sem bearer 401, geração errada 409 e GET 404 |
| WSS avatar | PASS: upgrade válido 101; token inválido 401 |
| WSS Recall | PASS: upgrade HMAC válido 101; replay, assinatura ausente e geração errada recebem 401. Não se enviaram frames de áudio/vídeo |
| Autenticação da API worker | PASS em loopback privado: sem bearer 401. A API não ficou pública |
| Bloqueio de captação | PASS em loopback privado: `423/provider_pre_capture_unverified`, sem adaptador de autoridade real e sem chamada de início; a API pública continua 404 |
| Fornecedores/dados | PASS: chamadas Recall/Azure reais zero; DB real não usada pelo ensaio. O único create da fixture corresponde a um objeto em memória do fornecedor falso, sem ligação à Recall; starts da fixture zero |

Os sete grupos da fase pública incluem a revalidação do bearer/423 na **API privada**; esses endpoints não foram expostos para obter um 423 público. O recetor de callbacks é uma fixture HTTP, não uma execução do controller Laravel real. Não se demonstra aqui entrega de eventos pela conta Recall, validade do segredo real, STT/TTS/LLM, identidade Zoom ou autorização LF.

## Falha encontrada e correção

A primeira execução terminou no grupo WebSocket com HTTP 500 em vez de 401. A tentativa foi encerrada imediatamente e a evidência preservada; não se aceitou o 500 como prova de autenticação correta.

O handler de recusa fazia `socket.write(...)` seguido imediatamente de `socket.destroy()`. Foi alterado para `socket.end(...)` com `Content-Length: 0` e `Cache-Control: no-store`, de modo a terminar uma resposta HTTP completa antes do fecho. **A decisão de autenticação, as assinaturas, os tokens, os estados e o bloqueio 423 não mudaram.** Um novo teste de socket bruto confirma 401 completo, sem cache e EOF ordenado para ambas as rotas WS. Após essa correção, a repetição pelo edge devolveu os 401 esperados e passou integralmente.

Foi acrescentada também confirmação pública após shutdown ao controlador, além da verificação de PIDs/portas. Erros e resultados são sanitizados; não foram guardados logs brutos Cloudflare, corpos ou URLs com tokens.

Regressão final focada: **17/17 PASS** — websocket-rejection, pilot-ingress, capture-api e phase1, com guard offline e fornecedores simulados. Inclui assinatura/replay/geração, criação controlada nula, início único simulado e rejeição de autoridade HTTP forjada. `git diff --check`: PASS. Não se repetiram suites gerais nem migrations.

## Encerramento confirmado

Na repetição final, o controlador encerrou os seus filhos cloudflared/Caddy/fixtures, marcou `active=false` e confirmou portas **8442, 8443, 8444 e 8445 livres**. Verificação pública após o fecho:

| Probe com cache-busting quando aplicável | Estado final |
|---|---|
| GET `/static/avatar.js` | HTTP 502; conteúdo da fixture já indisponível |
| POST `/webhook/recall` | HTTP 530; túnel indisponível |
| Upgrade WSS `/ws/recall` | HTTP 530; sem upgrade |

Na primeira execução, os mesmos probes de encerramento também passaram com 502/530/530. O TLS do edge pode continuar a responder; isso não representa um túnel ativo. Nenhuma rota do piloto ficou a servir após o fecho.

Instâncias existentes preservadas: serviço MariaDB 3306 PID 6520; piloto 3310 PID 17480; UI DARK 8440 PID 35952. Apenas as três portas preexistentes continuam a escutar. Não foi iniciado worker real nem listener Laravel de callbacks.

## Estado das quatro variáveis no fim

| Variável | Durante a repetição autorizada | Estado efetivo após encerrar |
|---|---|---|
| PUBLIC_URL | `https://freelance-writings-rotary-hosts.trycloudflare.com` | Inativa; check do piloto reporta MISSING |
| MIDA_MEET_CALLBACK_ORIGIN | Mesma origem real | Inativa; check reporta MISSING |
| MIDA_MEET_CALLBACK_ORIGINS | Mesma origem real única | Inativa; check reporta MISSING |
| MIDA_MEET_MEDIA_HOSTS | Não utilizada pelas fixtures | MISSING; sem hosts inventados/wildcard |

As três origens foram configuradas temporariamente no perfil do controlador e mantidas como evidência em `.local-validation/pilot-ingress/runtime.json`, **`active:false`**. O wrapper recusa utilizá-las como ingress ativo. Um Quick Tunnel novo terá outro hostname; não reutilizar esta origem encerrada nem escrever estes valores no `.env` original.

Token Laravel/worker, `WEBHOOK_SECRET` e configurações Recall/Azure continuam CONFIGURED estruturalmente por DPAPI/loader seletivo. Nenhum segredo foi rodado ou validado por uma chamada real nesta intervenção. A verificação local dos sete logs do piloto/recovery não encontrou os segredos gerados nem o hash administrativo; nenhum log bruto novo foi criado pelo túnel.

## Evidência e próxima ação

Evidência ignorada pelo Git:

- `.local-validation/pilot-ingress/runs/c892ae0e-0a00-4cb8-b7ef-69ccff3c9c66/{result,shutdown}.json`: primeira tentativa, falha e fecho preservados.
- `.local-validation/pilot-ingress/runs/15de12d6-cd41-445f-af42-9608cc63623f/{result,shutdown}.json`: repetição PASS e confirmação pública de encerramento.
- Caddyfile de cada execução, `active.json` e `runtime.json`; sem segredo real.

**Próxima ação mínima:** obter confirmação/evidência autorizada dos hosts exatos de download de MP3/transcript do workspace Recall EU e aprovar a allowlist, sem recorrer ao protótipo ou criar gravações para a descobrir. Isso permite completar o perfil do worker. O ingress temporário deverá ser reaberto numa janela posterior autorizada, com hostname novo.

O primeiro Zoom continua dependente de fonte real de `verifyCaptureAuthority`, identidade/elenco/admissões verificáveis antes da captação, revogação ativa/TTL, assets/KB aprovados, orçamento e GO específico LF. **A validação de transporte não concede entrada do bot nem autorização de captação.**

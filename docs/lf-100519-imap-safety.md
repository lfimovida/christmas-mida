# LF-100519 — segurança IMAP do mida-meet

## Confirmação para o Ricardo

**A caixa instalada não foi confirmada.** Não foram estabelecidas ligações externas nem executadas
autenticações. Nenhuma credencial foi revelada ou copiada.

| Elemento | Comprovado localmente | Configuração instalada |
| --- | --- | --- |
| Host | `MIDA_IMAP_HOST` ausente no ambiente desta sessão e nos ficheiros env locais examinados; sem default no worker | Não acessível localmente |
| Utilizador/caixa | `MIDA_IMAP_USER` ausente; sem default no worker | Não acessível localmente |
| Password | Variável ausente no ambiente desta sessão; valor nunca impresso | Não lida |
| `mida@lfimovida.pt` | Comentário, texto do antigo painel e fixtures indicavam esta caixa; não selecionavam a conta IMAP | Não comprovado que seja esta caixa |
| `testes.site` | Não encontrada uma configuração desta caixa para o worker | Não comprovado que seja esta caixa |
| Porta/TLS | `MIDA_IMAP_PORT`, default `993`; `secure: true` | Não verificada |
| Polling | `MIDA_MEET_INVITES` ausente nesta sessão, false por omissão; agendamento original a cada 60 s quando explicitamente habilitado | Estado do container não inspecionado |

Foram examinados apenas o ambiente local e ficheiros env na raiz do repositório, na worktree ativa do
worker e nos diretórios locais `tools/mida-meet` dos checkpoints LF-100505/LF-100512. O código não carrega
dotenv: recebe as variáveis do processo/container. `deploy.sh` refere `/opt/mida-meet/.env`, inexistente
neste ambiente local; a app Coolify pode ter configuração própria. O host `mail.lfimovida.pt` presente na
configuração Laravel `process_email` não é um default do worker e não prova o host desta caixa.

Variáveis relevantes: `MIDA_MEET_INVITES`, `MIDA_IMAP_HOST`, `MIDA_IMAP_PORT`, `MIDA_IMAP_USER`,
`MIDA_IMAP_PASSWORD`, `MIDA_INVITE_ALLOWLIST`, `DATA_DIR` e, para o painel antigo, `MIDA_MEET_LEGACY_ADMIN`.
Esta branch deixa IMAP desligado por omissão e força `MIDA_MEET_INVITES=0` no script antigo de deploy;
nenhum container ou configuração instalada foi alterado.

## Isolamento e referências

- Branch: `codex/lf-100519-imap-safety`.
- Worktree exclusiva: `C:/Users/franc/Documents/GitHub/lf-100519-imap-safety`.
- Baseline local: `dc2592366`, último checkpoint commitado observado na worktree do worker. Herda os
  checkpoints de recuperação/usage e o motor sintético financeiro já commitado, mas nenhuma das
  alterações não commitadas em desenvolvimento pela outra sessão.
- A worktree `lf-100505-meetings-p0-15oct`, incluindo painel financeiro, KB e assets em curso, não foi
  alterada por esta sessão. Não houve integração, modificação de PRs #587/#588, push, PR, merge ou deploy.
- O PR #608 e `MailLoginGuard` não estavam disponíveis nas referências Git locais examinadas. A ref
  local `origin/claude/LF-100506-email-resiliente` também não contém essa classe. Não foi efetuado fetch
  ou acesso ao GitHub devido à restrição de ligações externas. **A comparação direta com #608/MailLoginGuard
  fica pendente**; esta entrega não a declara realizada.
- Foi inspecionado o despacho AUTH da dependência já instalada e fixada `imapflow@2.2.10`, usado como
  referência concreta para selecionar apenas `LOGIN` e observar o momento em que começa a autenticação.

## Correção

`ImapLoginGuard` mantém estado separado do snapshot visual `invites.json`. Usa fingerprints HMAC-SHA256
com chave aleatória privada persistida no mesmo volume; não guarda passwords nem hashes simples da
password. Host, user, porta, flags e restart não alteram o fingerprint. Só uma password efetivamente
diferente permite outra tentativa após recusa; passwords anteriormente recusadas continuam bloqueadas.

Antes de abrir uma ligação é persistido um resultado incerto. A primeira recusa, incluindo
`[UNAVAILABLE]`, suspende o polling; perda de ligação/timeout durante AUTH e erros desconhecidos também
suspendem. Os estados antigos com recusas ou erros são migrados conservadoramente. Uma falha de storage
impede a tentativa ou mantém o bloqueio e o lock, sem depender de gravar a exceção final.

Falhas de ligação identificáveis anteriores a AUTH (ou depois de autenticação comprovadamente bem
sucedida) têm backoff persistente de 5, 15, 30, 60 minutos, depois uma hora. Trocar a password não contorna
esse prazo. Um polling bem sucedido limpa o backoff e mantém um intervalo partilhado mínimo de um minuto.

Uma diretoria de lock exclusiva no volume protege todo o polling entre processos. Locks não expiram nem
são roubados automaticamente. O poller fixa `LOGIN` sobre TLS e recusa localmente um segundo despacho
`LOGIN`/`AUTHENTICATE`. Os logs registam apenas host, motivo fixo e próxima tentativa; mensagens e comandos
do servidor, passwords, utilizadores e fingerprints não são registados. O painel mostra o estado seguro;
o endpoint antigo «Retomar» passa a responder 409 sem limpar o bloqueio.

Ficheiros da alteração: `tools/mida-meet/lib/imap-login-guard.js`, `lib/invites.js`, `lib/admin.js`,
`lib/legacy-admin.js`, `Dockerfile`, `deploy.sh`, `README.md`, `test/imap-login-guard.test.mjs`,
`test-support/imap-guard-child.mjs` e este relatório. Sem alterações Laravel, migrations, ferramentas MIDA
de dados de processos, dependências ou lockfile.

## Validação offline

Dependências instaladas exclusivamente da cache:

```text
rtk proxy npm ci --offline --ignore-scripts --no-audit --no-fund
```

Executados testes focados com fakes IMAP, relógio controlado, IO com falhas e processos independentes;
também o método real de seleção AUTH do ImapFlow, com despacho de protocolo substituído por fake.
Cobertura: recusas NO/BAD/authenticationFailed, `[UNAVAILABLE]` antes de AUTH, resets/timeouts ambíguos,
restart normal e saída abrupta, mudança efetiva de password, tentativas de alterar host/user/porta/flags,
reutilização de passwords recusadas, concorrência, backoff e sucesso, migração antiga, erros de leitura,
abertura/escrita/fsync/rename/unlock, corrupção/perda de ficheiros, troca de chave e ausência de segundo AUTH.
Verificado também que o botão/endpoint «Retomar» não desbloqueia e que ticks aceitam uma password alterada
apesar do snapshot visual parado.

Comandos principais, no diretório `tools/mida-meet`:

```powershell
$env:NODE_OPTIONS='--import ./test-support/offline-guard.mjs'
rtk proxy node --test test/imap-login-guard.test.mjs test/invites.test.mjs
# Suite completa: os ficheiros test/*.test.mjs e test/replay.mjs foram enumerados localmente
# e passados a node --test --test-concurrency=1 --test-timeout=30000.
```

O preload limpa credenciais de providers e impede TCP/DNS não loopback e UDP; é herdado pelos
subprocessos. Só os servidores locais de teste da suite existente usam sockets. Nenhuma ligação a email,
Recall ou Azure foi efetuada. `node --check` dos dois módulos principais e `git diff --check` passaram.

| Execução | Resultado |
| --- | --- |
| Focados finais: guard/poller/seleção AUTH + parsing de convites | **39/39 PASS** (28 de segurança + 11 existentes) |
| Suite completa em série, antes do último teste acrescentado | 177/177 PASS |
| Suite completa final em série | **177 PASS / 1 FAIL**, 178 testes, zero skips |
| Replay final executado isoladamente | 1/1 PASS |
| API executada isoladamente | 8/8 PASS |
| Suite completa do checkpoint original `dc2592366`, arquivado localmente, com os mesmos packages | 150/150 PASS |
| Sintaxe dos módulos principais e diff whitespace | PASS |

A falha da suite final foi `two concurrent synthetic meetings do not cross-talk`, em `test/replay.mjs:34`:
comparação `assert.notEqual(ma.recognizer, mb.recognizer)` encontrou ambos `null` depois de fechar os
websockets. O ficheiro é idêntico ao checkpoint original e passou isoladamente; a baseline também passou.
**A causa/intermitência não foi resolvida nem se declara a suite final totalmente verde.** A primeira
execução ampla, paralela, teve ainda três falhas; os testes API passaram isoladamente posteriormente.
Não foram alterados os testes existentes ou a implementação de reuniões para esconder estas falhas.

Logs locais fora dos commits: `.local-validation/worker-offline.log`,
`.local-validation/worker-offline-final.log` e `.local-validation/baseline-offline.log`.

## Reativação futura e integração

1. Confirmar host, caixa e flag **instalados**, com leitura autorizada apenas das variáveis não secretas.
   Confirmar a situação do bloqueio do IP com o responsável de email, sem tentativas exploratórias.
2. Rever #608/MailLoginGuard quando existir cópia disponível. Após recusa, provisionar uma password
   efetivamente alterada e validada pelo responsável; não existe «Retomar» para a mesma password.
3. Preservar key/JSON/lock no mesmo `DATA_DIR` persistente, com ownership do utilizador `node`, permissões
   privadas e capacidade de escrita/fsync/rename/mkdir exclusivo. Não apagar ou reinicializar o guard.
4. Usar uma réplica. Qualquer processo concorrente deve partilhar o mesmo volume. Volumes independentes
   ou outra aplicação no mesmo IP não são coordenados por este guard. Validar a semântica do filesystem
   Linux/volume em DEV antes de ativar; esta sessão só executou testes offline em Windows/Node 20.17.0.
5. Para recuperar um lock órfão, desligar IMAP, parar **todos** os pollers, verificar volume e par key/JSON
   e só depois remover a diretoria de lock vazia. O estado de recusa/incerteza continua bloqueado.
6. Reativação exige decisão operacional explícita posterior. A implementação não fornece essa autorização
   e não altera o ambiente instalado. Manter `MIDA_MEET_INVITES=0` entretanto.
7. Quando a outra sessão terminar, criar um novo ponto de integração sobre a sua baseline final e aplicar
   apenas o commit LF-100519 (cherry-pick/revisão humana, sem merge automático desta branch). Reconciliar
   particularmente README e qualquer evolução do poller/admin/deploy, mantendo KB/assets/finance intactos.
   Repetir estes testes offline sobre o resultado e só depois decidir integração/rollout. Se ImapFlow mudar,
   rever o uso do método interno `run` e os testes de seleção/ausência de segundo AUTH.

Limites: mailbox/container instalado e PR #608/MailLoginGuard não confirmados; sem testes de hardware,
volume Linux, serviços reais ou PHPUnit/BD. A instalação offline avisou de requisitos de Node superiores
ao Node 20.17.0 local em dependências já existentes; a imagem continua em Node 24, sem build nesta sessão.

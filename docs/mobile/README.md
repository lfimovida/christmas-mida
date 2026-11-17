# App móvel do Grupo L&F (Android e iOS)

A app é um invólucro .NET MAUI da plataforma: abre `https://lfimovida.pt` num
web view, com o nome «Grupo L&F», o ícone e o ecrã inicial da L&F. A base é a
app do TheCalendar, com as regras de navegação, os uploads, a câmara e os
downloads refeitos para a plataforma da L&F. Cards: LF-1387 (Android), LF-1388
(iOS), LF-100395 (CI/CD).

O pipeline (Azure DevOps) compila, assina e publica: Android (AAB → Google
Play, testes internos) e iOS (IPA → TestFlight). A promoção para as lojas é
manual e precisa de aprovação. **Nenhuma chave está no repositório**: estão na
Library do Azure DevOps (projeto LFSeguros), como descrito abaixo.

## Contas das lojas

A L&F ainda não tem contas nas lojas, por isso, **por agora, as duas são da
Outsmartis** (decisão do André, 2026-10-05). Nada no código depende da conta:
mudar de conta mexe só na Library e em parâmetros.

| | Conta | Credenciais do pipeline |
|---|---|---|
| **Android** | Google Play da **Outsmartis** (conta `4792244074706227949`), app «Grupo L&F» `pt.lfimovida.app` (id na consola `4975569476955836279`), português (Portugal), gratuita, com **Play App Signing** (chave de assinatura gerada pela Google) | A conta de serviço `conductore-ci@api-4792244074706227949-443235.iam.gserviceaccount.com` tem, só nesta app, *Lançar apps para faixas de teste* e *Gerir faixas de teste* (sem produção): ficheiro seguro `outsmartis-play-sa.json`. A **chave de upload** foi gerada pela Outsmartis e o original está com o André (PKCS12, alias `lfimovida`, SHA-256 `AF:AB:A8:3A:…:AB:03:74`): ficheiro seguro `lfimovida-upload.keystore`. |
| **iOS** | Equipa Apple da **Outsmartis** (Team ID `LXZB233LK4`), App ID `pt.lfimovida.app` com Associated Domains e Push Notifications, registo na App Store Connect «Grupo L&F» `6819230626` (SKU `lfimovida-ios`) | Chave da API App Store Connect `456GDLVH37`, certificado Apple Distribution da equipa `TV2PJ9JQ65` (ficheiro seguro `outsmartis-apple-distribution.p12`) e o perfil `lfimovida-appstore.mobileprovision`. Na App Store o vendedor aparece como Outsmartis. |

Sem a autorização de produção na Play, o stage *Promote_Android* para
`production` falha com 403: a promoção para produção faz-se na Play Console
(ou dá-se essa autorização à conta de serviço quando for altura).

**Passar as apps para contas da L&F** (mais tarde): por transferência da app,
que mantém o pacote / bundle ID, os utilizadores e as avaliações.

- **Android**: transferência da app entre contas de programador da Google
  Play (Play Console → pedido de transferência, com o id da transação de
  registo das duas contas). A chave de upload continua a ser a mesma (vai
  com o keystore) e a de assinatura fica na Google, por isso o
  `assetlinks.json` e o `androidUploadCertSha256` não mudam. Depois, a L&F
  convida uma conta de serviço sua (ou a da Outsmartis, e nada muda). Com
  uma conta de serviço da L&F: correr o `setup-ado-library.sh` com
  `--play-sa <.json> --play-sa-secure-name lfimovida-play-sa.json` e pôr em
  `mobile/azure-pipelines.yml` `playServiceAccountSecureFile:
  lfimovida-play-sa.json`.
- **iOS**:
  1. Na conta da L&F: certificado Apple Distribution, chave da API (papel App
     Manager) e transferência da app (App Store Connect → App → App
     Information → *Transfer App*; o bundle ID passa com ela). Depois, um
     perfil App Store novo nessa conta (Associated Domains e Push
     Notifications ligados no App ID) e uma chave APNs nova para o OneSignal.
  2. Correr o `setup-ado-library.sh` com as credenciais da L&F:
     `--team-id <TEAM> --asc-key-id … --asc-issuer-id … --asc-key-file <.p8>
     --p12 <.p12> --p12-password-file … --p12-secure-name
     lfimovida-apple-distribution.p12 --profile <perfil novo>
     --replace-secure-files` (o perfil substitui o atual com o mesmo nome).
  3. Em `mobile/azure-pipelines.yml`, acrescentar
     `appleCertificateSecureFile: lfimovida-apple-distribution.p12`.
  4. Em `public/.well-known/apple-app-site-association`, trocar `LXZB233LK4`
     pelo Team ID da L&F.

  Atenção: o grupo `MobileSigning` tem um só conjunto de variáveis Apple
  (`APPLE_TEAM_ID`, `ASC_*`, `APPLE_DIST_P12_PASSWORD`) para o projeto
  LFSeguros; o passo 2 substitui-as, por isso os passos 2 a 4 fazem-se
  juntos.

## O que falta fazer, por quem

A ordem conta. Os originais das chaves (keystore e palavras-passe) ficam no
cofre humano (KeePass) da equipa, além do Azure DevOps: nunca no
repositório, nunca em chat, nunca no cofre dos agentes. Um keystore Android
perdido não se recupera (com Play App Signing a Google pode repor a chave de
upload, mas é um processo manual de dias).

### Feito (Outsmartis, até 2026-10-05)

- [x] **Google Play**: app «Grupo L&F» `pt.lfimovida.app` criada na conta da
  Outsmartis, Play App Signing ligado (chave gerada pela Google).
- [x] **Chave de upload** Android gerada (PKCS12, alias `lfimovida`); o
  original está com o André. SHA-256 em `androidUploadCertSha256` e no
  `assetlinks.json`, com o da chave de assinatura da app.
- [x] **Primeiro release à mão** (a API da Play não cria o primeiro): versão
  1.0.0, versionCode **100**, em **Teste interno**, lista de testadores
  «Internal Outsmartis». Compilado no development-central a partir do commit
  `6a635c831`, porque o pipeline ainda não pode correr (falta A).
- [x] **Conta de serviço** convidada só para esta app, com *Lançar apps para
  faixas de teste* e *Gerir faixas de teste* (sem produção).
- [x] **Apple**: App ID `pt.lfimovida.app` com Associated Domains, perfil
  `lfimovida-appstore.mobileprovision`, registo na App Store Connect «Grupo
  L&F» `6819230626` (SKU `lfimovida-ios`), grupo interno do TestFlight
  «Equipa».

### A. Ligação GitHub → Azure DevOps (quem administra o GitHub da L&F e o projeto LFSeguros)

- [ ] **Service connection** `github-lfimovida` no projeto **LFSeguros**:
  Project settings → Service connections → New → **GitHub**, por GitHub App
  ou OAuth, com acesso ao repositório `lfimovida/lf-seguros-web`. Precisa de
  um administrador da organização `lfimovida` no GitHub para autorizar;
  ninguém do lado da Outsmartis a consegue criar com um PAT. Só serve para o
  Azure DevOps ler o código; o GitHub Actions não é usado (nesta conta todas
  as execuções acabam em `startup_failure`).

### B. Azure DevOps (projeto **LFSeguros**), depois de A

- [ ] **Pipeline**: Pipelines → New pipeline → GitHub (YAML) → service
  connection `github-lfimovida` → `lfimovida/lf-seguros-web` → *Existing
  Azure Pipelines YAML file* → branch `main`, **`/mobile/azure-pipelines.yml`**
  → *Save* (não correr). Nome: **`LF Mobile - Release`**. O YAML tem
  `trigger: none` e `pr: none`: só corre quando alguém o lança.
- [ ] **Acesso ao template**: o pipeline usa `pipelines/mobile/maui-app.yml`
  do repositório Outsmartis.Core. Dar **Read** a *LFSeguros Build Service
  (outsmartis)* nesse repositório (o script autoriza o pipeline a usá-lo, mas
  não dá permissões). Se *Limit job authorization scope to current project*
  estiver ligado no LFSeguros, o checkout do template falha; desligá-lo alarga
  o token de **todos** os pipelines do LFSeguros, por isso tentar primeiro só
  o Read. Enquanto o template não estiver no `main` do Outsmartis.Core, o
  YAML aponta para o branch `claude/mobile-ci`; passar para `refs/heads/main`
  (ou uma tag) antes do primeiro envio para produção.
- [ ] **Library**, com o script (precisa do id do pipeline; primeiro
  `--dry-run`, e o OK do André, que tem o keystore):
  ```sh
  /root/secrets/mobile-ci/setup-ado-library.sh --project LFSeguros --app lfimovida \
    --pipeline-id <id> --approver <e-mail de quem aprova> \
    --keystore <lfimovida-upload.keystore> --key-alias lfimovida \
    --keystore-password-file <ficheiro 0600> [--key-password-file <ficheiro>] --dry-run
  ```
  Sem opções de contas, usa as da Outsmartis (equipa `LXZB233LK4`, conta de
  serviço da Play), que é o decidido. Cria:
  - grupo de variáveis **`MobileSigning`**: `APPLE_TEAM_ID`,
    `APPLE_DIST_P12_PASSWORD`, `ASC_KEY_ID`, `ASC_ISSUER_ID`,
    `ASC_KEY_P8_BASE64`, `ANDROID_KEY_ALIAS` (`lfimovida`),
    `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_PASSWORD`;
  - ficheiros seguros **`outsmartis-apple-distribution.p12`**,
    **`lfimovida-appstore.mobileprovision`**, **`lfimovida-upload.keystore`**,
    **`outsmartis-play-sa.json`**;
  - environment **`lfimovida-store`** com aprovação;
  - as autorizações do pipeline para tudo isto e para o repositório
    Outsmartis.Core (sem elas o primeiro run fica parado sem erro).

  O PAT tem de ter os scopes Secure Files e Environment (o `claude-ado` não
  os tinha a 2026-09-27; ver `--help`).
- [ ] **Passos manuais na interface do Azure DevOps** (o script não os faz):
  - environment **`lfimovida-store-teste`** (sem recursos), com *Approvals
    and checks* → + **Branch control**, *Allowed branches*
    `refs/heads/__nunca__`: a verificação nunca passa, e é para lá que vão os
    stages de promoção de um build de teste (`webAppUrl` ≠
    `https://lfimovida.pt`). **Criar antes do primeiro run de teste**: o Azure
    DevOps cria sozinho um environment que falte, sem verificação nenhuma.
  - **Só o `main` chega às chaves**: *Approvals and checks* → + **Branch
    control**, *Allowed branches* `refs/heads/main`, no grupo `MobileSigning`,
    nos quatro ficheiros seguros e no environment `lfimovida-store` (e
    *Verify branch protection* se o Azure DevOps o aceitar para um repositório
    GitHub; senão, proteger o `main` no GitHub). As autorizações do Azure
    DevOps são por pipeline, não por branch: sem isto, quem pode fazer push
    de um branch e lançar o pipeline nele podia mudar o YAML e ler o keystore
    ou as chaves da Apple e da Play da Outsmartis. Os builds de teste também
    saem do `main`: o que muda é só `webAppUrl`.
  - na aprovação de `lfimovida-store`, desligar *Allow approvers to approve
    their own runs*.

### C. Lojas: fichas e formulários

- [ ] **Export compliance** (App Store Connect): a app só usa HTTPS e a
  cifra do próprio iOS (isenta); o `Info.plist` já declara
  `ITSAppUsesNonExemptEncryption = false`. Responder igual; se a resposta
  for outra, mudar o `Info.plist`.
- [ ] **TestFlight para a L&F**: os testadores internos («Equipa») têm de ser
  utilizadores da App Store Connect da Outsmartis; para pessoas da L&F sem
  conta, um grupo externo («L&F»), que passa pela revisão beta da Apple no
  primeiro build. Na Play, juntar os e-mails da L&F a uma lista de
  testadores do teste interno.
- [ ] **Fichas das lojas e formulários** (preenchidos pela Outsmartis, com
  textos e imagens da L&F / Ivo): descrição, capturas, ícone 512×512
  (`mobile/LFImovida.Mobile/Resources/AppIcon/`), política de privacidade
  `https://lfimovida.pt/politica-privacidade`, Segurança dos dados,
  classificação de conteúdo, público-alvo. Uma **conta de demonstração**
  (da L&F): a app só funciona com login e as revisões da Google e da Apple
  precisam de entrar.

### D. Primeiros runs do pipeline (Outsmartis, com a L&F a testar)

1. `publish` desligado, `platforms: both`: prova a compilação, a assinatura
   (o AAB tem de sair com a chave de upload registada) e as verificações dos
   pacotes. É a primeira compilação iOS.
2. `publish` ligado: o build vai para o teste interno da Play com
   `playReleaseStatus: completed` (o valor por omissão; o primeiro release
   já foi lançado à mão, por isso a Play aceita releases completos) e para o
   TestFlight. `draft` continua disponível para deixar o release em
   rascunho na Play Console. Cada build tem de passar o versionCode 100 do
   release feito à mão; o `Build.BuildId` já o passa.
3. O build aparece no TestFlight depois de a Apple o processar (5 a 30 min).

## Ficheiros do site (deep links)

Este PR publica em `public/.well-known/`:

- `apple-app-site-association` (iOS Universal Links): **preenchido** com
  `LXZB233LK4.pt.lfimovida.app` (equipa Apple da Outsmartis). Se o iOS
  passar para uma conta da L&F, trocar o Team ID.
- `assetlinks.json` (Android App Links): **preenchido** com dois SHA-256: o
  da **chave de assinatura da app** da Play
  (`CA:21:5B:5F:…:2D:1D:F9`, Play Console → Integridade da app → Assinatura
  de apps), que é o certificado das apps instaladas pela Play, e o da
  **chave de upload** (`AF:AB:A8:3A:…:AB:03:74`), para builds instalados
  fora da Play (artefactos do pipeline). Uma transferência da app para a
  conta da L&F não os muda.

O `.htaccess` da mesma pasta serve o ficheiro da Apple como
`application/json`, como o iOS exige. Depois do deploy, confirmar:
```sh
curl -sI https://lfimovida.pt/.well-known/apple-app-site-association | grep -i content-type   # application/json, 200, sem redirect
curl -s  https://lfimovida.pt/.well-known/assetlinks.json
```
e, no Android, `adb shell pm get-app-links pt.lfimovida.app` deve mostrar
`lfimovida.pt: verified`.

## Usar o pipeline

Parâmetros do run (Run pipeline):

- **`webAppUrl`**: `https://lfimovida.pt` (produção, por omissão), ou uma
  plataforma de teste `https://<nome>.outsmartis.dev` (ex. a dev,
  `https://lf.outsmartis.dev`, ou um staging). Qualquer outro valor falha a
  compilação. Um build de teste chama-se **«Grupo L&F (teste)»** no telemóvel
  e só abre esse endereço. Vai para os mesmos testes internos da Play e do
  TestFlight que os builds de produção, mas **nunca é promovido**: os seus
  stages de promoção usam o environment `lfimovida-store-teste`, cuja
  verificação nunca passa. O endereço de cada build aparece no log do passo
  *dotnet publish* (`LfWebAppUrl = …`). Atenção ao `mode: promote` (promover
  um número de build antigo): esse modo não sabe com que endereço o build
  foi feito; confirmar no log do run original antes de o usar.
- **`publish`**: desligado = só compila e verifica (os pacotes ficam como
  artefactos do run).
- **`appVersion`**: a versão que o utilizador vê (X.Y.Z). `csproj` usa a do
  projeto (`1.0.0`).
- **`mode: promote`**: promove um build antigo (número em
  `promoteBuildNumber`), ex. subir um rollout de 20% para 100% dias depois.

**Números de build automáticos**: `Build.BuildId` do Azure DevOps, que sobe
em toda a organização e nunca repete, por isso cada run passa o anterior nas
duas lojas (versionCode da Play, CFBundleVersion do iOS). O run chama-se
`<versão> (<número>)`.

**Promover**: na página de um run de release, os stages *Promote_Android* e
*Promote_iOS* são manuais (botão *Run stage*) e depois esperam a aprovação no
environment `lfimovida-store`. Android: da faixa interna para produção (ou
teste fechado/aberto), com a fração de rollout. iOS: submissão para revisão
da App Store, ou um grupo externo do TestFlight.

## Como a app se comporta

Código em `mobile/LFImovida.Mobile/`. As regras que não dependem da
plataforma estão em `Core/` e têm testes (`dotnet test
mobile/LFImovida.Mobile.Tests`).

- **Só a plataforma abre dentro da app**: `https://lfimovida.pt` e
  `https://www.lfimovida.pt` (num build de teste, só o endereço desse build),
  na porta 443 e sem credenciais no URL. Outros sites, `mailto:`, `tel:`,
  `sms:` e WhatsApp abrem fora (browser, e-mail, telefone). `file:`,
  `content:`, `intent:`, `javascript:` e `http://` para o nosso domínio são
  bloqueados. Iframes (pré-visualização de PDFs, etiquetas de marketing)
  carregam `https` e documentos da própria página. Um iframe que mude a
  página inteira (`target=_top`/`_blank`) só a leva para a própria
  plataforma no iOS; no Android isso aparece como uma navegação da página e
  um iframe de outro site ainda pode abrir um link fora da app (browser,
  SMS). Um formulário que envie (POST) para outro site, no Android, só é
  travado depois de os dados saírem: a plataforma deve manter os
  formulários no próprio domínio (CSP `form-action 'self'`).
- **Sem acesso a ficheiros locais nem conteúdo misto** (Android:
  `AllowFileAccess`/`AllowContentAccess` desligados, `MixedContentMode =
  NeverAllow`, Safe Browsing; iOS: App Transport Security sem exceções).
  Sem backup dos dados da app (as cookies são a sessão), sem tráfego em
  claro, sem depuração do web view em Release.
- **Uploads** (CC, FINEs, fotos de imóveis): o seletor de ficheiros normal;
  quando o campo aceita imagens, a app pergunta «Tirar fotografia» ou
  «Escolher ficheiro». No iOS é o menu do próprio sistema.
- **Downloads e PDFs**: a plataforma gera PDFs e exportações como *blobs*,
  que um web view ignora. Um script injetado na página apanha esses
  downloads (e links `download`, `target="_blank"` e `window.open` para a
  própria plataforma), lê o ficheiro dentro da página (a sessão vai com o
  pedido, a app nunca vê a cookie) e entrega-o à app com um código secreto
  da sessão (um iframe de outro site não o consegue imitar). A app abre-o no
  visualizador do sistema ou na folha de partilha, só com tipos conhecidos
  (PDF, imagens, CSV, Office, ZIP; o resto vai como ficheiro genérico). Os
  ficheiros descarregados e as fotografias tiradas para uploads ficam na
  cache da app até ao arranque seguinte, que os apaga. Para os PDFs não
  ficarem também na cache HTTP do web view, a plataforma deve responder
  com `Cache-Control: no-store` nos documentos.
- **Voltar**: botão de voltar no Android, deslizar da margem no iOS.
- **Microfone** (voz da Mida): no Android, só para a própria plataforma e
  pedido no momento de uso; no iOS é o próprio WebKit que pergunta ao
  utilizador em cada pedido.
- **Deep links**: um link `https://lfimovida.pt/...` (e-mails, mensagens)
  abre a app nessa página, depois de os ficheiros da secção «Ficheiros do site» estarem
  corretos. Tal como um link aberto no browser, qualquer app pode abrir um
  endereço da plataforma na sessão do utilizador: nenhuma ação com efeitos
  deve depender só de um GET.

## Notificações (OneSignal)

Card LF-1389. A conta OneSignal é da **L&F** (`informatica@lfimovida.pt`),
app id `c5dac825-5bd0-4508-bcc1-859820e3d54e` (público, está no código em
`Services/PushNotifications.cs`). A app só **recebe**: nenhuma chave REST do
OneSignal está na app.

- **Ligação ao utilizador**: o id OneSignal externo do dispositivo é o
  `users.id` da plataforma, lido do prop partilhado `authUserId`
  (`HandleInertiaRequests::share`; nunca `auth.user.id`, que algumas páginas
  substituem). O script injetado lê-o do `data-page` da primeira página e
  dos eventos `inertia:navigate` / `inertia:success` das seguintes, e avisa
  a app quando muda. Com um id, a app chama `OneSignal.Login(id)`; quando a
  página diz que ninguém tem sessão (`authUserId: null`), `OneSignal.Logout()`.
  Uma página sem os props partilhados (o 404) não muda nada.
- **Permissão**: pedida uma vez por arranque, quando a app vê alguém com
  sessão, e não no primeiro ecrã: quem ainda não entrou não recebe nada e
  a pergunta faz mais sentido depois de entrar. Uma recusa fica (a app não
  manda para as Definições); no Android 13+ o sistema mostra o pedido no
  máximo duas vezes, no iOS uma.
- **Tocar numa notificação** abre a app; se os dados adicionais trouxerem
  `url` e for uma página da plataforma (as mesmas regras de navegação dos
  links), a app abre-a. Outro endereço é ignorado.
- **Builds de teste** (`*.outsmartis.dev`) nunca ligam o dispositivo a um
  utilizador (os ids da plataforma de teste seriam pessoas reais no mesmo
  app OneSignal) e desligam o que um build anterior tenha ligado; recebem
  só mensagens enviadas ao dispositivo a partir do painel do OneSignal.
  Pela mesma razão, o **DEV não pode ter a chave REST deste app OneSignal**:
  é uma cópia da produção, e os mesmos `users.id` chegariam aos telemóveis
  das pessoas reais.
- **Enviar** é da plataforma, num card à parte: o push como 3.º canal em
  `BaseNotification::via()`, ligado por tipo de notificação nas Definições.
- **Credenciais das lojas** (configuradas dentro do OneSignal): iOS com a
  chave APNs `MUUNHD72VG` da equipa Apple da Outsmartis; Android com o
  projeto Firebase `grupo-lf-2acb1` (conta Google da Outsmartis). Por isso
  o Android não precisa de `google-services.json`. As duas passam para a
  L&F com a transferência das apps (secção «Contas das lojas»): chave APNs
  da equipa da L&F e projeto Firebase da L&F, trocadas no OneSignal.
- **iOS**: `aps-environment` = `production` em `Entitlements.plist` (o App
  ID tem Push Notifications e o perfil App Store foi recriado com ele; o
  pipeline confirma com `iosRequiredEntitlements`) e `remote-notification`
  em `UIBackgroundModes`. **Android**: o SDK junta `POST_NOTIFICATIONS` e
  as restantes permissões ao manifesto.

## Desenvolvimento local

```sh
dotnet test mobile/LFImovida.Mobile.Tests                           # regras (Linux, macOS, Windows)
dotnet build mobile/LFImovida.Mobile -f net10.0-android            # precisa do workload maui-android e do Android SDK
dotnet build mobile/LFImovida.Mobile -f net10.0-android -p:LfWebAppUrl=https://lf.outsmartis.dev
dotnet build mobile/LFImovida.Mobile -f net10.0-ios                # só em macOS com Xcode
```

## Limitações conhecidas

- O iOS não foi compilado no servidor de desenvolvimento (Linux): o primeiro
  run do pipeline em macOS é a primeira compilação iOS.
- Android: a pré-visualização de um PDF num iframe (Documentos, Academia)
  abre o PDF no visualizador do sistema, porque o web view do Android não
  mostra PDFs. No iOS o PDF aparece dentro da app.
- A Apple recusa por vezes apps que são só um site num web view (diretriz
  4.2). A app acrescenta câmara, downloads, links universais, microfone e
  notificações,
  mas é um risco a ter em conta na primeira revisão.
- As notificações não foram testadas num dispositivo: falta o envio pela
  plataforma (card à parte) e o primeiro build com OneSignal nas lojas de
  teste. Até lá, testar com uma mensagem do painel do OneSignal para o
  utilizador externo (`users.id`).

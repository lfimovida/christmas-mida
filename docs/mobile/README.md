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

| | Conta | Credenciais do pipeline |
|---|---|---|
| **Android** | Google Play da **L&F**, app `pt.lfimovida.app` | A L&F convida para esta app a conta de serviço da Play que a Outsmartis já usa (`conductore-ci@api-4792244074706227949-443235.iam.gserviceaccount.com`): o pipeline usa o ficheiro seguro partilhado `outsmartis-play-sa.json`, sem chave própria da L&F. A **chave de upload** (keystore) é da L&F, nova, só desta app. |
| **iOS** | **Por agora**, a equipa Apple da **Outsmartis** (Team ID `LXZB233LK4`), app `pt.lfimovida.app` | Chave da API App Store Connect `456GDLVH37`, certificado Apple Distribution da equipa `TV2PJ9JQ65` (ficheiro seguro `outsmartis-apple-distribution.p12`) e o perfil `lfimovida-appstore.mobileprovision`. Na App Store o vendedor aparece como Outsmartis. |

**Passar o iOS para uma conta Apple da L&F** (mais tarde) muda só
parâmetros, não o código:

1. Na conta da L&F: App ID `pt.lfimovida.app` com Associated Domains,
   certificado Apple Distribution, perfil App Store, chave da API (papel App
   Manager) e transferência da app (App Store Connect → App → App
   Information → *Transfer App*; o bundle ID passa com ela).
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
LFSeguros; o passo 2 substitui-as, por isso os passos 2 a 4 fazem-se juntos.

## O que falta fazer, por quem

A ordem conta. Os originais das chaves (keystore e palavras-passe) ficam no
cofre humano (KeePass) da equipa, além do Azure DevOps: nunca no
repositório, nunca em chat, nunca no cofre dos agentes. Um keystore Android
perdido não se recupera (com Play App Signing a Google pode repor a chave de
upload, mas é um processo manual de dias).

### A. Ligação GitHub → Azure DevOps (quem administra o GitHub da L&F e o projeto LFSeguros)

- [ ] **Service connection** `github-lfimovida` no projeto **LFSeguros**:
  Project settings → Service connections → New → **GitHub**, por GitHub App
  ou OAuth, com acesso ao repositório `lfimovida/lf-seguros-web`. Precisa de
  um administrador da organização `lfimovida` no GitHub para autorizar. Só
  serve para o Azure DevOps ler o código; o GitHub Actions não é usado (nesta
  conta todas as execuções acabam em `startup_failure`).

### B. Outsmartis / Claude

Apple (equipa `LXZB233LK4`):

- [ ] **App ID** `pt.lfimovida.app` (Explicit), descrição «Grupo L&F», com a
  capability **Associated Domains** ligada **antes** do perfil (o perfil
  guarda as capabilities do momento; sem ela a assinatura falha, porque a app
  pede `applinks:lfimovida.pt`). A 2026-10-04 ainda não existe.
- [ ] **Registo na App Store Connect** (Apps → + → New App: iOS, «Grupo L&F»,
  português (Portugal), bundle ID `pt.lfimovida.app`, SKU `lfimovida-app`).
  Só pela web: a API não cria apps. A 2026-10-04 ainda não existe.
- [ ] **Perfil App Store** «pt.lfimovida.app AppStore CI», ligado ao
  certificado `TV2PJ9JQ65` (pela API, `POST /v1/profiles`), gravado em
  `/root/secrets/mobile-ci/lfimovida-appstore.mobileprovision` (0600).
  Confirmar `application-identifier` = `LXZB233LK4.pt.lfimovida.app` e o
  `associated-domains` no perfil.
- [ ] **TestFlight**: grupo de testes com distribuição automática. Os
  testadores internos têm de ser utilizadores da App Store Connect da
  Outsmartis; para pessoas da L&F sem conta, um grupo externo («L&F»), que
  passa pela revisão beta da Apple no primeiro build.
- [ ] **Export compliance**: a app só usa HTTPS e a cifra do próprio iOS
  (isenta); o `Info.plist` já declara `ITSAppUsesNonExemptEncryption =
  false`. Responder igual na App Store Connect; se a resposta for outra,
  mudar o `Info.plist`.

Azure DevOps (projeto **LFSeguros**), depois de A:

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
  `--dry-run`, e o OK do André):
  ```sh
  /root/secrets/mobile-ci/setup-ado-library.sh --project LFSeguros --app lfimovida \
    --pipeline-id <id> --approver <e-mail de quem aprova> \
    --keystore <lfimovida-upload.keystore> --key-alias <alias> \
    --keystore-password-file <ficheiro 0600> [--key-password-file <ficheiro>] --dry-run
  ```
  Sem opções de contas, usa as da Outsmartis (equipa `LXZB233LK4`, conta de
  serviço da Play), que é o decidido. Cria:
  - grupo de variáveis **`MobileSigning`**: `APPLE_TEAM_ID`,
    `APPLE_DIST_P12_PASSWORD`, `ASC_KEY_ID`, `ASC_ISSUER_ID`,
    `ASC_KEY_P8_BASE64`, `ANDROID_KEY_ALIAS`, `ANDROID_KEYSTORE_PASSWORD`,
    `ANDROID_KEY_PASSWORD`;
  - ficheiros seguros **`outsmartis-apple-distribution.p12`**,
    **`lfimovida-appstore.mobileprovision`**, **`lfimovida-upload.keystore`**,
    **`outsmartis-play-sa.json`**;
  - environment **`lfimovida-store`** com aprovação;
  - as autorizações do pipeline para tudo isto e para o repositório
    Outsmartis.Core (sem elas o primeiro run fica parado sem erro).

  Enquanto o keystore da L&F não existir, pode correr sem `--keystore` (só
  iOS) e outra vez depois. O PAT tem de ter os scopes Secure Files e
  Environment (o `claude-ado` não os tinha a 2026-09-27; ver `--help`).
- [ ] **Passos manuais que o script não faz**:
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
    ou as chaves da Apple da Outsmartis. Os builds de teste também saem do
    `main`: o que muda é só `webAppUrl`.
  - na aprovação de `lfimovida-store`, desligar *Allow approvers to approve
    their own runs*.
- [ ] Depois de a L&F entregar o keystore (C): o SHA-256 da chave de upload
  em `androidUploadCertSha256` (`mobile/azure-pipelines.yml`) e no
  `assetlinks.json`.

### C. L&F / Ivo

- [ ] **Keystore de upload Android**, próprio da L&F e só desta app. Quem o
  gera (Ivo ou André) e onde fica o original decide-se entre os dois; os
  agentes não o geram. Numa máquina de confiança, fora do repositório:
  ```sh
  keytool -genkeypair -v -keystore lfimovida-upload.keystore -alias lfimovida-upload \
    -keyalg RSA -keysize 4096 -validity 10000 -dname "CN=Grupo L&F, O=L&F, C=PT"
  keytool -list -v -keystore lfimovida-upload.keystore -alias lfimovida-upload   # SHA-256 da chave de upload
  ```
  O ficheiro, o alias e as palavras-passe chegam à Outsmartis pelo cofre
  humano (KeePass), para o passo da Library (B).
- [ ] **Play Console → Criar app**: «Grupo L&F», app, gratuita, pacote
  `pt.lfimovida.app`. Deixar o **Play App Signing** ligado (a Google guarda a
  chave de assinatura final; a nossa é só a de upload).
- [ ] **Primeiro AAB à mão** (a API da Play não cria o primeiro release):
  correr o pipeline com `publish` desligado e `platforms: android`,
  descarregar o artefacto `android-<número>` do run e, em Testes → Teste
  interno → Criar release, enviar o `.aab`. Precisa do keystore na Library.
- [ ] **Convidar a conta de serviço**: Play Console → Utilizadores e
  autorizações → Convidar
  `conductore-ci@api-4792244074706227949-443235.iam.gserviceaccount.com`, só
  para esta app, com *Lançar apps para faixas de teste* (Release apps to
  testing tracks) e *Gerir faixas de teste e editar listas de testadores*
  (Manage testing tracks and edit tester lists). Para o stage de promoção
  para produção, também *Lançar para produção, excluir dispositivos e usar a
  assinatura de apps do Play*; sem ela essa promoção falha com 403 e faz-se
  na consola. Sem convite, todos os envios falham com 403 «The caller does
  not have permission»; as autorizações podem levar algumas horas a valer.
- [ ] **SHA-256 da chave de assinatura da app** (Integridade da app →
  Assinatura de apps), para o `assetlinks.json` (secção «Ficheiros do
  site»).
- [ ] **Ficha da loja e formulários**: descrição, capturas, ícone 512×512
  (`mobile/LFImovida.Mobile/Resources/AppIcon/`), política de privacidade
  `https://lfimovida.pt/politica-privacidade`, Segurança dos dados,
  classificação de conteúdo, público-alvo. Em *Acesso à app*, uma conta de
  demonstração: a app só funciona com login e as revisões da Google e da
  Apple precisam de entrar (a mesma conta serve para a ficha da App Store,
  preenchida pela Outsmartis).

### D. Primeiros runs (Outsmartis, com a L&F a testar)

1. `publish` desligado, `platforms: both`: prova a compilação, a assinatura e
   as verificações dos pacotes. Daqui sai o AAB do primeiro envio à mão (C).
2. Depois desse envio e do convite à conta de serviço: `publish` ligado,
   `playReleaseStatus: draft` (o valor por omissão). A Play só aceita
   rascunhos até a app ter tido um rollout feito na consola.
3. Depois do primeiro rollout feito na consola, passar a
   `playReleaseStatus: completed`.
4. O build aparece no TestFlight depois de a Apple o processar (5 a 30 min).

## Ficheiros do site (deep links)

Este PR publica em `public/.well-known/`:

- `apple-app-site-association` (iOS Universal Links): **preenchido** com
  `LXZB233LK4.pt.lfimovida.app` (equipa Apple da Outsmartis). Se o iOS
  passar para uma conta da L&F, trocar o Team ID.
- `assetlinks.json` (Android App Links): **ainda com marcadores**
  `SUBSTITUIR_...`, porque a chave de upload ainda não existe. Os dois
  SHA-256 no formato `AA:BB:...`: o da chave de assinatura da app (Play
  Console) e o da chave de upload. Enquanto lá estiverem os marcadores, os
  links Android abrem no browser (a verificação falha, sem outro efeito).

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
  4.2). A app acrescenta câmara, downloads, links universais e microfone,
  mas é um risco a ter em conta na primeira revisão.
- Notificações push ficam para LF-1389.

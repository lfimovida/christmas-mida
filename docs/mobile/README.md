# App móvel do Grupo L&F (Android e iOS)

A app é um invólucro .NET MAUI da plataforma: abre `https://lfimovida.pt` num
web view, com o nome «Grupo L&F», o ícone e o ecrã inicial da L&F. A base é a
app do TheCalendar, com as regras de navegação, os uploads, a câmara e os
downloads refeitos para a plataforma da L&F. Cards: LF-1387 (Android), LF-1388
(iOS), LF-100395 (CI/CD).

O pipeline (Azure DevOps) compila, assina e publica: Android (AAB → Google
Play, testes internos) e iOS (IPA → TestFlight). A promoção para as lojas é
manual e precisa de aprovação. **Nenhuma chave está no repositório**: estão no
Azure DevOps, como descrito abaixo.

## O que o Ivo tem de criar

A ordem conta: Apple e Google primeiro (geram as chaves), depois o Azure
DevOps (guarda as chaves), por fim o primeiro run e os ficheiros do site.

Os originais das chaves (keystore, .p12, .p8, JSON da conta de serviço e as
palavras-passe) ficam no cofre humano (KeePass) da equipa, além do Azure
DevOps. Nunca no repositório, nunca em chat, nunca no cofre dos agentes. Um
keystore Android perdido não se recupera: com Play App Signing a Google pode
repor a chave de upload, mas é um processo manual de dias.

Os comandos abaixo que geram chaves correm **fora do repositório** (ex.
`cd "$(mktemp -d)"`): escrevem a chave privada em claro na pasta atual. Depois
de guardar os ficheiros finais no KeePass e no Azure DevOps, apagar a pasta
(`.key`, `.pem`, `.csr`, `.cer` incluídos). O `.gitignore` recusa estes
tipos de ficheiro, mas não se conta com isso.

### 1. Apple (conta Apple Developer da L&F)

1. **Team ID**: Membership details. Vai para o `apple-app-site-association` (passo 5).
2. **App ID** (Certificates, IDs & Profiles → Identifiers → +): App IDs → App,
   *Explicit* `pt.lfimovida.app`, descrição «Grupo L&F». Ativar a capability
   **Associated Domains** antes de criar o perfil (o perfil guarda as
   capabilities do momento; sem ela a assinatura falha porque o app pede
   `applinks:lfimovida.pt`).
3. **Certificado Apple Distribution**: Certificates → + → Apple Distribution.
   O CSR pode ser gerado em qualquer máquina:
   ```sh
   openssl req -new -newkey rsa:2048 -nodes -keyout lf-dist.key -out lf-dist.csr -subj "/CN=Grupo LF Distribution"
   # depois de descarregar distribution.cer da Apple:
   openssl x509 -inform der -in distribution.cer -out lf-dist.pem
   # -legacy (OpenSSL 3): o porta-chaves do macOS não lê o formato novo; em OpenSSL 1.1, sem -legacy
   openssl pkcs12 -export -legacy -inkey lf-dist.key -in lf-dist.pem -out lfimovida-apple-distribution.p12
   ```
   A palavra-passe do `.p12` é a variável `APPLE_DIST_P12_PASSWORD`. O
   certificado dura um ano: renovar antes de expirar e refazer o perfil.
4. **Perfil de provisionamento**: Profiles → + → Distribution → **App Store
   Connect**, App ID `pt.lfimovida.app`, o certificado do passo 3. Descarregar e
   gravar como `lfimovida-appstore.mobileprovision`.
5. **App Store Connect → Apps → +**: New App, iOS, nome «Grupo L&F», idioma
   português (Portugal), bundle ID `pt.lfimovida.app`, SKU à escolha (ex.
   `lfimovida-app`). A API não cria apps; é mesmo pela web.
6. **Chave da API** (Users and Access → Integrations → App Store Connect API
   → Team Keys → +): nome «Azure DevOps», papel **App Manager**. Descarregar o
   `.p8` (só se pode descarregar uma vez) e anotar o **Key ID** e o **Issuer
   ID**. O pipeline assina com o certificado e o perfil acima, por isso a
   chave não precisa de ser Admin.
7. **TestFlight → Internal Testing → +**: um grupo (ex. «L&F») com
   *Enable automatic distribution*, e os testadores da L&F. Cada build enviado
   chega-lhes sem mais cliques.
8. **Export compliance**: a app só usa HTTPS e a cifra do próprio iOS
   (isenta). O `Info.plist` já declara `ITSAppUsesNonExemptEncryption = false`;
   se a resposta nas perguntas de exportação da App Store Connect for outra,
   avisar para mudar o `Info.plist`.

### 2. Google Play (conta Google Play da L&F)

1. **Keystore de upload** (numa máquina de confiança, com JDK):
   ```sh
   keytool -genkeypair -v -keystore lfimovida-upload.keystore -alias lfimovida-upload \
     -keyalg RSA -keysize 4096 -validity 10000 -dname "CN=Grupo L&F, O=L&F, C=PT"
   keytool -list -v -keystore lfimovida-upload.keystore -alias lfimovida-upload   # SHA-256 da chave de upload
   ```
   Alias e palavras-passe vão para o grupo de variáveis (passo 3.4). O
   SHA-256 vai para o pipeline (`androidUploadCertSha256` em
   `mobile/azure-pipelines.yml`, para recusar um AAB assinado por outra chave)
   e para o `assetlinks.json` (passo 5).
2. **Play Console → Criar app**: nome «Grupo L&F», app, gratuita. Deixar o
   **Play App Signing** ligado (a Google guarda a chave de assinatura final; a
   nossa é só a de upload).
3. **Primeiro AAB à mão** (a API da Play não cria o primeiro release): correr
   o pipeline com `publish` desligado e `platforms: android`, descarregar o
   artefacto `android-<número>` do run e, em Testes → Teste interno → Criar
   release, enviar o `.aab`. Isto também fixa o nome do pacote
   `pt.lfimovida.app`.
4. **Conta de serviço** para o pipeline: Google Cloud Console (um projeto da
   L&F) → APIs & Services → ativar a **Google Play Android Developer API**
   (sem ela o primeiro envio falha com «API has not been used in project …
   or it is disabled») → IAM → Service accounts → criar (ex.
   `azure-devops-play`) → Keys → Add key → JSON (se a organização Google
   bloquear chaves, é a política `iam.disableServiceAccountKeyCreation`).
   Gravar como `lfimovida-play-sa.json`. Depois, Play Console → Utilizadores
   e autorizações → Convidar o e-mail da conta de serviço → só esta app, com:
   *Lançar apps para faixas de teste* e *Lançar para produção, excluir
   dispositivos e usar a assinatura de apps do Play*. Sem isto os envios
   falham com 403; as autorizações novas podem levar algumas horas a valer.
5. **SHA-256 da chave de assinatura da app**: Play Console → Integridade da
   app → Assinatura de apps. Vai para o `assetlinks.json` (passo 5).
6. **Ficha da loja e formulários**: descrição, capturas, ícone 512×512
   (`mobile/LFImovida.Mobile/Resources/AppIcon/`), política de privacidade
   `https://lfimovida.pt/politica-privacidade`, Segurança dos dados,
   classificação de conteúdo, público-alvo. Em *Acesso à app*, indicar uma
   conta de demonstração: a app só funciona com login e a revisão da Google
   (e a da Apple) precisa de entrar.

### 3. Azure DevOps (projeto **LFSeguros**, organização outsmartis)

1. **Service connection** para o GitHub: Project settings → Service
   connections → New → **GitHub**, autorização por GitHub App ou OAuth, com
   acesso ao repositório `lfimovida/lf-seguros-web`. Nome:
   **`github-lfimovida`**. Só serve para o Azure DevOps ler o código; o
   GitHub Actions não é usado (nesta conta todas as execuções acabam em
   `startup_failure`).
2. **Pipeline**: Pipelines → New pipeline → GitHub (YAML) → escolher a
   service connection `github-lfimovida` → `lfimovida/lf-seguros-web` →
   *Existing Azure Pipelines YAML file* → branch `main`, caminho
   **`/mobile/azure-pipelines.yml`** → *Save* (não correr ainda). Renomear
   para **`LF Mobile - Release`**. O YAML tem `trigger: none` e `pr: none`: só
   corre quando alguém o lança.
3. **Acesso ao template partilhado**: o pipeline usa
   `pipelines/mobile/maui-app.yml` do repositório `Outsmartis.Core` (projeto
   Outsmartis.Core). Em Outsmartis.Core → Project settings → Repositories →
   Outsmartis.Core → Security, dar **Read** a *LFSeguros Build Service
   (outsmartis)*. Se o projeto LFSeguros tiver *Limit job authorization scope
   to current project for non-release pipelines* ligado (Project settings →
   Pipelines → Settings), o checkout do template falha. Desligá-lo alarga o
   token de **todos** os pipelines do LFSeguros à organização inteira (e pode
   estar bloqueado ao nível da organização): preferir, se funcionar, só dar o
   Read acima e autorizar o repositório no primeiro run. Enquanto o template
   não estiver integrado no `main` do Outsmartis.Core, o YAML aponta para o
   branch `claude/mobile-ci`; antes do primeiro envio para produção, passar
   para `refs/heads/main` (ou uma tag).
4. **Grupo de variáveis** (Pipelines → Library → + Variable group), nome
   **`lfimovida-mobile`**. Marcar como secretas (cadeado) as que o são:

   | Variável | Secreta | Valor |
   |---|---|---|
   | `ANDROID_KEY_ALIAS` | não | alias do keystore (ex. `lfimovida-upload`) |
   | `ANDROID_KEYSTORE_PASSWORD` | **sim** | palavra-passe do keystore |
   | `ANDROID_KEY_PASSWORD` | **sim** | palavra-passe da chave (igual à anterior se o keytool não pediu outra) |
   | `APPLE_DIST_P12_PASSWORD` | **sim** | palavra-passe do `.p12` |
   | `ASC_KEY_ID` | não | Key ID da chave da API |
   | `ASC_ISSUER_ID` | não | Issuer ID |
   | `ASC_KEY_P8_BASE64` | **sim** | o `.p8` em base64 numa linha: `base64 -w0 AuthKey_XXXX.p8` (macOS: `base64 -i AuthKey_XXXX.p8`) |
   | `APPLE_TEAM_ID` | não | Team ID (referência; o pipeline não o usa) |

5. **Ficheiros seguros** (Pipelines → Library → Secure files → + Secure file),
   com estes nomes exatos:

   | Ficheiro | O quê |
   |---|---|
   | `lfimovida-upload.keystore` | keystore de upload Android (2.1) |
   | `lfimovida-play-sa.json` | chave JSON da conta de serviço da Play (2.4) |
   | `lfimovida-apple-distribution.p12` | certificado Apple Distribution com a chave privada (1.3) |
   | `lfimovida-appstore.mobileprovision` | perfil App Store (1.4) |

6. **Environments** (Pipelines → Environments → New environment), sem
   recursos, **os dois criados antes do primeiro run** (o Azure DevOps cria
   sozinho um environment que falte, sem verificação nenhuma):
   - **`lfimovida-store`**: em *Approvals and checks* → + **Approvals**, com
     quem pode aprovar uma publicação nas lojas, e desligar *Allow approvers
     to approve their own runs*. É a segunda barreira dos stages de promoção.
   - **`lfimovida-store-teste`**: para onde vão as promoções de builds de
     teste. Em *Approvals and checks* → + **Branch control** com *Allowed
     branches* `refs/heads/__nunca__`: a verificação nunca passa, por isso um
     build de teste nunca é promovido.
7. **Só o `main` chega às chaves**: no grupo `lfimovida-mobile`, em cada um
   dos quatro ficheiros seguros e no environment `lfimovida-store`, *Approvals
   and checks* → + **Branch control**, *Allowed branches* `refs/heads/main`,
   e *Verify branch protection* ligado se o Azure DevOps o aceitar para um
   repositório GitHub (senão, proteger o `main` no próprio GitHub). As autorizações do Azure DevOps são
   por pipeline, não por branch: sem isto, quem pode fazer push de um branch
   para o repositório (os agentes fazem-no todos os dias) e lançar o pipeline
   nesse branch podia mudar o YAML desse branch e ler o keystore. Os builds
   de teste também saem do `main`: o que muda é só `webAppUrl`.
8. **Autorizar o pipeline**: no primeiro run o Azure DevOps pede *Permit*
   para o grupo de variáveis, cada ficheiro seguro, o environment e o
   repositório Outsmartis.Core. Sem isso o run fica parado sem erro. (Em
   alternativa, em cada recurso: *Pipeline permissions* → + → `LF Mobile -
   Release`.)

### 4. Primeiros runs

1. `publish` desligado, `platforms: both`: prova a compilação, a assinatura e
   as verificações dos pacotes. Daqui sai o AAB do passo 2.3.
2. Depois do primeiro AAB enviado à mão: `publish` ligado,
   `playReleaseStatus: draft` (o valor por omissão). A Play só aceita
   rascunhos até a app ter tido um rollout feito na consola.
3. Depois do primeiro rollout feito na consola, passar a
   `playReleaseStatus: completed`.
4. O build aparece no TestFlight depois de a Apple o processar (5 a 30 min).

### 5. Ficheiros do site (deep links)

Este PR publica em `public/.well-known/` dois ficheiros com **valores a
substituir**. Enquanto lá estiverem os marcadores `SUBSTITUIR_...`, os links
continuam a abrir no browser (a verificação falha, sem outro efeito):

- `assetlinks.json` (Android App Links): os dois SHA-256 no formato
  `AA:BB:...`: o da chave de assinatura da app (2.5) e o da chave de upload
  (2.1).
- `apple-app-site-association` (iOS Universal Links): `SUBSTITUIR_PELO_TEAM_ID`
  pelo Team ID (1.1), ficando `XXXXXXXXXX.pt.lfimovida.app`.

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
  abre a app nessa página, depois de os ficheiros da secção 5 estarem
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

Os Processos de Crédito são o painel onde vive todo o percurso de um pedido de intermediação de crédito — desde o consentimento RGPD do cliente até à escritura — com uma etapa, um lado pendente e um(a) responsável em cada momento.

![Painel dos Processos de Crédito](/img/manual/processos-de-credito.png)

## O que é

O painel concentra o acompanhamento de todos os processos de crédito ao longo do seu ciclo de vida. Mostra, num relance, em que etapa está cada processo, de que lado está a pendência (Cliente, Gestão de Crédito, Banco ou Consultor) e quem é o(a) responsável.

O percurso é **maioritariamente automático**: o portal envia os emails ao cliente, recebe as respostas nas páginas públicas (RGPD, documentos e escolha do banco) e faz avançar a etapa sozinho. Só as etapas finais da fase bancária — **Crédito Aprovado**, **Escrituras Agendada**, **Escriturado** — e o encerramento (**Cancelado** / **Descontinuado**) é que são marcados à mão.

## Como aceder

Na área **Gestão de Crédito** da Página Inicial, através do cartão **Processos de Crédito** (caminho `/processos`). O painel fica visível para as funções com acesso a crédito; o que cada pessoa vê dentro dele depende da sua função.

## Quem faz o quê

| Quem | O que faz | Onde |
|---|---|---|
| **Cliente / titular** | Assina o RGPD, carrega e submete os documentos, escolhe o banco. Não tem login: usa os links que recebe por email. | Páginas públicas `/publico/rgpd/…`, `/publico/docs/…`, `/publico/escolha/…` |
| **Consultor** | Origina o processo (emissão de financiamento ou site) e acompanha. Não altera etapa, prioridade nem lado pendente; pode escrever notas e carregar documentos. | `/processos`, detalhe do processo |
| **Gestor(a) de Crédito** | É quem trata do processo: valida documentos, envia aos bancos, preenche o mapa de simulações, carrega FINEs, envia o relatório ao cliente e fecha o processo. Vê apenas os processos que lhe estão atribuídos (ou que criou). | Detalhe do processo |
| **Super Gestor(a) de Crédito** | Vê tudo. Faz a triagem dos processos sem gestor(a), atribui gestor(a), pode eliminar processos. | `/processos` (visão global) |
| **CEO** | Acesso global, igual à Super Gestora (também pode eliminar processos). | `/processos` |
| **Diretor(a) de Distrito Júnior** | Vê o agrupamento por Gestor(a) de Crédito e a fila "Sem Gestor(a)" da sua estrutura, e pode atribuir gestor(a) dentro dela. | `/processos` |
| **Direção Financeira** | Consulta os processos e trata da escrituração financeira (registo do financiamento). | `/processos`, `/financeira/escriturados` |
| **Parceiro de Negócio** | É um contacto associado ao processo, não um utilizador. Só recebe emails de notas. | — |

## Passo a passo

### 1. Criar o processo

O processo pode nascer de três sítios:

- **+ Criar Novo Processo** no painel (caminho `/processos/criar`);
- do **formulário público de financiamento** do site;
- da **emissão de proposta de financiamento** feita pelo consultor.

![Formulário de criação de um processo de crédito](/img/manual/processos-de-credito-criar.png)

No formulário de criação indica o **agente** a associar (se não indicares nenhum, o processo fica em teu nome), os **dados do cliente** (nome, data de nascimento, email e telefone), o **capital requisitado**, a **prioridade**, o **tipo de financiamento** e, se existir, o **2º titular**.

> O email de cada titular é o canal de todo o processo: é para lá que segue o RGPD, o pedido de documentos e a escolha do banco. Confirma-o antes de gravar.

**Ao gravar, o portal:** cria o processo com o número sequencial seguinte, cria um pedido de consentimento RGPD por titular, envia-o e coloca o processo em **RGPD enviado**.

> Como a etapa muda logo na criação, sai também o email de mudança de etapa — *Estado do Financiamento: RGPD enviado*. Não é um engano: é a primeira transição do processo.

**Emails enviados neste passo**

| Para quem | Assunto | Quando |
|---|---|---|
| Cliente (cada titular) | *Pedido de consentimento RGPD — Grupo L&F* | Sempre |
| Coordenação Administrativa, Gestão de Crédito, Direção Financeira, quem criou e o superior hierárquico | *Nova Proposta de Financiamento — {cliente ou nº}* | Sempre |
| Gestão de Crédito, quem criou e superior | *Estado do Financiamento: RGPD enviado* | Sempre (a etapa muda na criação) |
| CEO, Gestão de Crédito e o(a) DDJ da estrutura | *Processo à espera de Gestor(a) de Crédito — {nº}* | Só se o processo ficar sem gestor(a) |
| Gestor(a) de Crédito atribuída | *Processo de crédito atribuído — {nº}* | Se houver atribuição automática |

### 2. Atribuir Gestor(a) de Crédito

Os processos que ficam sem gestor(a) aparecem no aviso do topo do painel e na lista **Processos sem gestora**.

![Fila de triagem: processos sem Gestor(a) de Crédito](/img/manual/processos-de-credito-por-atribuir.png)

Abre o processo e usa **Alterar**, no cartão **Gestor(a) de Crédito**, para atribuir. Podem atribuir: CEO, Super Gestor(a) de Crédito e o(a) DDJ (apenas dentro da sua estrutura). Deixar o campo vazio não desatribui — entrega o processo à Super Gestor(a).

**Emails enviados neste passo**

| Para quem | Assunto |
|---|---|
| Gestor(a) de Crédito atribuída | *Processo de crédito atribuído — {nº}* |
| Quem submeteu o processo (agente) | *Gestor(a) de Crédito atribuída ao teu processo — {nº}* — ou *Gestor(a) de Crédito alterada — {nº}*, se já havia outra |
| Gestão de Crédito (cópia informativa) | *Gestor(a) de Crédito atribuída — {nº}* — desligado por omissão nas Configurações de Email |

### 3. O cliente assina o RGPD

O cliente recebe o email e abre a página pública de consentimento. Aí confirma os seus dados (nome, email, NIF e contacto) e prime **Autorizar e avançar** — ou **Não autorizo**.

Enquanto não assinar, o portal insiste automaticamente nos **dias 2, 4, 6 e 7**. O cliente tem os **7 dias completos** para assinar; ao **8.º dia** sem assinatura o pedido expira e o processo passa a **Recusado RGPD**.

No detalhe do processo, o cartão de cada titular mostra o estado do RGPD, a data de aceitação, o link **Ver prova** e o botão **Reenviar pedido**.

![Cartão do titular com o estado do RGPD e o pedido de documentos](/img/manual/processos-de-credito-titulares.png)

**Emails deste passo**

| Situação | Para quem | Assunto |
|---|---|---|
| Lembretes (dias 2, 4, 6, 7) | Cliente | *Lembrete: pedido de consentimento RGPD pendente — Grupo L&F* / no último dia, *Último dia — Consentimento RGPD expira hoje — Grupo L&F* |
| Titular assina | Esse titular | *Consentimento registado — Grupo L&F* |
| Todos os titulares assinaram | Gestão de Crédito, CEO, quem criou, superior e responsável | *RGPD assinado por todos os titulares — Proposta {nº}* |
| Cliente recusa, ou corre o 8.º dia | Cliente | *Proposta recusada — recusou o consentimento RGPD* / *Proposta recusada — consentimento RGPD não recebido* |
| Cliente recusa, ou corre o 8.º dia | Gestão de Crédito, CEO, quem criou e superior | *Cliente recusou o consentimento RGPD — proposta recusada* / *Consentimento RGPD expirado — proposta recusada* |
| Um titular falha e o outro já tinha assinado | O titular que assinou | *O teu financiamento foi recusado* |

> Um cliente que já assinou pode **retirar o consentimento** mais tarde, a partir do rodapé dos emails. Nesse caso o processo é recusado e os dados pessoais, documentos e notas são apagados/anonimizados — exceto se já existir um financiamento escriturado, por obrigação legal de conservação.
>
> Num processo com **2.º titular**, basta um dos titulares retirar o consentimento para os dados do processo serem apagados. Se o outro titular abrir depois o link para retirar também, vê a mensagem *"O consentimento deste processo já foi retirado e os dados já foram apagados. Não é preciso fazer mais nada."* — não precisa de fazer mais nada.
>
> O aviso que a equipa recebe depois de uma retirada mostra só o número do processo e as datas, sem o nome nem o email do titular.

### 4. O cliente submete os documentos

Assim que **todos** os titulares assinam, o portal envia ao 1.º titular o pedido de documentos e o processo passa sozinho a **Documentos requisitados**. A lista de documentos depende do **tipo de financiamento** (Crédito Pessoal, Financiamento a 100%, Transferência, Nova Aquisição).

O cliente carrega os ficheiros na página pública e prime **Submeter documentos**. Nesse momento o processo passa sozinho a **Documentos em validação**.

Do lado da equipa, no detalhe do processo:

- **Reenviar Pedido** — volta a enviar o pedido de documentos ao cliente. Se o processo já passou de **Documentos requisitados**, abre-se a janela **Reenviar pedido de documentos**, que pergunta o que fazer à etapa: **Reenviar apenas** (a etapa não muda) ou **Reenviar e devolver o processo a Documentos requisitados** (o processo volta a essa etapa e os 30 dias do cliente recomeçam nesse dia). Depois de terminada a fase de documentos, só existe a opção de devolver. Depois do envio aos bancos, **só a gestão de crédito** (CEO, Super Gestor(a) de Crédito e a Gestor(a) de Crédito do processo) pode devolver o processo — as outras pessoas deixam de ver essa opção;
- **Lembrar cliente (N em falta)** — envia um lembrete manual; depois de saber, o botão passa a **Lembrado hoje** (no máximo um por processo por dia);
- **Outros Documentos** — permite à equipa anexar documentos ao processo. Estes ficheiros ficam disponíveis para envio aos bancos, mas **não entram no ciclo de validação** nem desbloqueiam o botão de submissão do cliente.

O portal insiste sozinho com o cliente nos **dias 5, 10, 15, 20, 25 e depois todos os dias até ao 30**. Ao dia 30 sai o lembrete de "último dia" e, se não houver submissão, o cancelamento automático corre ao **31.º dia**.

> **Atenção:** só uma **submissão efetiva** (o cliente premiu **Submeter documentos**) trava o cancelamento; ficheiros carregados mas nunca submetidos **não contam**. Depois de uma submissão parcial, os lembretes passam a **semanais até um limite de 90 dias** (o último sai ao dia 86). Já uma **devolução** limpa a submissão e faz o relógio recomeçar do zero — o processo volta à via que expira.

**Emails deste passo**

| Situação | Para quem | Assunto |
|---|---|---|
| Todos assinaram o RGPD | Cliente | *Documentos necessários — {tipo de financiamento}* |
| Lembretes (dias 5 a 30, depois semanais) e botão **Lembrar cliente** | Cliente | *Lembrete: documentos em falta no teu processo de crédito — Grupo L&F* / *Último dia — Envio de documentos termina hoje — Grupo L&F* (num processo devolvido: *… documentos por corrigir …* / *… Correção de documentos termina hoje …*) |
| Cliente submete | Gestão de Crédito, CEO, quem criou e superior | *Cliente submeteu documentos — Proposta {nº}* |
| 31.º dia sem submissão | Cliente | *Processo de crédito cancelado — documentos não recebidos — Grupo L&F* |
| 31.º dia sem submissão | Gestão de Crédito, CEO e quem criou | *Processo cancelado automaticamente — documentos não recebidos* |

### 5. Validar a documentação

Com o processo em **Documentos em validação**, a Gestão de Crédito revê ficheiro a ficheiro no cartão dos documentos. Antes da submissão o cartão chama-se **Documentos do Processo**; passa a **Documentos Submetidos pelo Cliente** assim que o cliente submete (ou depois de uma devolução).

![Documentação já validada: 6/6 categorias aprovadas — depois de fechado o ciclo, os botões de aprovar e devolver dão lugar ao carimbo da aprovação e ao envio para os bancos](/img/manual/processos-de-credito-documentos.png)

1. Seleciona os documentos e usa **Aprovar Seleção** ou **Rejeitar Seleção**. Cada rejeição exige uma justificação própria (entre 5 e 1000 caracteres). Estas marcações **não** mudam a etapa do processo.
2. Fecha o ciclo com **✓ Concluir e aprovar** ou **Devolver ao cliente** — no ecrã de confirmação os botões leem-se **Aprovar e notificar cliente** / **Devolver e notificar cliente**. O botão que aparece é decidido pelas marcações: só aprova se todos os documentos contados tiverem veredicto, nenhum estiver rejeitado e não faltar nenhum documento obrigatório.

Quem pode validar: **Super Gestor(a) de Crédito** e **CEO** em qualquer processo; a **Gestor(a) de Crédito** apenas nos processos que lhe estão atribuídos.

- **Aprovado** → o processo passa a **Documentos Aprovados**.
- **Devolvido** → o processo volta a **Documentos requisitados**, o link do cliente reabre e **o prazo de 30 dias recomeça**. As justificações são agrupadas numa única nota enviada ao cliente.

**Emails deste passo**

| Situação | Para quem | Assunto |
|---|---|---|
| Documentação aprovada | Cliente | *Documentação validada — Proposta {nº}* |
| Documentação devolvida | Cliente | *Documentos a corrigir — Proposta {nº}* (com a nota da equipa) |
| Documentação devolvida | Quem criou o processo e o seu superior | *Documentação devolvida ao cliente — Proposta {nº}* |

### 6. Pedir simulações aos bancos

Com a documentação aprovada, no cartão dos documentos aparece **Enviar para os bancos**. Seleciona os documentos e os bancos e envia — ou agenda o envio para uma data e hora. Como a documentação chega a conta-gotas, **o envio não é único**: podes enviar quatro papéis a um banco hoje e dois a outro amanhã. O botão mantém-se disponível até as simulações chegarem.

No **primeiro envio real**, o processo passa sozinho a **Simulação banco**. Rascunhos e envios ainda agendados não mexem na etapa.

![Comunicação com os Bancos: lembretes, respostas e histórico](/img/manual/processos-de-credito-bancos.png)

No cartão **Comunicação com os Bancos**:

- **Lembretes** — os lembretes diários aos bancos são **opcionais e por processo**. Nada sai sozinho enquanto não escolheres uma hora e ligares a cadência. A partir daí, sai um lembrete com a frequência que escolheres ao lado da hora — todos os dias úteis (por omissão), de 2 em 2 dias úteis, 2× por semana (de 3 em 3 dias úteis) ou semanal —, só aos bancos que ainda não responderam. A caixa mostra a data do próximo.
- **Marcar resposta** / **Todos os bancos responderam** — regista as respostas. Marcar o último banco desliga a automação, mas **não fecha o canal**: continuas a poder enviar.
- **Personalizar Email** — escreve o texto do envio; separa claramente "enviar agora" de "agendar".
- **Histórico de Emails com os Bancos** — mostra cada envio, para que banco e **que documentos** seguiram.

Os emails aos bancos saem **do endereço da própria Gestor(a) de Crédito**, para que as respostas caiam na sua caixa, e levam no assunto um código `[LF-n]` que liga a resposta ao processo. O email pede expressamente ao gestor bancário que não altere o assunto.

**Emails deste passo**

| Situação | Para quem | Assunto |
|---|---|---|
| Envio da documentação e lembretes diários | Bancos selecionados | *[LF-n] {nome do cliente} (NIF …) — Documentação do processo* — o token `[LF-n]` é reposto à frente mesmo que o personalizes |
| A cada 5.º dia em que saem lembretes sem nenhum banco marcado como tendo respondido | Gestor(a) de Crédito do processo | *Algum banco já respondeu? — Processo {nº}* |

> O aviso *Algum banco já respondeu?* repete-se de 5 em 5 dias, sem limite, enquanto a cadência estiver ligada e houver bancos por responder. Ao contrário de todos os outros, **este email não é configurável** em Configurações de Email: não tem chave própria e sai sempre para a Gestor(a) de Crédito. Para o parar, marca as respostas que já chegaram ou desliga a cadência.

Os contactos dos bancos vêm do **cadastro global** em `/bancos-mutuantes`: o que alterares na grelha do processo passa a valer para toda a equipa. Para um gestor bancário diferente só neste processo, usa o campo próprio do processo, que tem prioridade sobre o cadastro.

![Bancos Mutuantes: a lista global dos bancos disponíveis — cada logótipo abre a ficha do banco, e o "+" acrescenta um banco novo](/img/manual/processos-de-credito-bancos-mutuantes.png)

### 7. Mapa de simulações e FINEs

À medida que as respostas chegam, preenche o **Mapa de simulações** — uma coluna por banco, com valor de empréstimo, duração, custos, spread, TAN e despesas. Suporta vários **cenários de taxa** e grava sozinho (a última gravação fica indicada no rodapé do cartão).

![Mapa de simulações com os bancos em coluna](/img/manual/processos-de-credito-mapa.png)

As **FINEs** enviadas pelos bancos carregam-se no cartão **FINES submetidas** e podem ser lidas automaticamente com **Analisar FINE**, que preenche a coluna do banco correspondente. Se a FINE for de um banco diferente do da coluna analisada, o portal avisa — é apenas um aviso, a decisão é tua.

### 8. Enviar o relatório ao cliente e receber a escolha do banco

Usa **Escrever relatório para enviar ao cliente**. Podes gravar em rascunho ou enviar. Ao enviar, o cliente recebe o relatório com o PDF do mapa e as FINEs em anexo, mais o link da página **Simulações e Comparações**, onde escolhe o banco. O processo passa a **Simulação de Bancos Enviada**.

Quando o cliente confirma o banco nessa página, o processo passa sozinho a **Banco Selecionado**.

Se for preciso corrigir, **Reabrir escolha** limpa a decisão do cliente — mas deixa a etapa como está, para não apagar o histórico.

**Emails deste passo**

| Situação | Para quem | Assunto |
|---|---|---|
| Relatório enviado | Cliente (1.º titular) | *Relatório do seu processo de crédito {nº}* |
| Relatório enviado (cópias internas, uma por pessoa) | Consultor responsável, superior hierárquico e CEO | *Relatório do processo de crédito {nº} enviado ao cliente* |
| Cliente escolhe o banco | Gestão de Crédito, CEO, quem criou e superior | *Cliente escolheu o banco {banco} — Processo {nº}* |

### 9. Fechar o processo

A partir de **Banco Selecionado**, o avanço é manual, no cartão **Em que etapa se encontra o processo?**: as etapas são uma **grelha de caixas de seleção** — marca a etapa e prime **Guardar**.

![Cartão do lado pendente e do estado da etapa](/img/manual/processos-de-credito-etapas.png)

- **Crédito Aprovado** e **Escrituras Agendada** — marcam-se à mão por quem pode editar o processo.
- **Escriturado** — só CEO, Super Gestor(a) de Crédito ou a Gestor(a) de Crédito do processo. Não é possível escriturar um processo que ainda não chegou à submissão de documentos.
- **Cancelado** e **Descontinuado** — só CEO, Super Gestor(a) ou a Gestor(a) do processo, e **exigem sempre um motivo** (mínimo 5 caracteres), pedido numa janela própria. O mesmo motivo segue no email ao cliente.

> **Enquanto o cliente não aceitar o RGPD, o processo não avança.** Se o último pedido de consentimento continuar por assinar, qualquer etapa que não seja *Novo*, *RGPD enviado*, *Cancelado* ou *Descontinuado* é recusada com a mensagem **"Não é possível avançar com esta proposta enquanto o cliente não aceitar o RGPD."**

> **Cuidado ao premir Guardar duas vezes:** o email de mudança de etapa sai sempre que gravas, mesmo que a etapa não tenha mudado. Se voltares a gravar o mesmo estado, os destinatários internos recebem outra vez o *Estado do Financiamento: {etapa}*.

Depois da escritura, a Direção Financeira regista o financiamento em `/financeira/escriturados`, o que cria o registo que alimenta as comissões.

**Emails deste passo**

| Situação | Para quem | Assunto |
|---|---|---|
| Qualquer gravação de etapa | Gestão de Crédito, quem criou e superior | *Estado do Financiamento: {nova etapa}* |
| Escrituras Agendada (desligado por omissão — liga-se em Definições de Email) | Cliente | *Escritura agendada — os contactos do teu gestor no banco* (nome, telefone e email do gestor do banco escolhido) |
| Escrituras Agendada | Consultor do processo | *Escritura agendada — contactos do gestor do banco — Processo {nº}* |
| Escrituras Agendada sem gestor registado | Ninguém: quem mudou a etapa vê o aviso e fica uma linha no histórico | — preenche os Dados do Gestor Responsável (Bancos Mutuantes) |
| Escriturado | Gestão de Crédito, quem criou e superior | *Processo de financiamento escriturado — {nº}* |
| Escriturado | Cliente | *O teu financiamento foi escriturado* (agradecimento e pedido de avaliação) |
| Cancelado / Descontinuado | Gestão de Crédito, quem criou e superior | *Processo de financiamento cancelado — {nº}* / *… descontinuado — {nº}* |
| Cancelado / Descontinuado | Cliente | *O teu financiamento foi cancelado* / *… descontinuado* |
| Financiamento registado pela financeira | Gestão de Crédito e Direção Financeira | *Financiamento Escriturado* |

## O mapa das etapas

Cada etapa tem um **lado pendente** automático — quem tem a bola do seu lado. O cartão *De que lado estão as pendências?* segue a etapa sozinho (com a marca **Automático**), mas pode ser fixado à mão, passando a marca a **Manual**.

As etapas com **cadeado** não se marcam à mão: são o resultado de uma ação real (o cliente assinou, o cliente submeteu, a equipa aprovou, saiu o envio aos bancos, saiu o relatório, o cliente escolheu). Marcá-las manualmente saltaria os emails e os registos que lhes dão origem.

| # | Etapa | Lado pendente | Quem a produz | Como |
|---|---|---|---|---|
| 1 | Novo | Consultor | Sistema | Criação do processo (estado transitório) |
| 2 | RGPD enviado | Cliente | Sistema / equipa | Envio do pedido de RGPD; também por reenvio manual |
| 3 | RGPD Submetido | Gestão de Crédito | Sistema | Marco antigo, hoje raro — só aparece em processos que já o tinham |
| 4 | Documentos requisitados 🔒 | Cliente | Sistema | Todos os titulares assinaram o RGPD |
| 5 | Documentos em validação 🔒 | Gestão de Crédito | Sistema | O cliente submeteu os documentos |
| 6 | Documentos Aprovados 🔒 | Gestão de Crédito | Sistema | A equipa finalizou a validação com aprovação |
| 7 | Simulação banco 🔒 | Banco | Sistema | Primeiro envio real de documentação aos bancos |
| 8 | Simulação de Bancos Enviada 🔒 | Cliente | Sistema | Relatório de simulações enviado ao cliente |
| 9 | Banco Selecionado 🔒 | Banco | Cliente | O cliente confirmou o banco na página que recebeu |
| 10 | Crédito Aprovado | Gestão de Crédito | Equipa | Marcação manual |
| 11 | Escrituras Agendada | Banco | Equipa | Marcação manual |
| 12 | **Escriturado** | — (fechado) | CEO / Super Gestor(a) / Gestor(a) | Marcação manual |
| 13 | **Cancelado** | — (fechado) | CEO / Super Gestor(a) / Gestor(a), ou sistema | Marcação manual com motivo, ou 31.º dia sem documentos |
| 14 | **Descontinuado** | — (fechado) | CEO / Super Gestor(a) / Gestor(a) | Marcação manual com motivo |
| 15 | **Recusado RGPD** | — (fechado) | Só o sistema | Recusa do cliente, 8.º dia sem assinatura, ou retirada de consentimento |

> **Novo** e **RGPD Submetido** só aparecem na grelha de etapas quando são mesmo o estado atual do processo — de resto ficam escondidos, porque nenhum processo novo pára ali. **Recusado RGPD** nunca é oferecido: não se marca à mão em circunstância nenhuma.
>
> Num processo fechado (recusado, cancelado, descontinuado ou escriturado) a única alteração possível é **acrescentar notas**. Continuas a poder consultar o processo, descarregar os documentos e ver a **Comunicação do processo**.
>
> Processos antigos, anteriores ao fluxo online (sem consentimento registado), não têm cadeados: nesses, as seis etapas automáticas ficam desbloqueadas e a equipa marca-as à mão. As etapas finais (**Escriturado**, **Cancelado**, **Descontinuado**) continuam a exigir a permissão de fecho.

## Fluxo resumido

```
  Criação do processo
        |
        v   (envio do RGPD)
  RGPD enviado
        |
        v   (todos os titulares assinam)
  Documentos requisitados <--------+
        |                          |
        v   (o cliente submete)    |
  Documentos em validação          |
        |                          |
        +-- devolução ------------>+
        |   (o prazo reinicia)
        v   (a equipa aprova)
  Documentos Aprovados
        |
        v   (1.º envio aos bancos)
  Simulação banco
        |
        v   (relatório ao cliente)
  Simulação de Bancos Enviada
        |
        v   (o cliente escolhe)
  Banco Selecionado
        |
        v   (manual)
  Crédito Aprovado
        |
        v   (manual)
  Escrituras Agendada
        |
        v   (manual)
  Escriturado   [fim]


  Saídas do percurso
  ------------------
  RGPD enviado ....... Recusado RGPD  [fim]
                       (recusa ou 8.º dia)
  Doc. requisitados .. Cancelado      [fim]
                       (31.º dia sem submissão)
  Qualquer etapa ..... Cancelado ou
                       Descontinuado  [fim]
                       (manual, com motivo)
```

## Navegar no painel

Os títulos das listas aparecem em maiúsculas — **POR PRIORIDADE**, **POR ETAPA**, **POR CONSULTOR**, **POR GESTOR(A) DE CRÉDITO**, **CONCLUÍDOS**.

- **Por Prioridade** — Alta, Média e Baixa. Os processos fechados não entram nestas listas.
- **Por Etapa** — o funil, com o número de processos em cada etapa. Só **Novo** e **RGPD Submetido** desaparecem quando estão a zero; as restantes etapas mostram-se sempre, mesmo vazias.
- **Por Consultor** e **Por Gestor(a) de Crédito** — mostram apenas quem tem pendências. A lista **Por Consultor** fica-se pelos **10 primeiros**, ordenados por número de processos.
- **Concluídos** — Escriturados, Descontinuados, Cancelados e Recusados RGPD.
- Nas listas podes **arrastar o cartão** para mudar a prioridade ou o estado (apenas Super Gestor(a) de Crédito e CEO). Se arrastares para Cancelado ou Descontinuado, é pedido o motivo. Na lista **Recusados RGPD** o arrastar está desligado para toda a gente.

![Detalhe do processo: responsáveis e pendências](/img/manual/processos-de-credito-detalhe.png)

## Comunicação do processo

A caixa **Comunicação do processo** junta, numa só linha do tempo, tudo o que se disse sobre o processo: as notas da equipa, as mensagens de WhatsApp, os emails ao cliente e às pessoas envolvidas, as respostas do cliente e os emails que a plataforma envia sozinha. As entradas aparecem da mais recente para a mais antiga e a caixa atualiza-se sozinha. Cada pessoa só vê o que já podia ver no processo.

![Comunicação do processo: os três botões, os filtros e a linha do tempo](/img/manual/processos-de-credito-comunicacao.png)

### Escrever

No topo da caixa há três botões:

- **Criar nota** — abre o formulário da nota (ver abaixo).
- **Enviar WhatsApp** — abre o mesmo formulário, já preparado para seguir por WhatsApp para o cliente. Só se pode escrever ao cliente por WhatsApp nas 24 horas seguintes a uma mensagem dele (regra da Meta) e se ele autorizou o WhatsApp. Quando não é possível, o botão fica cinzento; passa o rato por cima para ver porquê e o que fazer em alternativa.
- **Enviar email** — abre a janela **Enviar email ao cliente**: escolhes os titulares (o 2.º titular é opcional), os bancos do processo e, em **Cópia**, o consultor; escreves o **Assunto** e a **Mensagem** e, se vês os documentos do processo, podes **Carregar ficheiro** ou anexar **Documentos do processo**. O topo da janela diz por onde o email sai. Cada titular recebe o seu email com o botão **Responder com o documento assinado**, que funciona sem login durante os dias indicados na janela; a cópia ao consultor e os emails aos bancos seguem sem esse botão.

Se o titular retirou o consentimento RGPD, o envio de emails fica bloqueado e o botão explica porquê.

### A nota

Ao escrever uma nota escolhes **a quem** a atribuis e **por que via** entregas o alerta — em ambos os casos são caixas de seleção, e podes marcar mais do que uma.

- **A quem queres atribuir esta nota?** — o interlocutor interno, cujo rótulo depende de quem escreve (**Gestora de Crédito** quando é o Consultor a escrever, **Consultor** quando é a Gestão de Crédito ou o CEO), **Cliente** e **Parceiro de Negócio** (só quando o processo tem um parceiro associado).
- **Por que via queres que seja entregue um alerta desta nota?** — **Email**, **Site (apenas …)** para o interlocutor interno e **WhatsApp (só ao cliente)**. Com o WhatsApp podes juntar um anexo para o cliente (PDF ou imagem JPG/PNG).

Grava com **Adicionar Nota** (ou **Anular** para desistir). Cada nota envia o email *Nova nota no processo de financiamento {nº}* à Gestão de Crédito, ao CEO, a quem criou o processo e ao superior — nunca ao próprio autor. Se escolheres o Cliente ou o Parceiro como destino, esses recebem uma versão própria da nota.

### Filtrar e procurar

Por baixo dos botões estão os filtros **Tudo**, **Notas**, **WhatsApp**, **Emails** e **Automáticos**, cada um com o número de entradas:

- **Emails** — os emails enviados ao cliente pelo botão **Enviar email**, as respostas do cliente pelo link e os emails da **caixa de email** que estão ligados ao processo.
- **Automáticos** — os emails que a plataforma envia sozinha (pedidos de RGPD e de documentos, lembretes, mudanças de etapa, relatório, avisos à equipa). É aqui que confirmas se um pedido chegou ao cliente antes de voltares a insistir.

Podes ainda pesquisar no texto e filtrar por sentido (**Recebidos**, **Enviados**, **Notas internas**), por pessoa e por período (**Hoje**, **Últimos 7 dias**, **Últimos 30 dias** ou **Escolher datas…**). Cada entrada diz quem a escreveu, por que via saiu e para quem. Um envio que falhou mostra **Não foi enviado:** e o motivo. Usa **Mais antigos** para carregar as entradas anteriores e **Expandir tudo** para abrir o texto completo.

### Respostas do cliente

Quando o cliente devolve um documento pelo botão **Responder com o documento assinado**, a resposta aparece na linha do tempo, em **Emails**, com o nome do ficheiro e o estado (**Por validar**, **Validado**, **Rejeitado**). Usa **Ver** para abrir o documento e **Validar** para o aceitar. Enquanto houver documentos assinados por validar, o número aparece ao lado dos botões. No email enviado, **Fechar link** impede o titular de enviar mais ficheiros por esse link.

## Eliminar um processo

O botão **Eliminar Processo**, no topo do detalhe, só aparece ao **CEO** e à **Super Gestor(a) de Crédito**. Pede confirmação e não se pode desfazer.

Além do processo, apaga tudo o que lhe pertence: os titulares, os documentos e a pasta de ficheiros do processo, as notas, o mapa de simulações e as FINEs, as mensagens de WhatsApp, os emails ao cliente e aos bancos, o registo de emails enviados, os consentimentos RGPD por assinar ou assinados e as notificações da equipa sobre o processo. Ficam apenas os registos de consentimentos recusados ou retirados, que servem de prova e já estão anonimizados.

## Rotinas automáticas

| Hora | O que corre |
|---|---|
| 07:00 | Recusa os RGPD sem assinatura (corre ao 8.º dia) |
| 07:05 | Cancela os processos sem submissão de documentos após 30 dias (o cancelamento corre ao 31.º dia) |
| 07:10 | Lembretes de RGPD e de documentos ao cliente |
| ao minuto | Envios aos bancos agendados e lembretes diários aos bancos (só nos processos onde foram ligados) |

## Dicas

- Os filtros por consultor e por gestor(a) mostram apenas quem tem pendências — usa-os para priorizar o acompanhamento.
- Antes de reenviares seja o que for, confirma na **Comunicação do processo**, no filtro **Automáticos**, se o email anterior já saiu.
- Uma devolução de documentos **reinicia o prazo de 30 dias** e apaga a submissão anterior: um processo devolvido e depois esquecido acaba cancelado automaticamente ao 31.º dia.
- Ao corrigires o email de um titular, o consentimento pendente é substituído e é preciso reenviar o pedido de RGPD.
- Quase todos os emails do processo podem ser ligados e desligados, e ter os destinatários alterados, em **Configurações de Email** — a exceção é o aviso *Algum banco já respondeu?*, que não tem chave de configuração.

## Referência técnica

Para quem gere as **Configurações de Email**, a correspondência entre cada email e a sua chave (e a classe que o envia):

| Chave | Classe | Destino |
|---|---|---|
| `new_funding_proposal` | `NewFundingProposalNotification` | Interno |
| `gc_process_unassigned` | `GcProcessUnassignedNotification` | Interno |
| `gc_process_assigned` | `GcProcessAssignedNotification` | Gestor(a) de Crédito |
| `gc_process_assigned_agent` | `GcProcessAssignedAgentNotification` | Agente |
| `gc_process_assigned_cm_copy` | `GcProcessAssignedCmCopyNotification` | Interno (desligado por omissão) |
| `process_assigned` | `ProcessAssignedNotification` | Interno |
| `rgpd_consent_request` | `RgpdConsentRequestNotification` | Cliente |
| `rgpd_consent_reminder` | `RgpdConsentReminderNotification` | Cliente |
| `rgpd_consent_confirmed` | `RgpdConsentConfirmedNotification` | Cliente |
| `rgpd_consent_rejected` | `RgpdConsentRejectedNotification` | Cliente |
| `rgpd_consent_expired` | `RgpdConsentExpiredNotification` | Interno |
| `funding_rgpd_signed` | `FundingRgpdSignedNotification` | Interno |
| `funding_documents_request` | `FundingDocumentsRequestNotification` | Cliente |
| `funding_documents_reminder` | `FundingDocumentsReminderNotification` | Cliente |
| `funding_documents_submitted` | `FundingDocumentsSubmittedNotification` | Interno |
| `funding_documents_approved` | `FundingDocumentsApprovedNotification` | Cliente |
| `funding_documents_rejected` | `FundingDocumentsRejectedNotification` | Cliente |
| `funding_documents_rejected_consultant` | `FundingDocumentsRejectedConsultantNotification` | Interno |
| `funding_documents_expired` | `FundingDocumentsExpiredNotification` | Cliente |
| `funding_documents_expired_consultant` | `FundingDocumentsExpiredConsultantNotification` | Interno |
| `documents_sent_to_bank` | `ProcessDocumentsToBanksMail` | Bancos |
| `bank_daily_reminder` | `ProcessDocumentsToBanksMail` (lembrete) | Bancos |
| — (não configurável) | `BankRemindersEscalationMail` | Gestor(a) de Crédito do processo |
| `client_report_sent` | `ClientReportMail` | Cliente + interno |
| `funding_bank_selected` | `FundingBankSelectedNotification` | Interno |
| `funding_stage_changed` | `FundingStageChangedNotification` | Interno |
| `funding_cancelled` | `FundingCancelledNotification` | Interno |
| `funding_cancelled_client` | `FundingCancelledClientNotification` | Cliente |
| `funding_deeded` | `FundingDeededNotification` | Interno |
| `funding_deeded_client` | `FundingDeededClientNotification` | Cliente |
| `funding_created` | `FundingCreatedNotification` | Interno |
| `process_note_added` | `ProcessNoteAddedNotification` / `ProcessNoteAlertMail` | Interno / Cliente / Parceiro |

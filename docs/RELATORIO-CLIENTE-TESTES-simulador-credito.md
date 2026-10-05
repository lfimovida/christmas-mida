# Guiões de teste do cliente — Simulador de Crédito (secção a colar em `RELATORIO-CLIENTE-TESTES.md`)

> **Para quem mantém o ficheiro mestre.** Este texto **substitui a secção do simulador de crédito** de
> `~/Desktop/RELATORIO-CLIENTE-TESTES.md` (o bloco `02-09-2026`, entradas do LF-264 / LF-1131) a partir do
> momento em que o **PR #267** (LF-100171) estiver em `main` e no ambiente de teste. Até lá, a secção antiga
> — que descreve o formulário de contacto **antes** dos resultados — continua a ser a correta para
> `lf.outsmartis.dev`. Colar as entradas abaixo tal como estão (mesma numeração e formato do resto do
> ficheiro); a entrada 1 (simulador interno) não muda com o #267 e está aqui só para a secção ficar completa.
>
> Cartões: [[LF-264]] (simulador), [[LF-1131]] (leads), [[LF-100171]] (resultados sem contactos), [[LF-100179]] (este guião).

_Funcionalidades entregues 02/09/2026 (PR #240, #243) e alteradas pelo PR #267 a pedido do Francisco. Ambiente de teste: **https://lf.outsmartis.dev** (ou o staging que te for indicado)._

---

## 1. Simulador de Crédito interno (LF-264) — sem alterações

O simulador que a equipa usa por dentro **não muda** com o PR #267: continua a produzir os 4 cenários (*Taxa
variável 6 meses, Taxa variável 12 meses, Taxa mista, Taxa fixa*) com as vistas **«1º Mês» / «Mensal» / «Anual» /
«Até fim do empréstimo»**, tal como o Mapa de Simulações da GC, e **não recolhe contactos de ninguém**.

**Como testar** (com sessão iniciada):

1. Na página inicial, em **«Navega aqui»**, clica no cartão **«Simulador de Crédito»**. *(Se entrares como CEO,
   Coordenador, Coordenador Nacional ou Diretor de Operações, o cartão está dentro de **«Gestão de Crédito»** —
   abre primeiro esse grupo.)*
2. Preenche **«Montante do empréstimo (€)»**, **«Prazo (anos)»** e a **«Data de nascimento (1.º proponente)»**
   (o **«Valor de aquisição (€)»** e o 2.º proponente são opcionais) e simula.
3. Aparecem os **4 cenários** em separadores; muda para a vista **«Anual»** e para o separador **«Taxa fixa»** —
   os valores mudam em conformidade e o seguro de vida vem cotado por cenário.
4. Enquanto a tabela de IMT não estiver confirmada em *Administração → Simulador de Crédito — Valores*, a página
   avisa **«IMT e Imposto do Selo são ESTIMATIVAS, ainda por confirmar.»**. Depois de confirmada, o aviso dá lugar a
   **«Tabela de IMT e taxas de Imposto do Selo confirmadas pela L&F»**.
5. Na página **«Simuladores»** do site, o cartão de crédito abre este simulador (e não o formulário de financiamento)
   quando tens sessão iniciada.

---

## 2. Simulador de Crédito público — resultados imediatos, sem deixar contactos (LF-264 + LF-100171)

O que mudou com o PR #267, a pedido do Francisco: **o site já não pede nome nem contactos antes de mostrar a
simulação**. A pessoa preenche só os dados do crédito e vê logo os 4 cenários. O pedido de contacto passou para
**depois** dos resultados e é **opcional** — ver a entrada 3.

**Passo 0 — ligar o simulador público (uma vez, como CEO).** Vem **desligado** de origem, por decisão do André:

1. Entra como CEO. Na página inicial abre **«Área Administrativa»** e clica no cartão **«Simulador de Crédito — Valores»**.
2. No fim da página, na secção **«Simulador público (/simular-credito)»**, marca **«Simulador público ativo»** e
   clica em **«Guardar»**.
3. *(Antes de ligares, confirma o contrário: em janela anónima, `https://lf.outsmartis.dev/simular-credito` mostra
   **«Simulador temporariamente indisponível»** e não deixa simular nada.)*

**Como testar** (em **janela anónima**, sem sessão — como um visitante do site):

1. Abre `https://lf.outsmartis.dev/simular-credito`. A página **«Simule o seu crédito»** diz logo por baixo:
   *«Sem registo e sem deixar contactos: os resultados aparecem de imediato.»*
2. O formulário tem **só** a caixa **«Dados da Simulação»**: **«Montante do empréstimo (€)»** \*, **«Valor de
   aquisição (€)»**, **«Prazo (anos)»** \*, **«Data de nascimento (1.º proponente)»** \* e **«Data de nascimento
   (2.º proponente)»**. **Não há** campos de nome, email, telefone nem caixas de consentimento neste passo.
3. Preenche, por exemplo, 180 000 € / 220 000 € / 30 anos / uma data de nascimento, e clica em
   **«Ver a minha simulação»**.
4. Abre a página **«A sua simulação»** com a frase *«Preparámos 4 cenários para um empréstimo de 180 000 € a 30
   anos.»* e os separadores **«Taxa variável 6 meses» / «Taxa variável 12 meses» / «Taxa mista» / «Taxa fixa»**,
   com as vistas **«1º Mês» / «Mensal» / «Anual»** (a vista **«Até fim do empréstimo»** só aparece se estiver
   ligada em *Simulador de Crédito — Valores*).
5. Na vista **«Mensal»** confirma que cada cenário traz a **«Mensalidade (período inicial)»**, o **«Seguro de
   Vida»** cotado no nosso simulador (ou *«indicativo indisponível»*, se o segurador não responder) e os
   **«Impostos de escritura (IMT + Selo)»** — com o mesmo aviso de ESTIMATIVAS da entrada 1 enquanto a tabela
   não for confirmada.
6. Por baixo das tabelas há o cartão **«Quer guardar esta simulação?»** com dois botões — **«Receber a simulação
   por email»** e **«Quero que um gestor me contacte»** — e, mais abaixo, os botões **«Falar com a L&F»** e
   **«Nova simulação»**. **Não toques ainda nos dois primeiros.**
7. Numa outra janela, como CEO, abre **«Área Administrativa» → «Leads do Simulador»**: a lista **não ganhou
   nenhuma lead** com esta simulação. É o ponto principal do teste — **ver os resultados não cria lead nenhuma**.
8. Clica em **«Nova simulação»**, muda o montante e simula outra vez — os resultados voltam a aparecer de
   imediato, e continua a não haver lead.

**O que NÃO deve acontecer:** nenhum pedido de nome/contacto antes dos resultados; nenhuma caixa de consentimento
no formulário da simulação; nenhuma lead em «Leads do Simulador» enquanto a pessoa só simula. As datas de
nascimento servem apenas para cotar o seguro de vida e não ficam guardadas.

---

## 3. Pedir a simulação por email ou o contacto de um gestor (LF-100171)

É **aqui**, e só aqui, que o site pede contactos — em troca de algo: receber os cenários por email e/ou o contacto
de um gestor de crédito. Só este passo grava uma lead, e só com pelo menos um contacto **e** os consentimentos.

**Antes de começar (como CEO), em «Área Administrativa» → «Configurações de Email»:** confirma que estão
**«Ativo»** os tipos **«Simulação de Crédito Enviada ao Cliente»** (novo — é o email que o cliente recebe) e
**«Nova Lead do Simulador de Crédito»** (o aviso interno, para CEO e Super Gestor(a) de Crédito). Se algum estiver
inativo, liga-o e clica em **«Guardar Todas as Configurações»**.

**Como testar** (em janela anónima, a seguir a uma simulação da entrada 2; usa um email e um telefone **teus** —
nunca contactos de clientes reais):

1. No cartão **«Quer guardar esta simulação?»**, clica em **«Quero que um gestor me contacte»**. Abre o formulário
   de contacto **por baixo dos resultados** (não substitui os cenários — continuam visíveis acima), já com a
   caixa **«Quero que um gestor de crédito me contacte»** marcada. A outra opção, **«Enviar-me esta simulação por
   email»**, fica disponível para marcar também.
2. Os campos são **«Email»**, **«Telefone»** e **«Nome (opcional)»**; o **Telefone** passa a obrigatório (\*) por
   teres pedido a chamada. Em baixo, três caixas: **«Aceito o tratamento dos meus dados pessoais…»** e **«Li e
   aceito a Política de Privacidade.»** (obrigatórias) e o consentimento de **marketing** (opcional — é o mesmo
   registo de consentimentos dos outros formulários do site).
3. **Teste negativo — sem telefone e sem consentimentos:** clica em **«Confirmar pedido»** com tudo em branco. O
   pedido **não sai** — o browser assinala o **Telefone** (obrigatório para a chamada) e, a seguir, cada uma das
   duas caixas obrigatórias por marcar. Confirma em **«Leads do Simulador»** que **continua sem lead**.
4. **Teste negativo — contacto errado para o pedido:** marca só **«Enviar-me esta simulação por email»**, desmarca
   a chamada, preenche apenas o telefone e as duas caixas, e confirma. O pedido **não sai** — agora é o **Email**
   que fica assinalado como obrigatório (\*). Continua sem lead.
5. **Teste positivo — gestor:** volta a marcar só **«Quero que um gestor de crédito me contacte»**, preenche o
   **email**, o **telefone**, o **nome** (opcional) e as duas caixas obrigatórias, e clica em **«Confirmar
   pedido»**. O cartão passa a **«Pedido registado»** com *«Um gestor de crédito vai contactá-lo em breve.»* e a
   nota *«Pode continuar a explorar os cenários acima ou fazer uma nova simulação.»*. Os cenários continuam
   visíveis acima. **Não recebes** email nenhum — não pediste a simulação por email.
6. Como CEO, em **«Leads do Simulador»** apareceu **uma** lead. Abre-a: os dados da simulação (montante, valor de
   aquisição, prazo, datas de nascimento) vêm preenchidos e o campo **«Pediu»** diz **«Contacto de um gestor de
   crédito»**.
7. Em **«Notificações»** (e no email, se o ambiente enviar) chegou o aviso **«Nova Lead do Simulador de
   Crédito»** com a frase *«Uma pessoa fez uma simulação de crédito no site e pediu para ser contactada e/ou para
   receber a simulação por email.»* e a linha **«Pediu:** contacto de um gestor de crédito».
8. **Teste positivo — email, sem duplicar a lead:** na janela anónima clica em **«Nova simulação»**, simula outra
   vez (podes mudar o montante), e no cartão escolhe **«Receber a simulação por email»**. Preenche o **mesmo
   email e o mesmo telefone** do passo 5, as duas caixas obrigatórias, e confirma. A mensagem diz *«Enviámos a
   simulação para o seu email.»* (se o ambiente de teste não tiver envio de email, diz *«Registámos o seu pedido
   para receber a simulação por email.»* — o pedido fica registado na mesma).
9. Recebes o email **«A sua simulação de crédito — Liberdade Financeira»** com os 4 cenários — cada um com
   **«Prestação mensal (período inicial)»**, **«Seguro de vida (mensal, indicativo)»** e **«Impostos de escritura
   (IMT + Selo)»** — a nota de que os impostos são estimativas e o botão **«Falar com a L&F»**. Os números são os
   mesmos da página que acabaste de ver.
10. **Dedupe:** em **«Leads do Simulador»** continua a haver **uma só lead** — dentro de **30 minutos**, o mesmo
    email **ou** o mesmo telefone (escrito de qualquer maneira: «900 000 000» e «+351900000000» são o mesmo número)
    reaproveita a lead em vez de criar outra, e fica com a simulação mais recente e com os contactos todos que a
    pessoa já deu (quem primeiro só deixou o telefone e agora deu também o email fica com os dois). No detalhe,
    **«Pediu»** passou a **«Contacto de um gestor de crédito · Receber a simulação por email»**. **Não** chegou um
    segundo aviso «Nova Lead do Simulador de Crédito» — só as leads novas avisam.
11. Com um **email diferente**, marca também o consentimento de **marketing** e confirma: nasce uma lead nova, e em
    **«Área Administrativa» → «Consentimentos de Marketing»** aparece o registo dessa pessoa (com o email de
    confirmação, como nos outros formulários do site); na lead, a coluna Marketing diz **«Por confirmar»** até o
    cliente confirmar o email. No passo 5, onde não marcaste marketing, não há registo nenhum.

**O que NÃO deve acontecer:** nenhuma lead sem pelo menos um contacto; nenhuma lead sem as duas caixas
obrigatórias; nenhum email ao cliente sem ele ter pedido **«Receber a simulação por email»**; a página de
resultados nunca desaparece por causa do formulário. **Limite a conhecer:** o mesmo endereço recebe no máximo
**3 emails da simulação por hora** (proteção contra o uso do simulador para inundar a caixa de correio de
terceiros); a partir daí o pedido fica registado na mesma e a página diz *«Registámos o seu pedido para receber a
simulação por email.»* em vez de *«Enviámos…»* — se no teste repetires o passo 8 mais de três vezes, é isto que vais
ver, e não é um erro. **Em aberto (decisão L&F):** o que o cliente recebe é um
email com os cenários, não um PDF anexo; e quando deixa só telefone o consentimento de marketing fica apenas
registado na lead.

---

## 4. Leads do Simulador (LF-1131) — o que muda com este fluxo

A listagem, o detalhe, a exportação CSV e o apagamento continuam iguais ao guião de 02/09. Quatro diferenças a
confirmar:

1. Uma lead pode **não ter nome** nem um dos contactos (**Nome** «—», **Email** ou **Telefone** vazio) — porque só é
   obrigatório um contacto (o email para receber a simulação, o telefone para a chamada). A pesquisa por nome,
   email ou telefone continua a encontrá-la.
2. O detalhe tem o campo **«Pediu»** («Contacto de um gestor de crédito», «Receber a simulação por email», ou os
   dois) — é o que a GC precisa de saber para o follow-up.
3. O aviso interno **«Nova Lead do Simulador de Crédito»** diz o que a pessoa pediu (**«Pediu: …»**), em vez de
   apenas «deixou os contactos».
4. A exportação CSV (**«Exportar CSV»**) ganhou a última coluna **«Pedido»** — **«Chamada»**, **«Email»** ou
   **«Email + Chamada»** — para a GC trabalhar a lista de quem está à espera de contacto sem abrir lead a lead.
   Nas leads anteriores a esta versão a coluna vem vazia.

**Regras a confirmar no teste:** (a) ver resultados nunca cria lead; (b) uma lead só nasce com contacto +
consentimentos; (c) o mesmo contacto, dentro de 30 minutos, não gera leads repetidas; (d) o email ao cliente só sai
com o tipo **«Simulação de Crédito Enviada ao Cliente»** ativo nas Configurações de Email.

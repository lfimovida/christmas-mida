Ecrã de administração onde se controla quais notificações por email são enviadas pelo portal e para quem.

![Configurações de Email](/img/manual/configuracoes-de-email.png)

## O que é

Permite ativar ou desativar cada tipo de email do portal (academia, comissões, financiamentos, apólices, propostas, lembretes e sistema) e definir os respetivos destinatários, por funções, por emails específicos ou por utilizador relacionado ao processo.

## Como aceder

Na Página Inicial, na **Área Administrativa**, abra o cartão **Configurações de Email** (`/admin/definicoes-email`). Disponível apenas para as funções com acesso (Diretor(a) de Marketing, CEO e Super Admin).

## Passo a passo

1. Use a **barra de pesquisa** ("Pesquisar emails...") ou o filtro **Categoria** (Todas as Categorias, academy, Comissões, Financiamentos, Leads e Simulações, Apólices, Propostas, reminders, Sistema) para encontrar a notificação.
2. As notificações aparecem agrupadas por categoria (ex.: **academy**, **Comissões**, **Financiamentos**). Clique no cabeçalho para expandir ou recolher cada grupo.
3. Em cada email, use o interruptor **Ativo** para ligar ou desligar o envio.
4. No **Tipo de Destinatário** escolha entre **Por Funções**, **Por Emails Específicos**, **Por Utilizador Relacionado** ou **Misto**. Conforme a opção, selecione as **Funções** (checkboxes), adicione **Emails Específicos** com **+ Adicionar Email**, ou escolha o **Campo do Utilizador Relacionado** (ex.: Criador da Proposta, Responsável Atribuído, Gestor(a) de Crédito).
5. Quando aplicável, ative **Incluir responsável hierárquico** ou **Incluir responsável atribuído**.
6. Use **Testar Email** ou **Testar Email (customizado)** para enviar um envio de teste e confirmar a configuração.

## Dicas

- Emails dirigidos ao cliente (ex.: confirmação RGPD, documentação validada) não permitem incluir o responsável hierárquico.
- Um papel que já não existe na lista de **Funções** de uma notificação é ignorado: os restantes destinatários recebem o email na mesma.

## Quando o servidor de email falha

Se o servidor de email deixar de responder, a plataforma não fica lenta à espera dele:

- durante **um minuto** os envios nem tentam ligar e falham logo com o motivo *servidor de email indisponível*; depois disso, um envio volta a experimentar e, se passar, tudo retoma;
- quem estava a fazer uma ação que envia um email ao cliente (por exemplo, mudar a etapa, reenviar um pedido ou escrever uma nota) vê um aviso a dizer que o email **NÃO foi enviado** e porquê. A ação em si fica gravada; o email tem de ser reenviado;
- no processo, a falha fica na **Comunicação do processo**: a entrada do email aparece com uma linha vermelha **Não foi enviado:** e o motivo. Os emails escritos com **Enviar email** estão no filtro **Emails**; os emails automáticos (pedidos, lembretes, mudanças de etapa) estão no filtro **Automáticos**;
- os lembretes agendados que não saíram ficam para a corrida seguinte.

Os emails enviados pela caixa de email de cada gestora usam o servidor dela e não entram nesta regra.


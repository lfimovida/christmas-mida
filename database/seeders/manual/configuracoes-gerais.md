Ecrã de administração onde se definem os parâmetros gerais que condicionam propostas, simuladores e a informação ao consumidor no portal.

![Configurações Gerais](/img/manual/configuracoes-gerais.png)

## O que é

Reúne, num único formulário, as configurações transversais do portal: obrigatoriedade de documentos nas propostas, valores por defeito do simulador, o seguro de vida do mapa de simulações, os dados de apólice apresentados na intermediação de crédito, o que cada cargo vê da rede e quem tem acesso à Mida e à caixa de email.

## Como aceder

Na Página Inicial, na **Área Administrativa**, abra o cartão **Configurações Gerais** (`/admin/definicoes-gerais`). Está disponível apenas para as funções com acesso (CEO e Super Admin).

## Passo a passo

1. Na secção **Propostas**, ative ou desative **Upload de CC Obrigatório (Seguros)** e **Upload de CC Obrigatório (Financiamento)** consoante queira exigir o Cartão de Cidadão na emissão. Ao desativar, os utilizadores poderão emitir sem esse upload.
2. Em **Simulador Vida Habitação**, preencha a **Euribor Padrão** (valor por defeito usado no simulador).
3. Em **Seguro de Vida no Mapa de Simulações**, escolha as opções que o mapa de simulações pede ao simulador da Real Vida quando calcula o seguro de vida. Alterar aqui não precisa de nenhuma atualização da plataforma.
4. Em **Portal da Real Vida na Página «Simuladores»**, indique o **Endereço do Portal da Real Vida**. O botão «Simular» da página inicial abre sempre a página «Simuladores»; com um endereço começado por `http://` ou `https://`, essa página mostra no fundo a alternativa «Simular no portal da Real Vida», para usar quando os simuladores da plataforma tiverem problemas.
5. Em **Intermediação de Crédito — Dados de Apólice**, preencha o **Nº Apólice Responsabilidade Civil**, a **Validade da Apólice RC**, o **Nº Contratos de Seguro (campo 12)** e a **Validade dos Contratos de Seguro (campo 13)**. Estes valores aparecem na secção "Informação ao Consumidor" da página de Financiamento; se ficarem em branco, é mostrado "a indicar brevemente".
6. Em **Âmbito de visibilidade por cargo**, escolha para cada cargo (por exemplo, Diretor de Equipa, Diretor Distrital Júnior, Diretor de Operações) entre **Equipa própria e superior direto** e **Rede inteira**. Decide o que esse cargo vê da rede no organograma, no separador Equipa do dashboard e na lista de candidatos do Recrutamento; no(a) Diretor(a) de Operações decide também o âmbito do seu dashboard.
7. Em **Quem vê a Mida**, marque os cargos que têm a assistente disponível (**Selecionar todos** / **Limpar**). Sem nenhum cargo escolhido, ninguém vê a Mida.
8. Em **Quem vê a caixa de email**, marque os cargos da gestão de crédito que veem a página **Email** e a sua caixa (ver o artigo *Caixa de email*). Por omissão, só o CEO. Sem nenhum cargo escolhido, ninguém vê a caixa de email.
9. Em **Voz da Mida**, escolha a voz em português europeu usada pela assistente.
10. Clique em **Guardar Alterações** para aplicar.

![Bloco «Quem vê a caixa de email»](/img/manual/configuracoes-gerais-caixa-de-email.png)

## Dicas

- As alterações afetam todos os utilizadores, por isso confirme os valores antes de guardar.
- Tirar um cargo de **Quem vê a caixa de email** esconde a caixa a esse cargo mas não apaga as caixas já ligadas; quem não está na lista continua a enviar emails ao cliente pela plataforma, como antes.

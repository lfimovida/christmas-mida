O ecrã Gerar Comissões permite calcular as comissões de um mês a partir dos ficheiros da Real Vida Seguros.

![Gerar comissões](/img/manual/gerar-comissoes.png)

## O que é
A ferramenta que processa os ficheiros RVS de um determinado mês, gera as comissões correspondentes e disponibiliza cada mês para validação e publicação para a equipa.

## Como aceder
Na Página Inicial, na área **Gestão Financeira**, abra o cartão **Gerar comissões** (caminho `/comissoes/gerar`). Fica visível apenas para as funções com acesso.

## Passo a passo
1. Na secção **Ficheiros Real Vida Seguros**, arraste os ficheiros RVS para a zona indicada ou clique para os selecionar (aceita PDF do Extrato mais .xls, .xlsx e .csv, até 16MB cada).
2. Em **Data para gerar as comissões**, defina o **Mês** e o **Ano** a processar.
3. Se necessário, ative **Usar taxas atuais (ignorar histórico)** para calcular com as taxas em vigor em vez das que vigoravam no mês selecionado.
4. Clique em **Gerar comissões** para iniciar o cálculo.
5. Na secção **Comissões Geradas**, clique num mês para validar os resultados e consultar o número de comissões e o total líquido.
6. Utilize **Publicar** para disponibilizar o mês à equipa ou **Despublicar** para o retirar.

## Meses publicados e meses pagos
- **Mês publicado** — ao escolher um mês já publicado, o ecrã mostra *"Este mês já está publicado."* e o botão passa a **Mês publicado — despublicar primeiro**. Para regenerar, despublique primeiro o mês em **Comissões Geradas**.
- **Mês pago** — se o mês já tem comissões pagas ou recibos carregados, o ecrã mostra *"Este mês já foi pago."* e o botão passa a **Mês pago — não pode ser regenerado**. Aqui não há forma de regenerar: isso repunha as comissões em «Pendente de Recibo» e apagava os recibos dos agentes.

## Comissão de coordenação nacional
A comissão de rede do Coordenador(a) Nacional é calculada sobre a produção de **toda a empresa** no mês, com as taxas definidas para o Coordenador Nacional em **Configurações de Comissões** (base e complementar). Ficam fora da base:
- as apólices do próprio coordenador, que lhe são pagas como agente;
- as apólices de **todos** os Coordenadores Nacionais desse mês — os coordenadores não ganham uns sobre os outros.

Conta como Coordenador(a) Nacional de um mês quem tem esse cargo no **último dia do mês**. Como qualquer apólice muda esta base, a geração inclui sempre os Coordenadores Nacionais.

## Dicas
- Os ficheiros são identificados pelo nome e, quando o nome não chega, pelo conteúdo — não é preciso renomeá-los.
- Cada mês na lista indica o estado (Por publicar ou Publicada), o que facilita o acompanhamento do que já foi disponibilizado.

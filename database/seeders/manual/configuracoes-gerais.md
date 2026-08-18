Ecrã de administração onde se definem os parâmetros gerais que condicionam propostas, simuladores e a informação ao consumidor no portal.

![Configurações Gerais](/img/manual/configuracoes-gerais.png)

## O que é

Reúne, num único formulário, as configurações transversais do portal: obrigatoriedade de documentos nas propostas, valores por defeito do simulador e os dados de apólice apresentados na intermediação de crédito.

## Como aceder

Na Página Inicial, na **Área Administrativa**, abra o cartão **Configurações Gerais** (`/admin/definicoes-gerais`). Está disponível apenas para as funções com acesso (CEO e Super Admin).

## Passo a passo

1. Na secção **Propostas**, ative ou desative **Upload de CC Obrigatório (Seguros)** e **Upload de CC Obrigatório (Financiamento)** consoante queira exigir o Cartão de Cidadão na emissão. Ao desativar, os utilizadores poderão emitir sem esse upload.
2. Em **Simulador Vida Habitação**, preencha a **Euribor Padrão** (valor por defeito usado no simulador).
3. Em **Botão "Simular" na Página Inicial**, indique as **URL de Redirecionamento** para o modo normal e para o modo god. Pode ser um nome de rota (ex.: `simulate`) ou uma URL externa.
4. Em **Intermediação de Crédito — Dados de Apólice**, preencha o **Nº e Validade da Apólice de Responsabilidade Civil** e o **Nº e Validade dos Contratos de Seguro** (campos 12 e 13). Estes valores aparecem na secção "Informação ao Consumidor" da página de Financiamento; se ficarem em branco, é mostrado "a indicar brevemente".
5. Clique em **Guardar Alterações** para aplicar.

## Dicas

- As alterações afetam todos os utilizadores, por isso confirme os valores antes de guardar.

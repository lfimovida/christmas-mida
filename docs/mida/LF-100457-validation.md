## Integração validada para publicação — 22/10/2026

Integração local com dois pais na branch deste PR: HEAD anterior e
`d78f1ca7bcdc4de08e314328bd132fef64794867`. Não é um merge do PR para main. O SHA publicado é registado na
descrição do PR após confirmação remota; não houve deploy nem ativação.

Referência anterior preservada: árvore `d7e14528f48a2bf1fb84ecee14e325b94503e64b`.
Nova árvore integrada antes desta atualização documental: `fde4a7eb6ac0cdfad691fa5ed76a3d9dff6f2834`.
Sem novos conflitos; preservadas as resoluções anteriores. O delta da main inclui
#651 (visibilidade por proprietário), #683 (cartões por papel) e a correção do fixture.

### Evidência executada nesta integração

- PHP crítico: **180 testes / 2715 asserções, PASS**, zero falhas, erros ou skips.
  Inclui visibilidade por proprietário, coerência cartões/rotas/papéis e fluxos específicos deste PR.
  Depreciações de metadata PHPUnit herdadas da main continuam por resolver.
- Integração temporária com #643 `2ce774073a1381ac17ce26db65c6d8aa395efe95`:
  **58 testes / 1218 asserções, PASS**, cenários bancários,
  inventário e expurgo de logs. #643 não foi importado nem alterado.
- JS nativo: **49 aprovados e 23 falhas baseline** do helper Windows de `homepageRoleCards`.
  As mesmas 23 falhas ocorrem na main exata. Uma cópia temporária do harness,
  adaptando apenas separadores Windows em `replaceModules`, executou **24/24 PASS**
  na main e nos dois PRs. Testes, asserções e produto versionados não foram alterados.
- PHP lint **41/41**, Pint dirigido **3/3**, build Vite e diff check do patch contra a main: PASS.
  Persistem avisos de assets/fontes, Browserslist, classe ambígua e chunks no build.

### Evidência anterior reutilizada e limites

As suites completas de tickets/emails/RGPD executadas com a main `b87a98166`
permanecem evidência histórica: o novo delta não altera os algoritmos de resumos,
fontes, permissões de emails, estado/atribuição de tickets, migrations ou expurgo.
Os pontos partilhados alterados foram revistos e os testes afetados repetidos.
Não se apresenta esta reutilização como nova execução integral.

A falha de inventário `proposals.bank_selected_scenario_fingerprint` permanece na
branch sem #643; foi reproduzida na main anterior e esses ficheiros não mudaram
no delta atual. A execução temporária com #643 passa; não se declara corrigida
neste PR. A falha visual `cantoInferiorDireito`, observada na validação do #561 e
reproduzida identicamente na main anterior, não foi corrigida nem repetida nesta ronda.
O diff check global contra o HEAD antigo pode acusar whitespace de ficheiros
herdados e byte-idênticos à main; o patch próprio contra `d78f1ca7b` passa.

Todos os testes DB usaram `APP_ENV=testing`, MySQL `test_lf_seguros`, preflight,
`SELECT DATABASE()` e lock exclusivo; fontes sintéticas e providers simulados.
Não foram enviados dados reais ou executadas chamadas reais a modelos.

### MED-1 resolvida; MED-2 antes da ativação

A MIDA não altera automaticamente estado ou atribuição: resposta, escalada,
falha, retry e feedback negativo mantêm ambos. A matriz de regressão permanece
coberta; notificações aos gestores e escalada humana mantêm-se. «Resolveu» é
uma ação explícita do autor. `MIDA_TICKET_AUTO_SUPPORT_ENABLED=false` por omissão.

O worker da ligação `mida_tickets` / fila `mida-tickets` é requisito obrigatório
antes de ativar, não um impedimento à publicação do código. Container separado
é apenas proposta técnica, não implementada: mesma imagem/release e cache/DB,
reinício e escala independentes do HTTP, isolamento das chamadas demoradas.
Validar supervisão, consumo, backlog, falhas e encerramento gracioso;
`--timeout=240 --tries=3`, inferior ao `retry_after=660`. Não provisionar produção.
A combinação temporária com #643 integrou sem conflitos; não é dependência
funcional dos tickets, mas resolve a falha RGPD baseline ainda ausente na main.

---

## Registos de validação anteriores

Os estados de publicação e referências à main nas secções seguintes são históricos;
a secção acima e o SHA confirmado na descrição do PR são a referência desta ronda.

# LF-100457 — candidato a revisão

## Validação executável para publicação — 22/10/2026

MED-1 validada: a MIDA preserva estado e atribuição em resposta, escalamento,
falha e retry; «não resolveu» encaminha sem transição automática. As notificações
aos gestores mantêm-se. «Resolveu» continua a ser uma decisão explícita do autor.

O commit autorizado contém apenas os seis ficheiros revistos desta correção.
A integração foi executada em cópias reais das árvores, com autoload confirmado,
contra `main` `b87a98166a696818c523054873bf41e99d431862` e #643 `2ce774073a1381ac17ce26db65c6d8aa395efe95`, sem modificar essas branches.
O código de #643 não é duplicado neste PR.

| Execução PHP | Resultado |
| --- | --- |
| Branch publicável, suporte automático | 82 testes / 761 asserções, todos aprovados |
| Tickets + main | 224 testes / 2590 asserções, uma falha de baseline |
| Tickets + main + #643 | 342 testes / 3275 asserções, todos aprovados |
| Main exata, caso de inventário | 1 teste / 1 asserção, mesma falha reproduzida |

Zero erros ou skips em todas as execuções. A falha isolada é
`RgpdRetentionInventoryTest::test_every_free_text_column_is_classified`, para
`proposals.bank_selected_scenario_fingerprint`. A combinação com #643 passou
efetivamente os testes de inventário, expurgo e cenários bancários; a correção
permanece em #643, sem alegar que foi corrigida por MED-1.

JS na árvore combinada: **29/29 aprovados** (tickets, guarda visual e cenários
bancários). PHP lint: **27/27**; Pint dos três PHP alterados aprovado; build Vite
da árvore combinada concluído com exit 0, com avisos existentes de assets/chunks.
`git diff --check` aprovado. O teste visual adicional da main
`cantoInferiorDireito` tem limitações Windows e uma asserção reproduzida com
métricas idênticas na main e na candidata de Emails; permanece baseline não
corrigida, documentada em LF-100455.

As execuções destrutivas confirmaram `APP_ENV=testing`, driver/ligação MySQL e
`SELECT DATABASE() = test_lf_seguros`, com lock para serialização. HTTP/modelos
sintéticos, sem chamadas Azure reais ou dados de clientes.

**MED-2 continua requisito de deploy/ativação:** worker operacional na ligação
`mida_tickets`, fila `mida-tickets`, com supervisão, cache partilhada, timeout e
monitorização validados. Um container separado é uma **proposta técnica ainda
não implementada**, descrita em `LF-100457-automatic-support.md`.
`MIDA_TICKET_AUTO_SUPPORT_ENABLED=false` continua por omissão. Nenhuma flag de
ambiente foi alterada; sem merge para main, deploy ou provisionamento.

O SHA exato publicado é registado na descrição do PR após confirmação do remoto.
Evidência local ignorada: `tmp/publication-22oct/database-results.json`, XML/logs
das árvores materializadas e resultados JS/build. Revisão adversarial pendente.
As secções seguintes preservam o histórico das rondas anteriores.

## Histórico — preparação local de 22/10/2026

**MED-1 resolvida localmente, por publicar:** removida a transição automática
OPEN → IN_REVIEW do worker e do encaminhamento após «não resolveu». Respostas,
escalamentos, falhas e retries preservam estado e atribuição. Comentários MIDA
não registam transições; a proveniência conserva o mesmo estado de origem/destino.
A notificação aos gestores mantém-se. Apenas a ação explícita «resolveu» do autor
continua a alterar o estado para Resolvido; a MIDA não decide essa alteração.

**MED-2 é requisito antes da ativação:** worker operacional da ligação
`mida_tickets`, fila `mida-tickets`, com cache partilhada, supervisão, timeout,
recuperação e monitorização validados. Manter `MIDA_TICKET_AUTO_SUPPORT_ENABLED=false`.
Propõe-se um container separado, com a mesma imagem/release, para isolar chamadas
demoradas e permitir reinício/escala independentes do HTTP. A proposta detalhada
está em `LF-100457-automatic-support.md`; não foi implementada nem provisionada.

Compatibilidade estrutural verificada com `main` `8feb8c0f3` e #643 `2ce774073`,
individual e cumulativamente, por `git merge-tree` e aplicação da correção num
index temporário: sem conflitos. Nenhum merge real foi efetuado. As alterações
RGPD de #643 são preservadas, sem as copiar para este PR. A falha conhecida do
inventário `proposals.bank_selected_scenario_fingerprint` ainda existe na main;
#643 contém a classificação/expurgo que a resolve. Não é dependência funcional
do suporte a tickets. A compatibilidade estrutural não substitui testes da
futura integração; os testes desta ronda usam a branch do PR com MED-1 local.

Sem commit, push, merge, deploy ou ativação de ambientes. O código remoto do PR
continua em `271341aa6` até publicação autorizada das alterações locais.

Validação final desta ronda: **82 testes / 761 asserções de suporte automático,
todos aprovados**. Inclui matriz de estado aberto/em análise, com/sem responsável,
aviso ao autor ligado/desligado, resposta/escalamento/falha e repetição do job;
o feedback negativo cobre ambos os estados e atribuições. As regressões de
tickets humanos, sugestões, parser/JSON mode, process-link, papéis, visibilidade,
navegação e autorização somam **142 testes / 1829 asserções: 141 aprovados e a
única falha conhecida do inventário RGPD acima**. Total: 224 testes, 223 aprovados,
2590 asserções. O primeiro ensaio detetou um namespace errado no atributo
DataProvider dos testes novos; foi corrigido e os 82 testes passaram na execução
final. Nenhuma falha de produto exclusiva desta correção foi encontrada.

JS de tickets: 10/10 aprovados. Pint e sintaxe PHP: 3/3 ficheiros aprovados;
`git diff --check` aprovado. PHPUnit confirmou `APP_ENV=testing`, ligação/driver
MySQL e `SELECT DATABASE() = test_lf_seguros` antes de cada execução, com lock
para serializar acesso. Autoload verificado na candidata, notificações sintéticas,
mailer array e sem chamadas Azure reais. Evidência local ignorada em
`tmp/med1-focused-final.xml` e `tmp/med1-regressions.xml`. Não foram executados
worker externo, piloto com modelo real nem testes da árvore integrada.

## Comportamento e segurança

O gestor prepara uma sugestão interna curta, em PT-PT, fundamentada no manual publicado e autorizado para o autor do ticket. A resposta e as fontes são separadas; as passagens verificadas ficam numa secção expansível. O Markdown é apresentado sem HTML e com links limitados às fontes autorizadas.

O parser mantém um contrato JSON fechado. Tickets usam o JSON mode Azure existente, até 700 tokens de saída e uma única tentativa de chat, sem fallback de formato. Uma análise elegível usa no máximo um embedding e um chat no ambiente de avaliação; as guardas prévias e a reutilização de uma geração válida podem evitar chamadas. Locks e tokens de geração impedem pedidos simultâneos ou repetidos; uma reanálise intencional continua possível.

Até três passagens da mesma fonte são verificadas literalmente e por ordem. Uma pergunta parcialmente documentada pode receber orientação limitada à parte suportada, identificando explicitamente o que a documentação não permite confirmar e recomendando suporte humano. Ausência de documentação não prova impossibilidade. Sinais de segurança, ações, terceiros, contradições ou confiança insuficiente continuam a encaminhar. Relevância semântica e cobertura dependem também do modelo e da revisão humana.

Pedidos ambíguos ou técnicos indicam ao gestor os esclarecimentos úteis: passo atual, ação tentada e mensagem apresentada, se existir. Não se inferem causas nem se cria um fluxo de conversação.

**Publicação automática desligada por omissão:** `MIDA_TICKET_AUTO_SUPPORT_ENABLED=false`, `MIDA_TICKET_INFORM_ESCALATION=false`, regras aprovadas vazias. A avaliação validou sugestões internas; não autoriza ligar respostas automáticas em DEV. Gerar uma sugestão não publica comentários, não atribui, não muda estado e não notifica externamente. O mecanismo automático existente só pode ser ativado após validação separada e aprovação de regras/fontes.

`MIDA_TICKET_DRAFTS_ENABLED=false` também é o valor por omissão. Fontes e papéis são revalidados, e alterações materiais invalidam sugestões. A purga RGPD elimina explicitamente os dados associados; não se adicionam FKs a tabelas `mida_*`.

## Validação manual comunicada pelo responsável

Dados exclusivamente fictícios; Azure real, antes dos ajustes finais de redação. TK-15: resposta direta; TK-16: documentação insuficiente; TK-17/TK-19: perguntas compostas após correção; TK-18: instruções documentadas; TK-20: encaminhamento seguro após correção JSON; TK-21: parte documentada e reconhecimento da limitação. Todos aprovados pelo responsável. A nova redação da limitação e a ajuda de esclarecimento foram verificadas offline, sem nova inferência.

As fixtures versionadas são exemplos sintéticos mínimos para regressão, incluindo JSON malformado e citações separadas. Ledgers, contadores, IDs de pedidos Azure, configurações privadas, bases, logs, seeds e ferramentas locais de avaliação ficam fora do candidato a PR.

## Validação em DEV e rollback

1. Rever migrations aditivas de `support_tickets` e `support_ticket_comments` e efetuar backup conforme o procedimento DEV.
2. Manter ambas as flags automáticas desligadas e as regras vazias. Confirmar mailer/notificações adequados antes do ensaio. A avaliação local com mailer `array` não valida entrega de notificações em DEV.
3. Confirmar MIDA, audiência e deployment Azure autorizado com JSON mode; artigos publicados, incluídos e indexados para os papéis corretos. Usar cache persistente com locks entre processos.
4. Só depois ativar os rascunhos internos para gestores autorizados e repetir pergunta documentada/composta, cobertura parcial, falta de informação, ambiguidade, falha/retry e deduplicação. Verificar fontes, permissões, F5 e ausência de efeitos públicos.
5. Validar consumo com limites/quota e observabilidade DEV. O orçamento de 150 pedidos/10 € foi uma guarda exclusiva da avaliação local e não é distribuído como configuração de produto.
6. Em rollback, desligar os rascunhos e o suporte automático antes de voltar à versão anterior. As colunas aditivas podem permanecer para preservar evidência; executar `down` apenas com backup e decisão explícita, pois elimina os dados das colunas.

Não há dependência funcional de LF-100455. As duas branches alteram serviços MIDA, configuração e limpeza RGPD comuns: rever e testar a integração antes da segunda entrega.

## Resultado automático final

Na candidata integrada com `main` `dfc12942c`: **185 testes PHP / 2106 asserções**, incluindo parser/JSON mode, perguntas compostas, cobertura limitada, fontes, permissões, duplicação, encaminhamento, persistência, suporte automático desligado, process-link, papéis/visibilidade, inventário RGPD e FINE. **3 testes JS**, build Vite, lint PHP dos 27 ficheiros alterados, Pint dirigido e `git diff --check` aprovados. PHPUnit correu apenas em MySQL `test_lf_seguros`, `APP_ENV=testing`, com guardas e execução serializada. Sem chamadas Azure.

A falha anterior de FINE era do teste: o executável falso tinha shebang Bash, incompatível com Windows. O teste usa agora `.bat` no Windows e mantém Bash no Linux. Todos os 17 testes FINE passaram; não houve alteração no produto FINE. Os builds mantêm avisos preexistentes de assets e chunks grandes.

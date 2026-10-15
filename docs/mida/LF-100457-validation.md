# LF-100457 — candidato a revisão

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

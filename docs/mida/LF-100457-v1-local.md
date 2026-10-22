# LF-100457 — V1 de suporte automático a tickets

## Fluxo

- A criação de uma **Dúvida** agenda análise assíncrona na ligação `mida_tickets`, fila `mida-tickets`. Outras categorias mantêm o atendimento humano existente.
- Pesquisa perguntas livres em qualquer área do manual publicado, incluído na MIDA e autorizado ao autor. Não há lista fixa de artigos, perguntas ou áreas.
- O modelo recebe os cargos efetivos do autor. Artigos curtos usam o corpo atual; artigos longos usam excertos recuperados, verificados literalmente contra a versão atual e limitados a 6000 caracteres por artigo.
- Só publica uma resposta `how_to/high` com cobertura integral, informação suficiente, citação verificada e ausência de riscos, contradições ou necessidade humana. Semelhança semântica não comprova uma solução.
- Sem cobertura integral ou perante falha, encaminha para humano; não publica uma solução parcial ou especulativa. Pedidos técnicos, ações administrativas e dados privados de processos/clientes não são resolvidos automaticamente por este fluxo.
- A resposta fica identificada como MIDA, com fonte separada, notificação ao autor e atualização da conversa enquanto o job está pendente.
- Só o autor pode dar feedback: **Resolveu** regista a escolha e passa a Resolvido, sem fechar; **Não resolveu** conserva estado, atribuição e resposta/histórico e notifica o suporte (decisão de 22/10, MED-1). Duarte pode continuar o atendimento normalmente.

## Segurança e robustez

Permissões, publicação, inclusão, versão da fonte e contexto são revalidados antes da publicação. Locks, fingerprints, chave única e estado persistido evitam duplicados, feedback repetido, loops e publicação após intervenção humana, alteração, fecho ou remoção.

O cliente de tickets mantém JSON estrito, uma chamada de chat por análise e teto de 700 tokens, sem fallback ou retry automático do provider. Respostas incompletas, citações inválidas e falhas de transporte encaminham em segurança. O contexto segue em UTF-8 legível; não há ferramentas de consulta de processos/clientes neste fluxo.

As mensagens da conversa, humanas ou automáticas, renderizam Markdown através de `react-markdown` e `remark-gfm`, já existentes. Suportam negrito, itálico, listas, parágrafos e quebras de linha. HTML é ignorado, imagens não são carregadas e os links admitem apenas HTTP(S), caminhos internos de raiz e âncoras. Links externos usam `noopener noreferrer`. Código é apresentado como texto, sem execução. O conteúdo persistido não é alterado.

## Configuração e ativação

`MIDA_TICKET_AUTO_SUPPORT_ENABLED=false` mantém a publicação automática desligada por omissão. `MIDA_TICKET_INFORM_ESCALATION=false` controla a mensagem de encaminhamento. A antiga lista de regras por artigo deixou de ser usada.

A ativação em DEV ou produção exige autorização própria, manual corretamente publicado/indexado, permissões verificadas, migrations aditivas aplicadas e worker dedicado operacional. Usar cache persistente com locks. O timeout do worker deve ser inferior ao `retry_after` da ligação dedicada. Não é necessário alterar a fila global dos restantes fluxos.

Para suspender publicação, desligar o kill switch e gerir/reiniciar os workers conforme o ambiente. As respostas já publicadas mantêm o feedback necessário para encaminhar ao suporte. Não é concedida ativação global por este PR.

## Validação

- Backend V1: **194 testes PHP / 2234 asserções, PASS**, na base de testes isolada. Inclui fontes, cargos/revogações, cobertura parcial, citações, estados, feedback, notificações, concorrência, retries, permissões, process-link, visibilidade, navegação e RGPD.
- Frontend final: **9 testes JS, PASS**, incluindo Markdown, quebras de linha/listas, mensagens antigas, identidade humana/MIDA, fontes, links seguros, XSS, feedback e polling.
- Build Vite, lint PHP e verificação do diff: PASS. Pint dirigido aos ficheiros específicos: PASS; desvios de formatação já existentes no ficheiro global de rotas foram preservados. Mantêm-se avisos anteriores do build sobre assets/fontes e tamanho de chunks.
- Azure real validado com dados fictícios: resposta automática sobre tickets; feedback positivo/negativo; continuação humana; documentos e crédito com fontes verificadas; pergunta parcialmente documentada sobre comissões encaminhada sem inventar solução.
- A ronda de cobertura do manual pesquisou três áreas distintas e usou um lote de indexação e seis pedidos de análise, todos HTTP 200, sem retries. Não houve chamadas Azure para corrigir Markdown.
- O responsável concluiu a validação manual da V1 com contas fictícias de autor e suporte. As evidências operacionais privadas, credenciais, configurações locais, bases e logs ficam fora do repositório.
- A resposta de crédito existente foi conferida visualmente no browser após o build final: negrito sem asteriscos, identificação MIDA, fonte e botões preservados. Sem alteração do conteúdo persistido.

## Limitações

A V1 ancora cada resposta numa fonte. Perguntas sem cobertura integral nos excertos recuperados, incluindo alguns casos de artigos longos ou de combinação de artigos, seguem para humano. A citação literal, por si só, não demonstra relevância semântica: a decisão conservadora do modelo e a validação funcional continuam necessárias.

As notas históricas de validação e integração do PR estão em `docs/mida/LF-100457-validation.md`. A integração com os PRs de Emails/F01 exige preservar os contratos comuns de provider, RGPD, fontes e concorrência; não foi feita nesta alteração. Sem merge, deploy ou ativação global.

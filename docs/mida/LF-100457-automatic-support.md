# LF-100457 — Análise de tickets com revisão humana obrigatória

Este é o runbook do comportamento corrigido do #612. As descrições antigas de
publicação por catálogo, regras aprovadas ou composição literal do artigo não
descrevem esta versão. `config/mida_ticket_support.php` contém apenas
`enabled` e `inform_escalation`; não existe catálogo de perguntas/regras.

**Todo o texto gerado pelo modelo é uma sugestão interna e exige revisão
humana.** O job não publica esse texto, mesmo com a flag de análise automática
ligada, confiança alta e uma citação válida.

## 1. Dois percursos

### Análise agendada na abertura

`SupportTicketController::store()` guarda o ticket/anexo pelo fluxo normal.
Para a categoria `duvida`, com a flag própria ativa, reclama o agendamento
atomicamente e envia `AnalyzeSupportTicket` após commit. O payload da fila
contém ID e fingerprint; o pedido HTTP de criação não chama embeddings nem o
modelo.

O job consulta o manual autorizado e pode conservar uma sugestão interna em
`mida_suggestion`. Quando há uma sugestão, encaminha para suporte humano com
motivo `human_review_required`; nos restantes casos conserva o motivo de
encaminhamento adequado. A automação fica `escalated`, sem alterar o estado
ou a atribuição do ticket.

Uma citação prova apenas que o texto ocorre na fonte. Não demonstra que a
resposta decorre semanticamente dessa passagem, cobre toda a pergunta ou cumpre
português de Portugal. `requires_human_review` é sempre verdadeiro nas
sugestões do modelo e não é uma autorização de publicação.

### Análise pedida pelo gestor

CEO/SuperAdmin com acesso MIDA e a flag de rascunhos podem pedir
`POST /admin/tickets/{ticket}/mida-sugestao`. O painel é interno: o autor do
ticket não vê a sugestão. Gerá-la não publica comentário, não avisa o autor e
não resolve nem atribui o ticket.

O gestor confronta a sugestão com a pergunta e os originais, confirma a
cobertura, os passos autorizados ao papel do autor e pt-PT, e utiliza o
formulário humano existente. Deve corrigir ou descartar afirmações sem suporte,
promessas, decisões inventadas e texto noutra língua. A confiança do modelo
não substitui essa revisão.

## 2. Guardas e minimização antes das chamadas externas

Os dois percursos encaminham para humanos, antes de pesquisa e modelo,
tickets ligados a processos, com anexos/conversa que exijam análise, categorias
técnicas, pedidos de segurança/autorização ou manipulação reconhecida.

A guarda de dados pessoais atua **antes das duas fronteiras**:
`MidaManualService::search()` pode enviar a pergunta a embeddings; proteger
apenas o prompt final deixaria essa primeira transmissão desprotegida.
Inputs que correspondam às guardas de contexto pessoal, identificadores
reconhecíveis, identidade conhecida do autor ou sequências suspeitas de nomes
próprios são encaminhados sem chamadas de pesquisa/modelo. O texto original
permanece no ticket para análise humana. Não se carregam dados de processos ou
de outros utilizadores para tentar anonimizar.

As guardas são heurísticas conservadoras, **não DLP nem garantia de
anonimização**. Nomes de terceiros em minúsculas, sem contexto identificável, e
outros dados livres podem escapar; termos legítimos podem provocar
encaminhamento excessivo. Perguntas sem correspondência nas guardas ainda
podem enviar título/descrição para pesquisa e modelo. Não afirmar que esse
texto está livre de dados pessoais. Uma garantia absoluta exigiria input
limitado e revisto localmente ou ausência de chamadas externas.

A pesquisa usa os papéis atuais do **autor**, não os privilégios do gestor.
Fontes são artigos publicados, incluídos na MIDA e autorizados, relidos na
versão atual. Passagens e hashes dão proveniência/versão, não validação
editorial. O modelo recebe ticket/fontes como dados não fiáveis, sem
ferramentas, histórico do chat ou consultas a processos.

JSON inválido, truncagem, ferramentas solicitadas, fontes/citações inválidas
ou flags de risco encaminham para humanos. Uma sugestão estruturalmente válida
continua sujeita a revisão humana.

## 3. Flags e providers

| Configuração | Efeito |
| --- | --- |
| `MIDA_TICKET_AUTO_SUPPORT_ENABLED=false` | Impede agendamento/processamento do job; valor por omissão, a manter até autorização. |
| `MIDA_TICKET_DRAFTS_ENABLED=false` | Desliga a geração manual, além dos gates existentes de acesso MIDA/gestão. |
| `MIDA_TICKET_INFORM_ESCALATION=false` | Não acrescenta aviso automático ao autor; valor por omissão. |
| `MIDA_ENABLED` | Disponibilidade MIDA para análise; não substitui as flags específicas. |

A flag de análise agendada **não ativa publicação de texto do modelo**. Uma
futura publicação exige desenho, revisão, testes e autorização próprios; não
basta mudar configuração.

Tickets usam o provider próprio de `ticket_drafts`; mudar o chat não muda
automaticamente os tickets. A pesquisa semântica continua dependente de
embeddings Azure. Routing/consumidores pertencem ao #761; esta correção não
altera factory, adapters ou regras do #763. A disponibilidade real depende da
configuração dos serviços escolhidos e do corpus autorizado.

Nenhuma flag ou credencial foi alterada nesta correção. Não configurar um
provider só para conseguir que um teste passe.

## 4. Comentários e notificações

O encaminhamento conserva motivo/proveniência em `mida_automation` e mostra
«Suporte humano necessário» na lista/detalhe. Notifica o responsável atribuído
se ainda for gestor válido; sem responsável válido, notifica CEO/SuperAdmin.
Não atribui automaticamente o ticket.

Se, numa etapa operacional futura autorizada,
`MIDA_TICKET_INFORM_ESCALATION=true`, pode publicar apenas o aviso estático:

> O seu pedido necessita de análise pela equipa de suporte. A equipa irá continuar a análise.

Este aviso pt-PT não contém solução nem texto do modelo. Também avisa o autor
no sino. Com a flag desligada, o job não cria esse comentário nem aviso
adicional ao autor. Os avisos normais da criação mantêm o fluxo existente.

Avisos automáticos usam apenas o sino, IDs determinísticos, referência, estado
e link; não incluem título, descrição ou corpo. O job não introduz emails
automáticos. Respostas humanas mantêm as configurações/notificações existentes.

Comentários MIDA publicados por versões anteriores e respetivos feedbacks
não são apagados nem reescritos por esta correção. «Não resolveu» continua a
encaminhar sem mudar estado/atribuição; «resolveu» continua a ser uma ação
explícita do autor. Preservar histórico não valida retroativamente essas
respostas antigas.

## 5. Fila, concorrência, recuperação e RGPD

- Ligação `mida_tickets`, fila `mida-tickets`, driver database; a fila global
  permanece `sync`. Sem worker dedicado, agendar não prova processamento.
- Cache persistente partilhada entre workers é necessária para locks. Cache
  `array` é apenas para testes locais.
- Job: timeout 240 s; locks 600 s; `retry_after=660`. Se a última tentativa
  terminar com lock ocupado, existe encaminhamento diferido sem modelo.
- Claims, fingerprints, locks de linha e auditoria terminal evitam repetir
  análise/encaminhamento. IDs determinísticos permitem retomar notificações
  sem duplicar comentários ou chamadas ao modelo.
- Conteúdo, estado, atribuição, conversa, papel ou fonte alterados invalidam
  trabalho pendente; o resultado é revalidado antes de persistir.
- Falha ao enfileirar não perde o ticket nem chama o modelo no pedido HTTP:
  conserva o fluxo humano e os avisos normais de criação.
- Logs/`failed_jobs` não devem receber corpos de ticket, respostas brutas,
  exceções com bindings pessoais ou credenciais.

A migration exige InnoDB em `support_tickets` e `support_ticket_comments`.
Não converte `mida_*`, não acrescenta FKs nem depende de cascades. O rollback
protege comentários de sistema existentes. A retirada de consentimento limpa
sugestões, auditoria/proveniência e corpos/anexos pelos lifecycles existentes;
a chave técnica de deduplicação não contém texto pessoal.

## 6. Findings e condições de aceitação

| Finding | Política corrigida |
| --- | --- |
| F1 — citação verdadeira com resposta infundada | Texto do modelo fica interno; revisão humana confronta pergunta, resposta e fontes. |
| F2 — dados pessoais no texto livre | Guardas antes de pesquisa/embeddings e modelo; inputs identificados vão para humanos sem chamadas externas. Persistem os limites heurísticos descritos acima. |
| F3 — resposta fora de pt-PT | Nenhuma saída do modelo é publicada; revisão editorial humana obrigatória. O único aviso automático possível é texto estático pt-PT. |
| F4 — runbook desatualizado | Este documento substitui o contrato antigo de regras/catálogo e publicação literal. Essa configuração não existe nesta versão. |

As regressões devem provar que citações verdadeiras mas irrelevantes,
respostas inventadas e respostas em inglês não produzem comentários com texto
gerado, mesmo com confiança alta. Devem verificar sugestão interna e
encaminhamento, guardas pessoais no título/descrição antes das duas chamadas,
isolamento por autor, mudanças de contexto/fontes, retries e notificações
idempotentes.

Os testes usam base exclusiva, pesquisa/providers simulados e dados
sintéticos. O runner confirma ambiente `testing`, ligação mysql, base
exclusiva, porta/datadir e autoload antes de testes destrutivos. HTTP não
simulado e serviços reais permanecem bloqueados. Números/evidências da execução
pertencem ao relatório da correção, sem reutilizar contagens históricas deste
runbook.

Antes de qualquer operação futura:
1. Rever diff/resultados locais e aceitar os limites de privacidade/revisão.
2. Validar migrations/engines, cache, worker, supervisão, recuperação e
   acompanhamento de backlog/falhas num plano autorizado.
3. Avaliar qualidade real e interface só num piloto separado, aprovado e
   sintético.
4. Manter flags desligadas até autorização específica. Merge técnico não
   autoriza ativação.

Este documento não executa nem autoriza migrations, workers, chamadas pagas,
alterações de configuração, merge, push ou deploy.

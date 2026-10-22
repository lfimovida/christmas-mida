# LF-100444 / PR #589 — integração e validação local, 22/10/2026

Estado no final da preparação, antes da publicação: **READY local para revisão humana e preparação da publicação**. Sem
falhas próprias pendentes nas validações executadas. A publicação continua a
depender da autorização do utilizador; não constitui aprovação para merge ou
ativação. O PR remoto ainda conserva o head original e não contém estas correções.

## Cópia de trabalho e âmbito

- Branch local: `codex/lf-100444-final-review-21oct`, worktree isolada
  `lf-100444-final-review-21oct`.
- Head original do PR: `1524f059f53d644815f942ee5500ba6c290c156e`.
- Main integrada: `77af4763a06b9cee49181fa514214f9bb57b34a6`, confirmada novamente
  no remoto em 22/10. Não permaneceu na referência antiga `51b7234c`.
- Integração local sem commit. Conflitos resolvidos em
  `RgpdConsentWithdrawalService.php`, `SecondHolderService.php` e
  `RgpdRetentionInventoryTest.php`.
- Preservados a anonimização de empresa/NIF/email, o expurgo das notificações
  antes dos consentimentos e as classificações de inventário entretanto na main.
- A primeira worktree `lf-100444-review-21oct` foi preservada. Alterações de origem
  concorrente nessa cópia motivaram um snapshot verificado e esta segunda cópia;
  o snapshot inicial e respetivo manifesto permanecem em temporários locais.
- O diff de revisão é contra a main integrada. As alterações da main no index
  do merge não representam funcionalidades adicionais deste PR.
- Diff final: 63 ficheiros, dos quais 59 PHP e quatro relatórios/documentação F01;
  sem ficheiros frontend, temporários ou correspondências no scanner de padrões
  de credenciais e credenciais locais longas. Os temporários não são versionados.
- Sem alterações ao #561, #612, Meetings, DEV ou produção; sem commit, push,
  atualização do PR remoto, merge na main ou deploy.

## Findings anteriores e correções verificáveis

| Problema | Resolução atual | Cobertura principal |
| --- | --- | --- |
| Resultado antigo receber a versão posterior à remoção de um titular | Versões capturadas antes da leitura; tokens tardios não são renovados; mutações de leads capturam também o processo convertido | `MidaToolSourceFenceTest`, `MidaSecondHolderRemovalTest` |
| Histórico ou model preparado restituir bytes expurgados | Releitura dos campos persistidos, cache apenas dentro de `readMessages`, serialização sob a fence do dono | `MidaLegacyRevocationReadTest`, `MidaHistoryBatchTest` |
| Memórias históricas adquirirem confiança numa leitura | Registo de lifecycle apenas numa escrita validada; recall consulta a ligação independente | `MidaUnprovenHistoryTest`, `MidaMemoryHistoryRegressionTest` |
| Legado sem proveniência continuar a alimentar a MIDA | Oculto na apresentação e excluído dos prompts; títulos opacos apresentados genericamente; sem atribuição fictícia de origem | `MidaUnprovenHistoryTest`, `MidaOpaqueLegacyTest` |
| Perda de cargo/permissão durante uma resposta | Identidade independente no início do turno, fingerprint dos cargos e autorização atual na leitura/emissão/escrita | `MidaSourceRoleRevocationTest`, `MidaRoundThreeChatTest` |
| Desativação ampla das tools contrariar o comportamento pedido | Tools mantidas com guards nativos e regras de oferta das páginas; leitores privados recebem comprovativos do servidor | `MidaAndreDecisionsTest`, `MidaUntrackedToolsTest`, testes existentes de roles/scoping |
| Fontes sem lifecycle de processo serem reutilizadas após eliminação | Comprovativos do resultado autorizado, dono e cargo; releitura local sem mutações; invalidação e limpeza física na leitura | `MidaAndreDecisionsTest`, `MidaToolEvidencePrivacyTest` |
| Expurgo de A destruir uma linha independente B | Comprovativos por linha para leads/notificações e separação da síntese indivisível; plano RGPD inclui leads convertidas depois da conversa | `MidaToolEvidencePrivacyTest` |
| Argumentos cifrados sobreviverem ao expurgo | Herança das origens do prompt; remoção de comprovativos/argumentos de processos, memórias e leads expurgados; reconstrução dos comprovativos após forget | `MidaToolEvidencePrivacyTest` |
| Validar um preview com o estado posterior à leitura | Hash do resultado efetivamente lido; manual conserva o stamp anterior à pesquisa; mutações nunca são repetidas para validar | `MidaToolEvidencePrivacyTest`, `MidaMemoryEvidenceTest` |
| Uma tool receber argumentos derivados de contexto entretanto revogado | Revalidação antes de cada tool, incluindo pesquisa externa | `MidaToolEvidencePrivacyTest`, normal e streaming |
| Transporte ignorar o orçamento restante | Timeouts limitados ao deadline, retry limitado, verificações de cancelamento e fechamento do reader em `finally` | `MidaTurnTransportBudgetTest`, `MidaStreamingProviderTest` |
| Título privado não ser descoberto pelo accessor de apresentação | Matching RGPD utiliza o valor persistido original | `MidaArchivedOwnerPurgeTest`, `RgpdPurgeGapsTest` |

Os relatórios das rondas 2 e 3 conservam a evidência histórica. As suas limitações
e resultados descrevem aqueles tips; esta tabela e a validação abaixo descrevem
o código local atual. Não se afirma uma nova aprovação adversarial de terceiros.

## Retenção e decisões funcionais

O contexto recebido do agente do André em TalkBawt foi verificado contra as regras
locais: quarentena com a retenção das conversas, sem prazo separado mais longo;
tools alinhadas com a oferta da plataforma, sem shutdown geral. A implementação
mantém essas duas opções conservando as proteções de autorização e expurgo.

Não há prazo em dias para conversas definido no repositório. A eliminação explícita
de uma conversa elimina as mensagens/fragmentos e as memórias sem proveniência do
seu dono; preferências novas validadas mantêm a política remember/forget existente.
Nenhuma leitura torna uma memória antiga confiável. Uma futura janela máxima ou
compactação de tombstones requer uma política própria; não se elimina uma fence
necessária a escritores antigos por mera idade.

## Contratos F01 para o #561

Mantidos os entrypoints de snapshot, escrita, leitura, current, purge e coordenação
de erasure. Os parâmetros novos de comprovativos são opcionais. O plano de expurgo
pode incluir `lead_ids`; consumidores e planos antigos continuam aceites sem esse
campo. Nenhuma dependência ou migration adicional foi acrescentada nesta intervenção.

Novas tools do #561 têm de continuar a registar os processos tocados, preservar o
token anterior à leitura e consumir a renderização validada. Não devem conservar
ou emitir os bytes de `prepareMessages` fora de `readMessages`, nem ler diretamente
conteúdo bruto para construir prompts. Não foi integrado código do #561.

## Validação

Runner local: `tmp/run-review-tests.php`, com autoload da própria worktree, providers
falsos e bloqueio de pedidos HTTP externos. Confirma antes de PHPUnit:
`APP_ENV=testing`, MySQL local, `SELECT DATABASE()=test_lf_seguros`, config cache
ausente e lock exclusivo da base de testes. Nenhum teste usa a base da aplicação.
O manifesto frontend existente é apenas lido através de junction; não foi escrito.

Resultados consolidados: **833 casos distintos, 830 aprovados, uma falha já
existente na main e dois live evals opt-in desativados; zero erros**. Isto é a
consolidação de uma bateria integrada e revalidações focadas posteriores, não
uma execução única de 833 testes. Não se repetiu a bateria extensa após correções
pequenas cobertas pelas classes afetadas.

| Execução | Resultado efetivo | Evidência local em `tmp/` |
| --- | --- | --- |
| Integrada MIDA/RGPD/F01 | 832 testes, 7 719 asserções, 18 falhas, zero erros, dois skips; 17 falhas próprias corrigidas posteriormente | `final-integrated-77af4763.xml` |
| Revalidação de todas as classes com falhas próprias, memórias e permissões | 242 testes, 2 158 asserções; 241 aprovados e uma incompatibilidade de texto do prompt de conta inativa | `final-regressions-focused.xml` |
| Invariantes do prompt após o último ajuste | 12/12, 625 asserções | `final-prompt-invariants.xml` |
| Memórias, streaming, links de processos, cargos, capabilities e visibilidade | 89/89, 803 asserções | `final-memory-role-contracts.xml` |
| PHP lint | 59/59 | `php-lint-review.json` |
| Pint | 44/44 ficheiros sem os 15 problemas de estilo preexistentes e reproduzidos na main | `pint-review.txt` |
| Diff e âmbito | `git diff --check` aprovado, zero caminhos unmerged, sem temporários/segredos detetados no diff F01 | `final-scope-audit.json` |

`consolidated-validation.json` reconcilia cada caso pelo nome da classe/teste;
o resultado posterior substitui o anterior. A única failure remanescente é a do
inventário abaixo. As provas de concorrência passaram com duas ligações reais em
InnoDB e MyISAM; a espera limitada da mesma fonte mediu 2 012 ms, contra 26 ms
num recurso independente. Estes tempos são locais e não um benchmark de produção.

As falhas de catálogo expuseram duas restrições excessivas, removidas: documentação
geral de produtos continua disponível independentemente do wizard de seguros, e
a carteira segue a página de comissões sem exigir a flag do wizard. As consultas
privadas de apólices e as ações de seguros mantêm os respetivos guards de página.
Os fixtures que esperam essas ações declaram agora a permissão explicitamente.
O prompt de conta inativa deixa de anunciar tools indisponíveis.

A comparação já executada na main `77af4763` passou 69 de 70 casos funcionais
(1 133 asserções). A única falha é o inventário de
`proposals.bank_selected_scenario_fingerprint`; o mesmo campo falha no PR. Não é
corrigido aqui. XML local: `tmp/main-functional-77af4763.xml` na worktree de baseline.

As execuções intermédias ficam nos XML locais e não são apresentadas como sucesso
final. Foram corrigidas as fixtures de proveniência conhecida e a interceção de
concorrência para `executeForChat`; conservaram-se as asserções de ausência de bytes
revogados e de sobrevivência das fontes independentes. O fixture de CEO que espera
tools de seguros declara agora essa permissão de página explicitamente.

Sem diff JS/frontend; não se repete build ou testes JS extensos para código não
alterado. A bateria integrada exclui testes Meetings/finance de Meetings, auditoria
visual de produção e testes de compose não relacionados; não equivale a toda a
suite do repositório. Live evals são opt-in e não são ativados.

## Limites para a revisão humana

- Sínteses A+B são indivisíveis; só as linhas produzidas pelo servidor têm expurgo
  independente. Fragmentos de um processo não são separáveis por titular nesta V1.
- Quarentena não é apagamento físico global. Fontes privadas fora do processo são
  revalidadas no consumo; a limpeza física dos derivados ocorre nessa leitura.
- A invalidação do manual usa hash do corpus local completo. O replay dos outros
  leitores é apenas de consultas locais autorizadas. O custo com dados reais e
  tráfego real não foi medido, nem houve chamadas pagas ou validação em DEV.
- Memórias e respostas com comprovativos ficam buffered. Um read PSR ou flush SSE
  bloqueado pode exceder o deadline até devolver controlo; não há promessa de
  cancelamento duro nem possibilidade de retirar bytes já recebidos pelo cliente.
- Aplicação/rollback das migrations e recuperação de `pending_erasure` seguem
  [o contrato de lifecycle](mida-f01-lifecycle.md). Não existe worker novo de
  reconciliação ou compactação automática de fences.

Próxima ação: autorizar commit e publicação desta branch isolada na branch do PR,
confirmando novamente os heads remotos para preservar trabalho de terceiros.
Descrição preparada localmente em `tmp/PR-description-update.md`; não foi aplicada
ao GitHub. Depois da publicação, pedir revisão humana/adversarial do commit exato
ao André, sem atribuir outra conta nem forçar permissões.

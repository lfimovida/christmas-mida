# LF-100444 — F01 — ronda 3

Continuação exclusiva do tip `0d367b5606c0c08da15299b5fc5ded2ed9342295`, na branch `codex/lf-100444-compliance-rgpd`, PR #589. Baseline `main`: `3669d321062f225807da92556c61d856ab97ccef`. Sem merge, deploy, alteração de configuração remota ou alterações aos trabalhos #561, #587, #588 e Email Context V1.

## Findings e contratos

### Legado opaco

As quatro regressões originais eram respostas sem proveniência numa conversa que utilizou uma memória privada posteriormente expurgada. A descoberta usa ligações explícitas às memórias, antes de apagar essas ligações; não infere processos por datas nem cria ligações fictícias. Withdrawal/hard-delete expurgam as linhas opacas dessas conversas, preservando linhas com dependências explícitas, incluindo `memory_ids=[]`, fragmentos independentes e conversas de outros utilizadores.

A fence durável precede a destruição dos bytes. O plano adicional de linhas legadas é limpo antes de desaparecerem os seus elementos de descoberta, sob os locks do processo e dos respetivos donos. A eliminação continua por linha/fragmento; não elimina a conversa.

Remover um titular de um processo ainda autorizado invalida derivados comprovados e memórias identificadas, preservando histórico sem associação comprovada. Esta distinção preserva a regressão da ronda 2 para histórico independente.

**Limitação explícita:** uma linha antiga sem qualquer ligação, nome/número identificável ou memória associada não permite provar se contém informação privada ou independente. A ronda não atribui uma origem a esses bytes. O histórico opaco fica fora de todos os novos prompts, mesmo em follow-ups genéricos, evitando produzir novos derivados sem proveniência. A apresentação de linhas antigas sem evidência continua sujeita à descoberta já existente; o expurgo conservador de conversas comprovadamente afetadas pode remover linhas antigas independentes sem metadados. Não existe reconstrução fiável universal. A política requer avaliação adversarial explícita.

### HIGH4 — geração por turno

Uma descoberta de tools em lote é seguida por uma síntese agregada; não existe chamada adicional por processo. A resposta principal deixa de ser descartada. A síntese possui a união de todas as fontes privadas realmente fornecidas ao provider: o modelo não escolhe as suas próprias dependências. Retirar qualquer fonte dessa síntese remove-a integralmente. As linhas de apresentação produzidas pelo servidor, separadas por processo, mantêm proveniência individual e podem sobreviver ao expurgo de outra fonte.

Uma pergunta nova não herda todos os processos históricos. Follow-ups explícitos importam apenas os processos ligados à última resposta; linhas opacas nunca entram nos prompts. Os snapshots são recolhidos apenas para processos ainda não capturados no turno. Um snapshot inválido fica em zero, impedindo obter um token novo para um resultado tardio.

Listas continuam a usar apresentação determinística e uma chamada. Um pedido a um processo usa apenas a síntese principal. Pedidos agregados usam uma síntese e linhas das fontes, sem gerar respostas LLM separadas. O limite existente de iterações mantém-se; o pedido final sem tools também respeita a verificação de deadline. Prompts serializados acima de 96 000 bytes são recusados, sem descartar dependências silenciosamente.

Medições com providers simulados e fixtures sintéticas de 1/10/20 processos nos dois tips, incluindo consultas das conexões principal e lifecycle gate:

| Processos | Provider antes | Provider depois | Fragmentos antes/depois | SQL antes/depois |
|---:|---:|---:|---:|---:|
| 1 | 3 | 2 | 1 / 1 | 60 / 76 |
| 10 | 12 | 2 | 10 / 11 | 537 / 504 |
| 20 | 22 | 2 | 20 / 21 | 1 447 / 964 |

As consultas adicionais do caso de um processo coordenam descoberta antiga, renderização e invalidação. Os resultados SQL incluem `SHOW SESSION STATUS`; comparam a mesma sonda nos dois tips com provider simulado, não um perfil de Azure real. A medição depois inclui a verificação da coluna de pending erasure e a revalidação antes do provider. Não houve chamadas Azure live nem medição de custos reais. As linhas adicionais nos lotes preservam fontes independentes após expurgo da síntese.

### Streaming privado

Deltas com contexto de processos são emitidos durante a geração, revalidando dono, roles, permissões e versões de todas as fontes antes de cada emissão. A validação e o callback SSE partilham locks curtos; a chamada ao Azure fica fora desses locks. A invalidação aborta o provider e impede persistência tardia. A resposta persistida e o evento `done` são renderizados novamente sob coordenação das fontes e do dono, sem reutilizar conteúdo capturado antes do expurgo.

Planeamento baseado exclusivamente em memórias permanece buffered: `remember`/`forget` pode invalidar o próprio prompt, pelo que emitir a confirmação antiga antes dessa operação quebraria a proteção anti-resurrection. O cenário existente de atualização seguida de revogação continua a devolver apenas `Removido`.

**Limitações técnicas:** o deadline é verificado antes/depois do provider e em cada delta. A API atual do provider não recebe o deadline restante; uma leitura HTTP bloqueada sem deltas pode esperar pelo timeout de transporte existente (60 s normal/120 s streaming). O limite de bytes não é um tokenizer específico do deployment. Interromper uma ligação é validado por `connection_aborted()` e por um emitter simulado que lança; não houve navegador real ou proxy remoto. Um flush SSE pode prolongar o lock local se o cliente bloquear. Separar a validação da emissão abriria uma janela de fuga; alterar transportes/shared provider exige outra prova antes de afirmar um limite rígido de latência.

Proposta para impor o prazo no transporte: transmitir deadline absoluto e cancelamento ao contrato do provider, limitar os timeouts de ligação/leitura ao orçamento restante e fechar o reader quando o cliente cancela. A revalidação deve continuar no ponto de emissão, incluindo testes de navegador/proxy e escrita limitada antes de considerar desacoplar o flush. Para streaming de planeamento exclusivamente com memórias, seria necessária uma fase buffered de tools seguida de uma síntese final com tools desativados e versões congeladas; o custo e a compatibilidade desse contrato exigem avaliação própria. Estas alterações não foram aplicadas nesta ronda.

### Locks RGPD

O lock global foi substituído por recursos de processo e dono, com namespace da base. A lease durável de erasure permanece por processo. A ordem é processo antes de utilizador e ordem lexical estável dentro da categoria, independente da ordem dos argumentos. Aquisições reentrantes partilham a instância scoped por request/job. Uma aquisição aninhada inversa é recusada. Aquisição parcial, exceção e cancelamento libertam os locks em `finally`; timeout continua a ser erro relevante, sem supressão.

Descoberta de mensagens acontece depois de adquirir o processo. A conexão autocommit gate vê linhas committed posteriores a um snapshot REPEATABLE READ, enquanto a conexão principal também vê as suas linhas uncommitted e tabelas temporárias MyISAM. A descoberta não adquire row locks antes dos advisory locks dos donos. Reescrever uma mensagem A+B com apenas B coordena também as ligações antigas de A; uma descoberta alterada é recusada antes de destruir bytes.

Memórias usam os donos reais e as dependências técnicas persistidas, incluindo a lista de IDs das memórias dos fragmentos, para manter descoberta após eliminação da memória. A renderização em lote recarrega campos persistidos sob o lock do dono: uma instância antiga não restaura bytes após a remoção das ligações. Nenhuma tabela/foreign key/migração nova foi introduzida.

Consumidores: snapshot/current/write/question, leitura em lote/renderização, emissão SSE, alteração de memórias, eliminação de conversa, begin/finish/rollback/reconcile erasure. O serviço RGPD, ProcessErasureService e SecondHolderService continuam a utilizar o mesmo lifecycle, incluindo CAS/fingerprint/lease e rollback da ronda 2.

A concorrência adicional usa subprocessos e tabelas partilhadas, confirmando os motores InnoDB e MyISAM antes das fixtures. No ramo MyISAM, apenas duas foreign keys históricas do fixture são removidas e quatro tabelas vazias convertidas, exclusivamente em `test_lf_seguros`; a próxima preparação reconstrói o schema. As tabelas de lifecycle durável mantêm InnoDB. A validação de ambiente, base efetiva, host local e config cache acontece antes de o trait poder migrar/truncar.

## Validação

A auditoria final reproduziu uma janela adicional no primeiro `get_process_documents_status`: a remoção do segundo titular pode concluir e restaurar o processo autorizado numa versão nova antes de chegar o resultado antigo da tool. A versão é agora capturada antes de ler titulares/documentos e devolvida em metadados exclusivos do servidor; o chat nunca a substitui por uma versão posterior. O contexto é revalidado antes de cada chamada subsequente ao provider, libertando os locks antes de Azure. A reprodução original falhou (duas chamadas em vez de uma); a cobertura verifica ID/número e resposta normal/streaming, recusa o payload antigo e mantém novas leituras autorizadas do titular restante. As listas de processos/leads/notificações não leem os documentos ou campos de titulares eliminados por esta operação; não foi aplicado um redesenho das tools.

Preflight efetivo: `APP_ENV=testing`, `DB_CONNECTION=mysql`, `DB_DATABASE=test_lf_seguros`, `SELECT DATABASE()=test_lf_seguros`, endpoint local 3306/MariaDB 11.4.12, config cache ausente. A primeira preflight confirmou zero linhas nas tabelas de negócio. Uma execução de fixtures committed deixou exclusivamente os seus dados sintéticos; uma auditoria read-only comprovou zero linhas inesperadas antes da repetição. Nenhuma base DEV/produção foi alterada.

Comando base local, a partir da raiz do workspace:

```text
php -d memory_limit=512M -d extension=pdo_sqlite .codex/lf-100444-r2-10-tests.php lf-100444-07-10 <filtro/ficheiro> --log-junit .codex/<resultado>.xml
```

Execuções focadas: 87 testes/612 asserções; após reforço da leitura, 64/497; coordenação de fontes antigas e fence, 46/352; expurgo legado após fence, 40/321. Todas estas execuções passaram. A sonda antes/depois passou nos dois tips, 3 testes/3 asserções cada. As primeiras execuções de trabalho falharam; os logs locais conservam esses resultados e as correções subsequentes.

A bateria focada final passou com 118 testes/824 asserções, incluindo os cenários SQLite de navegação/histórico sem fontes privadas e o follow-up «E o que achas?». A leitura continua a recarregar bytes persistidos; no harness sem schema de fragmentos usa o formato legado. Somente o harness não-MySQL sem processos/memórias pode emitir sem lifecycle de utilizador persistido. O caminho MySQL e todos os contextos privados mantêm as validações existentes.

Após a correção da primeira leitura documental, a bateria focada passou com 181 testes/2 048 asserções. A execução adicional passou com 7 testes/39 asserções: quatro variantes de ID/número e normal/streaming, mais os três tamanhos da mesma sonda usada no tip anterior. Ambos os comandos passaram sem failures/errors/skipped.

A verificação adicional de concorrência InnoDB/MyISAM e deduplicação passou com 5 testes/118 asserções. Operações independentes: leitura/escrita InnoDB 90/62 ms; MyISAM 100/47 ms. A operação sobre a mesma fonte aguarda o timeout limitado e só prossegue após release. Withdrawal/hard-delete usam o serviço/endpoint real; a escrita com token antigo continua recusada e o processo independente sobrevive. O teste de consulta repetida confirmou a deduplicação já existente, sem nova implementação.

Regressões novas cobrem síntese agregada, 1/10/20 processos, não herdar processos numa pergunta geral, proveniência mista, expurgo seletivo, InnoDB/MyISAM, memória revogada, modelos carregados antes do expurgo, callback/emitter cancelado, duas conexões reais, aquisição parcial, timeout e reescrita de mensagens partilhadas. Withdrawal/hard-delete antes do primeiro delta e durante geração, alteração real de permissões, erro e deadline são simulados através dos serviços/endpoints reais com provider falso. Os testes da ronda 2 e inventário são executados na bateria completa.

As asserções das quatro falhas originais sobre legado opaco permanecem intactas. Fixtures de geração foram atualizadas para o novo contrato de uma síntese com união de fontes e linhas determinísticas: mantêm a ausência de bytes privados depois do expurgo e a preservação de B/dados gerais. A pergunta simbólica do teste de follow-up passou a uma instrução real em português para exercitar o protocolo explícito.

Sintaxe PHP nos 16 ficheiros e `git diff --check` passaram. Pint passou nos 15 ficheiros de produção/teste verificados; `AppServiceProvider.php` mantém o mesmo problema de estilo já reproduzido no tip anterior, sem formatação ampla de código alheio. Sem alterações frontend, build/JS não foi repetido.

Ficheiros de produção alterados: `MidaChatService.php`, `MidaFragmentStore.php`, `MidaProvenance.php`, `MidaToolRegistry.php`, `RgpdConsentWithdrawalService.php`, `MidaController.php` e o registo scoped em `AppServiceProvider.php`. Cobertura: quatro testes existentes de fragmentos/proveniência/follow-up/segundo titular, quatro novos ficheiros de cenários da ronda 3 e o worker sintético de concorrência. Este relatório é o único ficheiro adicional fora de produção/testes.

A bateria final `Rgpd|Mida` terminou com **882 testes, 874 passed, 1 failure, 5 errors, 2 skipped e 8 390 asserções** (2 warnings/81 deprecations). A comparação por classe e caso confirmou exatamente as mesmas seis ocorrências failed/error do baseline válido de `main`: 747 testes, 739 passed, 1 failure, 5 errors, 2 skipped, 7 413 asserções. **Zero regressões exclusivas da F01; as quatro failures de legado desapareceram.** A failure é `MidaVisualProductionAuditTest::test_new_requests_detect_same_size_and_mtime_corruption`; os cinco errors são `ComposeEnvDefaultsTest` no harness Windows. Os dois skipped são live evals opt-in não ativados.

Na execução final, operações independentes de leitura/escrita demoraram 178/61 ms em InnoDB e 57/67 ms em MyISAM. A prova separada de contenção mediu 32 ms para recurso independente e 2 005 ms até timeout sobre a mesma fonte. Leitura em lote de 22 mensagens: 17 consultas (26 no endpoint de apresentação), face a 663 sem lote, com 1 e 22 processos distintos. `MidaProcessLinkTest`: 10 testes/31 asserções, sem falhas. `RgpdRetentionInventoryTest`: 11/768, sem falhas.

Comandos finais: runner local acima com `--filter 'Rgpd|Mida'`; focada com `--filter 'MidaRoundThree|MidaSecondHolderRemoval|MidaDocumentReview|MidaRgpdProvenance|MidaTurnContextRegression|MidaMemory|MidaProcessLink|MidaLifecycle|MidaRole|MidaVisibility|MidaStreaming|MidaOpaqueLegacy|MidaFragmentStore|RgpdRetentionInventory'`; variante documental/sonda com os dois ficheiros e `--filter 'first_document_lookup|synthetic_batch'`. Logs/XML permanecem locais em `.codex/lf-100444-r3-source-binding-full.*`, `lf-100444-r3-source-binding-focused.*` e `lf-100444-r3-first-read-final.*`, sem publicar dados, credenciais ou dumps.

## Estado de revisão

**NOT READY** até avaliação e aceitação adversarial explícita das políticas de legado e das limitações do streaming/transportes. A bateria está concluída sem novas regressões face ao baseline. Não existe aprovação nova de Opus no SHA da ronda 2 no momento da preparação desta ronda. O novo tip será comunicado com resultados efetivos e pedido de duas revisões, sem pedido de merge/deploy.

#561 e Email Context V1 devem continuar a registar processos tocados no mecanismo existente e respeitar as versões, fence e cleanup da F01. A síntese com múltiplas dependências fica nos metadados técnicos ocultos da mensagem; consumidores de fragmentos devem usar a renderização validada, sem ler o conteúdo bruto diretamente. Não houve alteração aos tools desses trabalhos.

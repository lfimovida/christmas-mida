# LF-100455 — validação para revisão do PR #561

## Estado funcional

Resumo individual, por período e desde a última visita usam o provider Azure existente sobre emails locais autorizados. Mantêm-se anonimização, limites de fontes/caracteres, cobertura parcial explícita, ausência de decisões inventadas, persistência, deduplicação e retry intencional. Alterar apenas leitura/`updated_at` não invalida conteúdo; alterações materiais, ownership e permissões continuam a invalidar.

O responsável aprovou manualmente com Azure real e mensagens profissionais fictícias: email individual, conversas relacionadas, conversa longa de 12 mensagens, prazos contraditórios, assuntos independentes, cobertura parcial, F5 e mensagens informativas sem decisões. Esta revisão não executou novas inferências nem modificou o algoritmo de resumos.

## Dependências e isolamento da entrega

Atualizar o PR #561 existente, sem criar outro. A candidata preserva o head remoto publicado `564d5ff49` como antecessor, integra `main` `dfc12942c` e incorpora apenas código, migrations, testes e documentação. Os ambientes manuais originais ficam preservados.

O PR #589 continua a ser uma dependência de revisão: F01/RGPD, contexto e proveniência, lifecycle, queries privadas e purga MyISAM são partilhados. A candidata contém os pré-requisitos locais que os resumos validados utilizavam; isso não implica que #589 esteja aprovado ou integrado em main. Rever a ordem #589 → #561 e reconciliar os ficheiros partilhados quando #589 mudar, evitando duplicar ou perder as garantias de privacidade. A integração e os testes devem ser repetidos antes de merge se os heads avançarem.

Não existe dependência funcional dos Tickets. Ambas as candidatas alteram configuração, provider e serviços MIDA comuns; rever a integração antes da segunda entrega.

Ferramentas `tools/mida-evaluation` e `tools/mida-email-context`, configs privadas, ledgers, logs, bases sintéticas e artefactos `.codex` ficam fora do diff funcional. Só ficam fixtures sintéticas mínimas necessárias às regressões. Nenhuma dependência Composer/npm foi adicionada para esta preparação.

## DEV e rollback

1. Manter `PROCESS_EMAIL_AI_SUMMARIES=false` até validar migrations, deployment MIDA/Azure, audiência, permissões, consentimento e isolamento por utilizador/processo.
2. Rever os pré-requisitos #589 antes da sequência de migrations; tabelas `mida_*` podem ser MyISAM, sem FKs/cascades. Aplicar o schema antes de servir o código.
3. Validar resumo individual/período/desde visita, cobertura parcial, contradições, F5/leitura, mudança de utilizador, unlink/withdrawal e falha/retry com mensagens sintéticas autorizadas.
4. Usar mailer e integrações locais de desenvolvimento controlados. Gerar resumos não envia mensagens nem executa IMAP; este ensaio não autoriza envios ou leitura de caixas reais.
5. Confirmar locks persistentes, polling, cleanup e consumo/quota Azure em DEV; o ledger local de avaliação não é um controlo distribuído de produção.
6. Para suspender, desligar a flag, preservando schema e cleanup. Para rollback, voltar primeiro ao código anterior; só reverter migrations com backup e decisão explícita, pois elimina resumos/derivados e marcadores. Não elimina os emails originais.

## Resultado automático final

Cobertura de **355 cenários PHP**, com execução retomada após interrupção do servidor: 318 passaram na execução inicial; uma expectativa antiga de contexto foi corrigida e passou com 11 asserções; os 36 restantes passaram com 405 asserções. Não se apresenta isto como uma segunda execução integral ininterrupta.

O teste antigo esperava invalidação por leitura, contrariando a persistência material já aprovada. Foi atualizado apenas o teste: leitura mantém as versões materiais, alterações de assunto continuam a invalidar e hashes históricos incompatíveis são rejeitados. O algoritmo dos resumos não foi alterado nesta revisão.

Inclui resumos HTTP/lifecycle, privacidade, autorização, MyISAM, concorrência com processos reais, falhas/retry, links/purga, papéis/visibilidade e os pré-requisitos F01/RGPD afetados. **44 testes JS**, build Vite, lint dos 61 PHP alterados, Pint dirigido e diff check aprovados. Execução exclusivamente em `APP_ENV=testing`, MySQL `test_lf_seguros`, serializada e com guardas antes de operações destrutivas. Não houve novas chamadas Azure nem envios externos.

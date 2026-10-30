# Primeiro ensaio Zoom autorizado — protocolo

Roteiros atuais separados para Francisco + MIDA e, depois, Francisco + André + MIDA: [fecho V1](../../docs/lf-100512-100513-v1-2026-10-20.md). Áudio sem vídeo, avisos auditáveis e cargos da V1 prevalecem sobre as questões históricas abaixo; a fonte real de autoridade ainda falta.

Ver também o [handoff de pré-captação](../../docs/lf-100512-100513-pre-capture-2026-10-20.md), que descreve o estado implementado e as decisões necessárias antes de qualquer GO.

Estado: **não executar / NO-GO**. A versão atual mantém a captação real bloqueada em código. Este protocolo não autoriza deploy, credenciais, gravação, emails ou acesso a fornecedores. Reutiliza a interface UX validada; não exige outro ciclo geral de ensaios sintéticos.

## Condições de entrada

1. André/RGPD aprovaram e registaram o procedimento: responsável por verificar, base legal, aviso, ação exigida do participante, evidência, recusa, revogação e entrada posterior. A presença na reunião, um nome, um «sim» na transcrição ou a autorização técnica do anfitrião Zoom não são automaticamente prova suficiente.
2. Mecanismo Recall comprovado e implementado para impedir **captação/gravação/transcrição/streaming no fornecedor antes** da autorização exigida; não basta descartar pacotes no worker. Determinar também como lidar com novos participantes antes de captar o seu áudio. Se não for garantido, manter NO-GO e o bloqueio em código.
3. Instalação do par Laravel/worker explicitamente autorizada, imagens/digests registados, configuração/HTTPS/callbacks/mounts, backup com restauro e rollback aprovados conforme OPERATIONS.md. IMAP, standalone, emails e entrega de alertas continuam desligados.
4. Um participante humano de teste, anfitrião da reunião privada, e a MIDA. Sala de espera ativa; só o anfitrião admite pessoas. Sem clientes, documentos de clientes, processos reais ou convidados adicionais. Sessão curta (até 10 minutos de captação autorizada); limite de despesa aprovado e conhecido antes de começar.
5. Assets 3D/fallback/voz e pequeno conjunto de documentos gerais aprovados, com hashes, versão e respostas esperadas preparadas. Tarifas, moeda, impostos/arredondamentos e evidência de faturação definidos; desconhecidos explicitamente aceites como pendentes, sem inventar dados.

Registar antes do ensaio: autorização/referência da evidência, responsável, data, ambiente, versões/digests, identificador privado da reunião e geração, documentos/assets aprovados e valor máximo autorizado. Guardar os registos no local restrito aprovado, não em Git nem em relatórios públicos.

## Percurso (apenas depois de GO)

| Passo | Ação e evidência mínima | Resultado esperado |
|---|---|---|
| 1 — Pré-captação | Criar reunião privada e confirmar a autorização pelo procedimento aprovado. Só então iniciar a sequência de entrada/captação comprovada. Guardar os timestamps de autorização, primeiro estado de gravação e primeiro áudio. | Nenhuma captação/transmissão anterior à autorização; ausência de prova implica STOP. |
| 2 — Entrada/avatar | Ver a MIDA como participante e a câmara com o avatar 3D; testar uma frase curta dirigida explicitamente à Mida. | Avatar visível, som audível e boca sincronizada; participante correto, sem segredos no browser. Fallback 2D utilizável se o 3D falhar, sem mascarar a falha do AC 3D. |
| 3 — Aviso | Confirmar aviso aprovado visível/audível e indicador correto de gravação; verificar evidência segundo o procedimento. | Aviso e prova distinguíveis; não usar a gravação do próprio aviso como condição para gravar áudio sem autorização anterior. |
| 4 — Voz pt-PT | Dizer «Mida, o que diz o documento de teste sobre [assunto aprovado]?» e comparar com o excerto aprovado. Depois conversar brevemente sem chamar a Mida. | STT pt-PT legível, orador corretamente associado, resposta factual com fonte; zero intervenções indevidas sem chamada. Sugestões desligadas inicialmente. |
| 5 — Controlos | Silenciar; chamar a Mida e confirmar ausência de resposta. Reativar e repetir. Testar Dizer, interrupção da fala e sugestões apenas com texto fictício. | Isolamento e estado coerentes; interrupção impede áudio tardio. Silenciar não é apresentado como parar gravação. |
| 6 — Recusa/revogação | Exercitar a paragem pelo procedimento previamente aprovado, no fim do trecho útil do ensaio. | Paragem efetiva no fornecedor e no worker, sem novos pacotes/STT/TTS/LLM/ata automática não autorizados. Guardar confirmação de paragem; não reiniciar automaticamente. |
| 7 — Resultados | Se a autorização permitir processamento do trecho já recolhido, terminar e consultar gravação, transcrição, ata e ambos os PDFs autorizados. | Gravação reproduzível, ordem/oradores corretos; ata sem transcrição integral no resumo nem decisões duplicadas; responsáveis/prazos ausentes «Por definir»; PDF pt-PT válido. Se o procedimento exigir bloqueio também do processamento passado, verificar que permanece bloqueado. |
| 8 — Financeiro | Comparar duração/consumos observados, estimativa, tarifas e limites com dados confirmados da conta. Reconciliar quando a faturação efetiva estiver disponível. | Subtotal conhecido separado de custo total; sem saldo/créditos inventados. Dados de faturação atrasados mantêm reconciliação pendente, nunca «reconciliado» por semelhança. Alerta apenas preparado, sem envio. |

Não testar entrada de uma segunda pessoa neste primeiro ensaio. Se alguém tentar entrar, não admitir. Uma entrada inesperada ou roster incerto interrompe o ensaio e exige nova avaliação; um teste com vários humanos será separado e autorizado após comprovar o mecanismo para entradas posteriores.

## STOP imediato

- Estado/evidência ausente, expirada, recusada, revogada, de outra geração, ou qualquer áudio captado antes do marco autorizado.
- Pessoa adicional admitida, identidade/roster incerto, dados de cliente/processo presentes ou acesso privado indevido.
- Indicador de gravação incompatível, incapacidade de confirmar paragem no fornecedor, ou media que continua após revogação/interrupção.
- Bot duplicado, falha de autenticação/assinatura/geração, callbacks sem progresso durante 60 segundos, worker/fila/scheduler sem estado confiável, armazenamento sem escrita/persistência ou backup indisponível.
- Falha contínua de STT, som/3D inutilizável por 60 segundos, qualquer intervenção não solicitada com sugestões desligadas, resposta que divulgue dados não autorizados, ou limite de tempo/custo atingido. Não continuar a gerar consumo para investigar.

Ao parar: bloquear novas entradas/criações, usar a operação de paragem/remoção aprovada na plataforma e confirmar o estado no fornecedor. Não confiar só no botão Silenciar ou no fecho do browser. O anfitrião remove a MIDA/termina a reunião se necessário. Se a paragem for incerta, tratar como incidente e acionar o responsável aprovado; preservar evidência restrita, sem apagar artefactos ou alterar retenção por iniciativa própria. Não retomar nem criar outro bot automaticamente.

## Fecho

Registar PASS/FAIL/PENDENTE por linha, tempos, custos conhecidos/desconhecidos e divergências; nenhum segredo nem conteúdo privado em Git. Distinguir problemas de infraestrutura, conteúdo/LLM e autorização. Faturação pode exigir verificação posterior; o teste não fecha LF-100513 sem essa evidência. LF-100519 permanece sem ativação ou validação real de IMAP. A aceitação operacional e qualquer ampliação de utilizadores dependem de decisão explícita posterior.

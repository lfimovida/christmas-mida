# MIDA Meetings — proposta de gravação/RGPD antes da entrada

Estado: **proposta para André e responsável RGPD; não ativa gravação**. Mantêm-se o hold `provider_pre_capture_unverified`, os quatro estados técnicos e o IMAP desligado. Esta ronda implementa apenas a mudança visual da navegação.

## Decisão funcional proposta

O organizador faz um único pedido «Convidar a MIDA». Isso declara a intenção de participação, gravação, transcrição e ata. O sistema verifica automaticamente, antes de criar/introduzir o bot, se a reunião satisfaz um perfil administrativo aprovado. Quando falta alguma condição, mantém o pedido pendente e mostra ao organizador o motivo e o que falta **antes da reunião**. Não propomos perguntas de consentimento por voz nem uma sequência de confirmações durante a chamada.

A configuração administrativa não substitui a autorização aplicável às pessoas. O convite do organizador não demonstra autorização de todos; uma caixa assinalada pode registar uma ação, mas não prova por si só consentimento válido. A base legal e as condições concretas terão de ser aprovadas para o contexto da LF. O EDPB explica que os requisitos dependem da base escolhida; se for consentimento, têm de existir liberdade de escolha, informação, especificidade, ação inequívoca e possibilidade de retirada. Esta proposta não escolhe uma base nem presume que consentimento seja adequado a todas as reuniões, incluindo relações de trabalho. [EDPB — tratamento lícito](https://www.edpb.europa.eu/sme/be-compliant/process-personal-data-lawfully_en).

## 1. Perfil administrativo «Gravação e RGPD»

Propor uma secção nas Definições Gerais existentes, sem novo menu global. Cada versão aprovada especifica:

| Configuração | Conteúdo a aprovar |
|---|---|
| Âmbito | Tipos de reunião e participantes abrangidos; exclusões; quem pode organizar e quem verifica as condições |
| Finalidade | Participar, registar, transcrever e produzir a ata; operações e dados realmente necessários, incluindo modalidade áudio/vídeo confirmada |
| Fundamento/procedimento | Base legal aprovada e requisitos correspondentes por participante/contexto; não um campo livre que o organizador escolhe para ultrapassar o bloqueio |
| Informação prévia | Texto versionado, responsável/contacto RGPD, finalidade/fundamento, meios e fornecedores/destinatários aprovados, direitos/canal de exercício e retenção |
| Evidência | Origem aceite, referência, verificador autorizado, versão do texto/regra, validade, âmbito, correspondência aos participantes e forma de comprovação |
| Admissão posterior | Como informar e verificar as condições antes de uma pessoa adicional ser admitida/captada; mecanismo técnico aprovado e conduta de falha |
| Interrupção | Quem pode parar, canais de recusa/oposição/retirada aplicáveis e efeito sobre nova captação e processamento do trecho já recolhido |

Guardar a versão e a aprovação como referências controladas. Alterar configurações ou ser CEO/SuperAdmin não equivale a obter autorização dos participantes. Não conceder a um papel financeiro autoridade RGPD ou acesso às reuniões por inferência.

## 2. Informação e preparação antes da reunião

O organizador usa o texto aprovado nos convites/canal habitual, com antecedência adequada ao procedimento decidido. O registo distingue envio/disponibilização da informação, receção/leitura quando comprovável e a ação/evidência adicional exigida pela base aprovada. Envio não significa leitura; leitura não significa consentimento. Não automatizar emails nem reativar IMAP nesta execução.

Se a base aprovada exigir consentimento, recolher a manifestação individual e a respetiva prova pelo método aprovado **antes da entrada/captação**; não usar consentimento genérico do organizador. Se a base for outra, verificar os requisitos e direitos dessa base, sem pedir um «consentimento» fictício. A informação sobre finalidade, fundamento e direitos faz parte da transparência e deve ser coerente com a operação efetiva. [RGPD, artigos 6.º, 7.º e 13.º](https://eur-lex.europa.eu/eli/reg/2016/679/oj).

Não construir a lista de pessoas autorizadas a partir de nomes na transcrição ou do display name Zoom. Usar a identificação e o método de correspondência admitidos no procedimento aprovado; sem correspondência suficiente, o estado permanece pendente.

## 3. Verificação automática imediatamente antes de entrar

O servidor verifica, em conjunto:

1. Acesso operacional existente do organizador e pedido explícito para esta reunião.
2. Perfil RGPD ativo, versão aprovada e reunião dentro do âmbito.
3. Informação prévia e provas exigidas para todos os participantes abrangidos, sem estados pendentes/recusados/revogados ou validade ultrapassada.
4. Identificação/lista esperada coerente e admissão controlada de participantes posteriores.
5. Configuração do fornecedor comprovada para impedir captação/gravação/transcrição/streaming antes da autorização exigida; não basta descartar áudio no worker.
6. Evidência gravada de forma durável para o UUID, geração, versão do perfil, participantes/âmbito e operações permitidas.

Só uma sequência técnica revista e aprovada poderá emitir uma autorização de execução para o worker e criar o bot. Retries, agendamento e restart repetem a verificação, sem reutilizar uma aprovação de outra geração, de outra lista de participantes ou revogada. Se faltar informação, persistência ou conectividade necessária à verificação, não entra.

**O hold real atual não será removido por configurar um perfil ou assinalar uma opção.** A implementação de uma autoridade verificável e de um mecanismo Recall comprovado é trabalho posterior à aprovação desta proposta. Não foi consultada nem contactada a Recall nesta ronda.

## 4. Participantes posteriores e interrupção

Preferência funcional: resolver as condições no convite/pré-admissão, fora da conversa. Uma pessoa adicional só pode ser admitida/captada quando os requisitos aplicáveis estiverem comprovados, sem interrogação pública pela MIDA.

Uma lista fechada e a sala de espera podem ajudar a organizar a admissão, mas não são automaticamente uma garantia técnica suficiente. Se não houver forma comprovada de impedir captação de uma entrada inesperada, esse cenário não fica elegível para a MIDA. Um callback de entrada pode chegar tarde demais; pausar localmente depois dele não corrige captação já realizada no fornecedor.

Recusa, revogação/retirada aplicável, participante não abrangido ou perda de verificabilidade suspendem a execução e exigem a paragem aprovada, com confirmação do fornecedor. Sem confirmação, tratar como incidente e não retomar automaticamente. Silenciar a MIDA não substitui parar gravação. O tratamento do trecho anterior segue a decisão RGPD; não apagar tudo nem continuar a gerar ata por iniciativa do sistema.

## 5. Auditoria e retenção

Registar apenas o necessário: UUID/geração, perfil e texto versionados, origem/referência da prova, verificador, instantes, âmbito/participantes por identificadores controlados, resultado de cada condição e transições `pending/valid/refused/revoked`, entrada posterior e confirmação de paragem. Hash é integridade/referência, não prova autónoma de consentimento ou identidade. A prova deve ser verificável na origem aprovada e acessível apenas a quem tem autorização.

Reutilizar os mecanismos de estado/eventos e isolamento existentes; uma definição administrativa, bearer do worker ou nome de orador não substituem a prova. Correlacionar verificação, primeira captação autorizada e paragem, com relógios coerentes e evidência do fornecedor quando autorizada a sua utilização.

Preservar as regras atuais: gravação 30 dias; transcrição/eventos/participantes/link 90 dias; ata até eliminação normal da reunião. Não propor um novo prazo silencioso para provas de autorização: o responsável RGPD deve confirmar se os mecanismos/prazos existentes são adequados para essa evidência; qualquer exceção exige decisão separada. Backups, expurgo, permissões financeiras e acesso a artefactos mantêm as regras aprovadas.

## O que pode avançar e o que exige aprovação

| Tema | Estado/proposta |
|---|---|
| Cartão administrativo e links autorizados | Implementado nesta ronda; nenhum acesso de backend alterado |
| Esquema técnico de perfis versionados, verificação de condições e auditoria mínima | Pode ser implementado depois de validar esta proposta, reutilizando padrões existentes; sem escolher uma base legal |
| Base legal, âmbito, texto, prova aceite, responsável/verificador, direitos, validade e tratamento após retirada | Decisão André + responsável RGPD antes de configurar uma versão utilizável |
| Admissão posterior, correspondência de identidade e controlo antes da captação Recall | Procedimento aprovado + capacidade técnica comprovada; permanece bloqueio para ativação |
| Infraestrutura, assets/conhecimento, conta/tarifas e primeiro Zoom | Gates operacionais anteriores continuam aplicáveis; autorização explícita separada |

Resultado pretendido após essas decisões: **um pedido do organizador, uma verificação prévia automática, entrada apenas quando tudo estiver cumprido**. O utilizador não volta a confirmar durante a reunião; exceções impedem a entrada ou interrompem o ensaio de forma segura. Nenhuma aprovação jurídica ou operacional é presumida por este documento.

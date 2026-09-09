# Processos de Imobiliário — F0/F1/F2 (LF-1166)

Notas de implementação da primeira fatia do épico LF-1148. O que aqui está são
as **decisões tomadas pelo agente** onde a especificação era ambígua ou omissa,
sempre pela opção mais próxima do processo de crédito. Tudo é revisável.

## O que espelha o quê

| Imobiliário | Crédito (fonte) |
|---|---|
| `RealEstateProcess` (`real_estate_processes`) | `Proposal` (sector 2) — constantes de etapas, `STAGE_TO_PENDING_SIDE`, hook `saving()` de pendência + numeração, retry de colisão do número |
| `RealEstateProcessStageHistory` | `ProposalStatusHistory` (com `from_stage`/`to_stage` explícitos) |
| `RealEstateProcessNote` | `ProcessNote` (tabela irmã: a original tem FK física para `proposals`) |
| `RealEstateRgpdConsent` + `RealEstateRgpdConsentController` + `/publico/rgpd-imobiliario/{token}` | `ProposalRgpdConsent` + `RgpdConsentController` + `/publico/rgpd/{token}` |
| `RealEstateReminderLog` + `reminders:real-estate-owner` + `RealEstateOwnerReminderService` | `ReminderLog` / `reminders:credit-process` (ledger de idempotência + histórico) |
| `RealEstateProcessController` | `ProcessManagementController` (checkAccess, scope de visibilidade, canEdit, hub/listas/detalhe, endpoints de prioridade/etapa/pendência/notas) |
| `Pages/RealEstateProcesses/*`, `Components/RealEstateProcesses/*` | `Pages/ProcessManagement/*`, `Components/ProcessManagement/*` |
| Contrato de angariação em `documents.real_estate_process_id` (disco privado) | documentos do processo de crédito em `documents.proposal_id` |

## Decisões tomadas pelo agente

1. **Número `LFI.MM.NNN`** — sequência **mensal** (reinicia a cada mês), como o
   `LFS.MM.NNN` histórico do crédito que o card pede. Atribuído na criação.
   Índice único + retry em `performInsert()`.
2. **Pendências por etapa** (`RealEstateProcess::STAGE_TO_PENDING_SIDE`):
   Novo → C · Angariação → Proprietário · Requisição de Documentos → Proprietário ·
   Marketing → LF · Anúncio → LF · Propostas Recebidas → Proprietário · CPCV → LF ·
   Análise de Crédito → LF · terminais → congelado. Override manual como no crédito.
   Lados: `LF`, `C`, `Proprietário` (o XD mostra L&F / C / Cliente com a etiqueta «Proprietário»).
3. **Portão F2** — nada avança para além de «Angariação do Imóvel» sem RGPD
   assinado **e** PDF do contrato carregado (422 pt-PT; opções desativadas com
   tooltip no detalhe). Fechar o processo (terminais) nunca exige o portão.
4. **Quem faz o quê**: consultor/RealEstateAgent trabalham o processo sozinhos
   (não há Gestor(a) de Crédito a meio), por isso mudam etapa, prioridade e
   pendência nos **seus** processos. Fechar (Escriturado + terminais) e reabrir
   é só **Gestor(a) de Imobiliário / CEO / SuperAdmin**. Direção de Operações e
   Financeira **veem tudo mas não editam** (como no crédito).
   AdministrativeCoordinator vê os seus, sem editar.
5. **Criação**: qualquer papel com acesso ao módulo cria (o card exige que o
   consultor crie). Papéis de estrutura escolhem «em nome de» um consultor da
   estrutura; quem vê tudo escolhe qualquer consultor/DE/DDJ. O `supervisor_id`
   é o supervisor do consultor responsável no momento da criação (o detalhe cai
   para o supervisor atual se aquele estiver vazio).
6. **Imóvel novo** criado a partir do processo nasce `status=pending`,
   `is_active=false` (não publica no site — a publicação é «Anúncio do Imóvel»,
   F3/Q9). O código-postal do XD não existe em `houses`; guarda-se em
   `location_description` («Código-postal: …») para não alterar a tabela.
7. **Lembretes sempre diários** à hora do processo (`reminder_time`, por
   omissão 12:00 Lisboa), só enquanto a pendência efetiva for do **Proprietário**,
   o processo estiver ativo, os lembretes ligados e houver email válido. O cron
   corre a cada minuto (como `banks:send-daily-reminders`); dedupe por
   `last_reminder_sent_on` + `dedupe_key` única. «Dispara o email agora» envia o
   mesmo email, fica no histórico como *manual* e não consome o automático do dia.
8. **RGPD**: recusa explícita na página pública → processo **«Recusado»**
   (terminal do funil imobiliário; no crédito é «Recusado RGPD»). Não há
   auto-expiração aos 7 dias nesta fatia (Q10 para o Francisco). Retirada
   pós-assinatura não é feita por link (o crédito tem purga própria) — a página
   diz para contactar o consultor. Mudar o email do proprietário com pedido
   pendente marca-o `superseded_at`, como no crédito.
9. **Contrato de angariação**: PDF assinado carregado (decisão 09/09), um
   único válido por processo — novo upload apaga o anterior (ficheiro e linha).
   Campos: tipo (exclusivo|aberto), início, fim/validade, comissão %. Só muda o
   que se mostra (badge no cartão e no detalhe); regras por tipo esperam pela Q1.
10. **Grupo «Concluídas»** tem 4 entradas: Escriturados, Não Qualificadas,
    Recusadas **e Expiradas** (o XD só desenha 3, mas «Expirado» é terminal).
11. **Emails** (4 tipos novos em Admin → Definições de Email, categoria
    `real_estate`): pedido RGPD, confirmação RGPD, RGPD assinado/recusado (ao
    consultor), lembrete diário. Sem email de mudança de etapa nesta fatia.
12. **Acesso 403** (não 404 como no crédito) para quem não tem papel no módulo,
    por indicação do card. Processos fora do scope continuam a dar 404.
13. **Papel `RealEstateManager`** já existia no `RolesSeeder` («Gestor(a) de
    Imobiliário») e na gestão de utilizadores; faltava-lhe homepage
    (`Homepage/RealEstateManager.jsx` criada) e este módulo.
14. **Trainee / modo mock**: sem processos de imobiliário de treino — Trainee
    recebe 403.

## Ronda de correções (revisão adversária + validação Chrome, 09/09)

- **Contrato de angariação** já não leva `house_id`: ficava legível/apagável por
  qualquer agente imobiliário pelo ramo dos documentos do imóvel (H1).
- **Imóvel existente**: só se liga um imóvel sem processo activo e seu / da
  estrutura / por publicar (`attachableHousesQuery`); editar um imóvel já
  aprovado a partir do processo segue o circuito `pending_changes` da Gestão
  de Imóveis, nunca escreve directo (H2).
- **RGPD**: pedido substituído → página «expirada» sem dados (M1); reabrir um
  processo recusado substitui a recusa e permite pedir de novo (M2);
  lembretes só depois de um pedido RGPD ter saído e só com algo accionável (M3).
- **Contrato**: ficheiro escrito antes da transacção e apagado em falha;
  resultado do apagar do anterior verificado e registado (M4). Um id de
  documento já apagado dá 404 (era 500 pelo catch genérico do DocumentsController).
- **Lembretes**: registo escrito antes do envio, chave única contra corridas
  sobrepostas (M5); o assunto registado é o que sai.
- **Histórico**: acções do proprietário na página pública com `user_id` nulo,
  mostradas como «Proprietário (página pública)».
- **Prova RGPD**: mantém-se igual à do crédito — IP e user-agent ficam na base
  de dados (`$hidden`) e não saem para o browser; foi pedido mostrá-los, mas o
  crédito também não os mostra (comentário em ProcessManagementController).

### Conhecidos, por decidir
- A sequência `LFI.MM.NNN` não reinicia por ano (Setembro de 2027 continua a
  de 2026): o padrão não tem ano; o índice único garante unicidade.
- Depois da assinatura, editar os dados do proprietário não invalida o
  consentimento — a mesma forma do crédito.
- `NorthCoordinator`/`SouthCoordinator` não entram no módulo (não têm equipa
  em `getTeamMembers`), como no crédito.

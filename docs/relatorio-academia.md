# Relatório de Melhorias — Módulo Academia

**Data de início:** 19 de fevereiro de 2026
**Última atualização:** 19 de fevereiro de 2026 (rev. 3)

---

## Resumo

Revisão completa do percurso de candidatos da Academia, desde a candidatura até ao fim da formação. O objetivo foi clarificar o fluxo de 4 passos, garantir a consistência visual e funcional em todas as páginas, e implementar novas funcionalidades de gestão.

---

## Fluxo Implementado

```
Candidato pendente → Inscrito → Formando → Fim da formação
     (pending)      (registered) (in_training)  (completed)
```

---

## Alterações Realizadas

### 1. Etiquetas de Estado (Todas as páginas da Academia)

Unificação das etiquetas de estado em todas as páginas (Candidatos, Formandos, Dashboard):

| Antes | Depois |
|---|---|
| Pendente | Candidato pendente |
| Registado | Inscrito |
| Em Formação | Formando |
| Completo / Concluído | Fim da formação |
| Recusado | Recusado (movido para último lugar no filtro) |

**Ficheiros afetados:** `Candidates/Index.jsx`, `Candidates/Show.jsx`, `Trainees/Index.jsx`, `Trainees/Show.jsx`, `Dashboard.jsx`

---

### 2. Cores dos Badges de Estado

Normalização das cores em todas as páginas:

| Estado | Cor |
|---|---|
| Candidato pendente | Amarelo |
| Inscrito | Verde |
| Formando | Roxo |
| Fim da formação | Verde |
| Recusado | Vermelho |

**Correção:** O badge "Inscrito" estava incorretamente a utilizar a cor azul — corrigido para verde.

---

### 3. Botão de Inscrição de Candidato

- Renomeado de **"Registar como Formando"** para **"Inscrever Candidato"**, evitando confusão com o passo de formando.
- Mensagem de confirmação atualizada: *"Tem a certeza que deseja inscrever este candidato? Será criada uma conta de acesso e o candidato passará ao estado Inscrito."*
- Mensagem de sucesso atualizada: *"Candidato inscrito com sucesso."*

---

### 4. Banner Informativo do Fluxo

Adicionado um banner explicativo na página de detalhe do candidato (secção "Ações"), descrevendo os 4 passos do percurso da Academia antes do botão de inscrição.

---

### 5. Validação de Documentos Obrigatórios

Antes de inscrever um candidato como formando, o sistema valida agora que **todos os documentos obrigatórios** foram submetidos:

- CC Frente
- CC Verso
- Certidão Criminal
- Certidão de Habilitações
- Foto 3x4
- Comprovativo IBAN
- Contrato Assinado
- Comprovativo de Pagamento

Se algum documento estiver em falta, a inscrição é bloqueada e é apresentada uma mensagem com os documentos em falta.

Na interface, os documentos obrigatórios em falta são assinalados com bordas a vermelho e asterisco (*). A legenda "* Documentos obrigatórios" só aparece quando existe pelo menos um documento em falta.

---

### 6. Espaçamento entre Secções

Adicionado espaço entre as secções "Documentos" e "Notas" na página de detalhe do candidato.

---

### 7. Funcionalidade "Concluir Formação"

Nova funcionalidade que permite ao CEO, SuperAdmin ou Diretor de Academia concluir manualmente a formação de um formando.

**Como funciona:**
1. Na página de detalhe do formando (`/academia/formandos/{id}`), surge o botão **"Concluir Formação"** quando o estado é `Formando`.
2. Um banner verde informativo explica o que irá acontecer ao clicar.
3. Ao clicar, abre um modal de confirmação com um seletor do cargo para o qual o formando irá transitar.
4. O seletor é pré-preenchido com base no campo `cargo_pretendido` do candidato:
   - Consultor → Consultant
   - Diretor de Equipa → TeamDirector
   - Diretor Distrito Júnior → JuniorDistrictDirector

**Ações executadas ao confirmar:**
- Estado do formando atualizado para `completed`
- Data de fim de formação registada
- Estado do candidato associado atualizado para `completed`
- Entrada de `RoleHistory` do papel Trainee encerrada (data de fim = hoje)
- Nova entrada de `RoleHistory` criada para o novo cargo (data de início = hoje)
- Papel Spatie atualizado via `syncRoles()`

**Acesso:** Apenas CEO, SuperAdmin e AcademyDirector veem o botão e podem executar a ação.

---

### 8. Histórico de Papéis (Role History) — Registo do Papel Trainee

Corrigida a ausência do registo de `RoleHistory` ao inscrever um candidato. Anteriormente, o papel Trainee era atribuído via Spatie mas não ficava registado no histórico.

Agora, ao inscrever um candidato:
- Se o utilizador já tinha um papel ativo em aberto no histórico, esse registo é encerrado.
- É criado um novo registo com papel `Trainee`, data de início = hoje.

Desta forma, a página de edição do colaborador (`/equipa/{id}/editar`) apresenta o histórico completo, incluindo o período como formando.

---

### 9. Atualização de Estado ao Inscrever em Turma

Corrigida a lógica de inscrição/desinstrição em turmas (`AcademyClassesController`):

- **Ao inscrever** um formando numa turma: estado do formando e do candidato associado passa automaticamente para `Formando` (`in_training`).
- **Ao desinscrever:** se o formando não tiver mais nenhuma inscrição ativa, o estado reverte para `Inscrito` (`registered`).

Esta correção foi aplicada tanto nas ações do Diretor de Academia como nas ações do Formador.

---

### 10. Migração de Correção de Dados Existentes

Criada e executada uma migração de backfill para corrigir formandos já existentes que estavam incorretamente com estado `Inscrito` apesar de terem inscrições ativas em turmas.

---

### 11. Navegação "Voltar" na Página do Candidato

Corrigido o comportamento do botão "Voltar" na página de detalhe do candidato:

- Se o utilizador chegou à página do candidato a partir da página de um formando (via link "Ver Candidatura"), o botão "Voltar" retorna agora ao formando correto.
- Se chegou pela listagem de candidatos, retorna à listagem como esperado.

---

### 12. Acesso a "Candidatos à Academia" no Menu do Diretor de Academia

Adicionado o cartão **"Candidatos à Academia"** ao menu da página inicial para o papel `AcademyDirector`.

---

### 13. Controlo de Acesso — Páginas da Academia

**Problema corrigido:** As rotas de candidatos estavam protegidas apenas por autenticação (`auth`), permitindo que qualquer utilizador autenticado (incluindo Consultores, Diretores de Equipa, etc.) acedesse às páginas da academia por URL direto.

**Correção:** As rotas de candidatos passaram a exigir um dos papéis com acesso à Academia:
- `CEO`, `SuperAdmin`, `AcademyDirector`
- `OperationsDirector`, `NationalCoordinator`, `Coordinator`, `AdministrativeCoordinator`
- `Trainer`
- `Trainee`

**Regras de visibilidade dos candidatos:**
- CEO, SuperAdmin, AcademyDirector — veem **todos** os candidatos
- Todos os outros papéis — veem apenas os candidatos onde são o referenciador (`referrer_id`)

---

### 14. Correção de Testes — Restrição ao Formador Afiliado

**Problema corrigido:** Qualquer formador (`Trainer`) podia avaliar testes de qualquer formando, independentemente de lecionar ou não a turma desse formando.

**Correção:** A ação de avaliação (`grade()`) verifica agora se o formador está **afiliado à turma** do formando:
- O sistema obtém todas as turmas lecionadas pelo formador.
- Verifica se o formando tem inscrição ativa em alguma dessas turmas.
- Se não estiver afiliado, a avaliação é bloqueada com erro 403.

**Quem pode avaliar testes:**
- CEO, SuperAdmin, AcademyDirector — podem avaliar qualquer teste
- Trainer — apenas pode avaliar testes de formandos das suas próprias turmas

**Quem só pode consultar:**
- OperationsDirector, NationalCoordinator, Coordinator, AdministrativeCoordinator

---

---

### 15. Controlo de Acesso à Página de Candidatos — Refinamento

Revisão e reforço das regras de acesso à página de candidatos (`/academia/candidatos`), com três níveis distintos:

| Papel | Listar | Ver | Criar | Editar | Docs | Notas | Ações admin |
|---|---|---|---|---|---|---|---|
| CEO / SuperAdmin / AcademyDirector | Todos | Todos | ✅ | ✅ | ✅ | ✅ | ✅ |
| OperationsDirector / NationalCoordinator / Coordinator / AdministrativeCoordinator | Todos | Todos | ❌ | ❌ | ❌ | ❌ | ❌ |
| Trainer | ❌ (bloqueado por middleware) | — | — | — | — | — | — |
| Trainee | ❌ (bloqueado por middleware) | — | — | — | — | — | — |

A associação entre Trainer e candidato é feita indiretamente através da cadeia: `Candidato → Formando → Inscrição em Turma → Turma → Formador`. Por este motivo, não faz sentido que o Formador aceda diretamente à página de candidatos.

**Alterações:**
- Formandos (`Trainee`) removidos do middleware de acesso às rotas de candidatos
- Adicionado método `isSupervisorRole()` no controlador para os papéis de supervisão (acesso leitura a todos os candidatos, sem escrita)
- Botão "Criar Candidato" ocultado na listagem para utilizadores em modo leitura
- Botão "Editar" ocultado na página de detalhe para utilizadores em modo leitura
- Área de carregamento de documentos ocultada (substitída por "Sem documento" quando aplicável)
- Formulário de adição de notas ocultado

---

## Ficheiros Modificados

### Backend (PHP)
| Ficheiro | Alteração |
|---|---|
| `app/Models/AcademyCandidate.php` | Registo de RoleHistory ao inscrever candidato |
| `app/Http/Controllers/AcademyCandidatesController.php` | Validação de documentos, controlo de acesso, mensagens atualizadas |
| `app/Http/Controllers/AcademyClassesController.php` | Atualização de estado ao inscrever/desinscrever em turma |
| `app/Http/Controllers/AcademyTraineesController.php` | Método `complete()`, flag `canComplete`, imports |
| `app/Http/Controllers/AcademyQuizAttemptsController.php` | Restrição ao formador afiliado na avaliação de testes |
| `routes/academy.php` | Rota `concluir`, middleware de candidatos corrigido |
| `database/migrations/2026_02_19_*_fix_trainee_status.php` | Backfill de estados incorretos |

### Frontend (React/JSX)
| Ficheiro | Alteração |
|---|---|
| `resources/js/Pages/Academy/Candidates/Index.jsx` | Etiquetas, cores, ordenação do filtro, botão oculto para supervisores |
| `resources/js/Pages/Academy/Candidates/Show.jsx` | Etiquetas, banner, botão, validação docs, espaçamento, navegação "Voltar", modo leitura para supervisores |
| `resources/js/Pages/Academy/Trainees/Index.jsx` | Etiquetas, cores |
| `resources/js/Pages/Academy/Trainees/Show.jsx` | Botão "Concluir Formação", modal, banner informativo, badge roxo |
| `resources/js/Pages/Academy/Dashboard.jsx` | Etiquetas de estado |
| `resources/js/Components/Homepage/Responsibilities/AcademyDirectorResponsibilities.jsx` | Adicionado cartão "Candidatos à Academia" |

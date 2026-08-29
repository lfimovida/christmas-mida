<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CreditLeadsManagementAccess;
use App\Models\CreditSimulationLead;
use App\Models\CreditSimulationLeadAssignment;
use App\Models\CreditSimulationLeadDeletion;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Support\CsvValue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * LF-1131 — leitura das leads do simulador de crédito público.
 *
 * Antes disto a tabela credit_simulation_leads era WRITE-ONLY: o formulário
 * público escrevia nome, email, telefone, datas de nascimento e situação
 * financeira, e não havia uma única página, exportação ou rotina que as lesse.
 * Isso quebrava duas coisas ao mesmo tempo:
 *   - RGPD: um pedido de acesso ou de apagamento não era servível, porque
 *     ninguém conseguia encontrar (nem apagar) a lead de uma pessoa;
 *   - comercial: a captação de leads, que é o propósito da página pública, não
 *     gerava valor nenhum.
 *
 * O acesso é decidido no CreditLeadsManagementAccess: acesso TOTAL por papel
 * (CEO / SuperAdmin / Super Gestor(a) de Crédito) ou acesso RESTRITO às leads
 * que foram atribuídas à própria pessoa.
 */
class CreditSimulationLeadController extends Controller
{
    private const PER_PAGE = 20;

    /**
     * Papéis a quem uma lead de crédito pode ser atribuída.
     *
     * O critério é "quem é que consegue efetivamente trabalhar uma lead de
     * crédito": o consultor que faz o contacto comercial, a Gestor(a) de
     * Crédito que instrui o processo, e a própria Super Gestor(a) (para poder
     * ficar com ela em vez de a passar). De fora ficam papéis que nunca fazem
     * follow-up de crédito — MarketingDirector, FinancialDirector,
     * AdministrativeCoordinator — e o SuperAdmin, que é uma conta técnica.
     *
     * Isto NÃO é decoração da dropdown: a validação da atribuição usa esta
     * mesma lista, porque atribuir é dar acesso a dados pessoais. Sem ela, um
     * pedido forjado podia dar acesso a uma lead a qualquer conta da casa.
     */
    public const ASSIGNABLE_ROLES = [
        'Consultant',
        'CreditTeamManager',
        'CreditManager',
    ];

    /**
     * Listagem: pesquisa (nome/email/telefone), paginação, mais recentes primeiro.
     *
     * Quem não tem acesso total só vê as leads que lhe estão atribuídas — o
     * filtro é o scope visibleTo, aplicado ANTES da pesquisa e da paginação,
     * para que nem a contagem revele leads de outros.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $search = $request->string('search')->toString();
        $fullAccess = CreditLeadsManagementAccess::hasFullAccess($user);

        $leads = CreditSimulationLead::query()
            ->visibleTo($user)
            ->with(['assignedUser:id,name', 'assignedBy:id,name'])
            ->search($search)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            // Payload explícito (ver toAdminPayload) — nunca o modelo inteiro.
            ->through(fn (CreditSimulationLead $lead) => $lead->toAdminPayload());

        return Inertia::render('Admin/CreditLeads/Index', [
            'leads' => $leads,
            'filters' => ['search' => $search],
            // O ecrã desenha o que o servidor permite, e não o contrário.
            'canManage' => $fullAccess,
            'assignableUsers' => $fullAccess ? $this->assignableUsers() : [],
        ]);
    }

    /**
     * Detalhe: contactos, inputs da simulação e consentimentos com a evidência
     * que existe (ver toAdminPayload).
     */
    public function show(Request $request, CreditSimulationLead $lead)
    {
        $user = $request->user();
        $fullAccess = CreditLeadsManagementAccess::hasFullAccess($user);

        // O middleware só diz que a pessoa pode abrir a ÁREA. Quem entra pelo
        // caminho restrito tem de ser a pessoa a quem ESTA lead foi atribuída —
        // caso contrário ter uma lead atribuída seria uma chave para todas.
        $this->authorizeLead($lead, $user);

        return Inertia::render('Admin/CreditLeads/Show', [
            'lead' => $lead->toAdminPayload(),
            'canManage' => $fullAccess,
            'assignableUsers' => $fullAccess ? $this->assignableUsers() : [],
            // Histórico de atribuições — quem entregou a quem, e quando.
            'assignmentHistory' => $lead->assignments()
                ->get()
                ->map(fn (CreditSimulationLeadAssignment $row) => $row->toAdminPayload())
                ->all(),
        ]);
    }

    /**
     * Atribuir (ou desatribuir) a lead a alguém.
     *
     * Decisão do Francisco (29/08): a Super Gestor(a) de Crédito vê as leads e
     * "can then assign to someone else". Só quem tem acesso total atribui — a
     * pessoa a quem a lead foi entregue não a pode passar adiante nem a si
     * própria dar mais nada.
     */
    public function assign(Request $request, CreditSimulationLead $lead)
    {
        $actor = $request->user();
        $this->requireFullAccess($actor);

        $validated = $request->validate([
            // A lista de candidatos é a MESMA que preenche a dropdown: atribuir
            // é dar acesso a dados pessoais, e um id fora dela é recusado.
            'assigned_user_id' => [
                'nullable',
                'integer',
                Rule::in(array_column($this->assignableUsers(), 'id')),
            ],
        ], [
            'assigned_user_id.in' => 'O utilizador selecionado não pode ficar com esta lead.',
        ]);

        $newUser = !empty($validated['assigned_user_id'])
            ? User::find($validated['assigned_user_id'])
            : null;
        $oldUser = $lead->assigned_user_id ? User::find($lead->assigned_user_id) : null;

        if (($oldUser?->id) === ($newUser?->id)) {
            return back()->with('info', $newUser
                ? 'A lead já está atribuída a ' . $newUser->name . '.'
                : 'A lead já está por atribuir.');
        }

        $lead->assigned_user_id = $newUser?->id;
        $lead->assigned_by = $newUser ? $actor?->id : null;
        $lead->assigned_at = $newUser ? now() : null;
        $lead->save();

        // Auditoria — quem mudou, de quem para quem, quando. Nomes
        // desnormalizados: o registo tem de continuar legível mesmo que a conta
        // desapareça (as FKs são nullOnDelete). Sem PII do titular da lead.
        try {
            CreditSimulationLeadAssignment::create([
                'lead_id' => $lead->id,
                'from_user_id' => $oldUser?->id,
                'from_user_name' => $oldUser?->name,
                'to_user_id' => $newUser?->id,
                'to_user_name' => $newUser?->name,
                'assigned_by' => $actor?->id,
                'assigned_by_name' => $actor?->name,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('LF-1131: falhou o registo de atribuição da lead', [
                'lead_id' => $lead->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Aviso à pessoa que recebeu a lead — best effort e gated pelas
        // Definições de Email, como manda a casa. Sem ele, atribuir seria
        // esperar que a pessoa abrisse a listagem por hábito.
        if ($newUser) {
            try {
                EmailNotificationService::send('credit_simulation_lead_assigned', [
                    'lead_id' => $lead->id,
                    'lead_name' => $lead->name,
                    'lead_email' => $lead->email,
                    'lead_phone' => $lead->phone,
                    'loan_amount' => $lead->loan_amount,
                    'term_years' => $lead->term_years,
                    'assigned_to_name' => $newUser->name,
                    'previous_assignee_name' => $oldUser?->name,
                    'assigned_by_name' => $actor?->name,
                    'detail_url' => url("/admin/leads-simulador/{$lead->id}"),
                ], $lead->fresh(), null, $actor?->id);
            } catch (\Throwable $e) {
                Log::warning('Failed to send credit simulation lead assignment notification: ' . $e->getMessage());
            }
        }

        Log::info('LF-1131: lead do simulador atribuída', [
            'lead_id' => $lead->id,
            'from_user_id' => $oldUser?->id,
            'to_user_id' => $newUser?->id,
            'user_id' => $actor?->id,
        ]);

        return back()->with('success', $newUser
            ? 'Lead atribuída a ' . $newUser->name . '.'
            : 'Atribuição removida. A lead ficou por atribuir.');
    }

    /**
     * Exportação CSV — respeita a mesma pesquisa da listagem (e o mesmo
     * middleware de acesso, declarado na rota).
     *
     * TODAS as células passam pelo CsvValue::row(). O nome, o email e o
     * telefone desta tabela vêm de um formulário PÚBLICO e anónimo, e este
     * ficheiro é aberto no Excel por quem tem acesso total às leads: sem o
     * escape, uma lead chamada `=cmd|' /C calc'!A1` executava no computador de
     * quem exporta. Ver o docblock do CsvValue para o ataque completo — e
     * aplica-se à linha inteira de propósito, para que uma coluna nova não
     * reabra o buraco.
     */
    public function export(Request $request): StreamedResponse
    {
        // Exportar é levar a base de contactos inteira num ficheiro. Fica
        // reservado a quem tem acesso total: quem entrou pelo caminho restrito
        // (uma lead atribuída) não descarrega as leads dos outros.
        $this->requireFullAccess($request->user());

        $search = $request->string('search')->toString();

        $columns = [
            'ID',
            'Data de Submissão',
            'Nome',
            'Email',
            'Telefone',
            'Montante do Crédito (€)',
            'Valor de Aquisição (€)',
            'Prazo (anos)',
            'Data de Nascimento 1.º Titular',
            'Data de Nascimento 2.º Titular',
            'Consentimento de Dados',
            'Política de Privacidade',
            'Marketing',
        ];

        $filename = 'leads-simulador-credito-' . now()->format('Y-m-d-His') . '.csv';

        Log::info('LF-1131: exportação CSV de leads do simulador', [
            'user_id' => Auth::id(),
            'search' => $search !== '' ? $search : null,
        ]);

        return response()->streamDownload(function () use ($search, $columns) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, CsvValue::row($columns), ';');

            CreditSimulationLead::query()
                ->search($search)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->chunk(500, function ($leads) use ($handle) {
                    foreach ($leads as $lead) {
                        $row = $lead->toAdminPayload();
                        fputcsv($handle, CsvValue::row([
                            $row['id'],
                            $row['created_at'],
                            $row['name'],
                            $row['email'],
                            $row['phone'],
                            $this->csvNumber($row['loan_amount']),
                            $this->csvNumber($row['acquisition_value']),
                            $row['term_years'],
                            $row['birth_date_1'],
                            $row['birth_date_2'],
                            $row['data_consent'] ? 'Sim' : 'Não',
                            $row['privacy_consent'] ? 'Sim' : 'Não',
                            $row['marketing_consent'] ? 'Sim' : 'Não',
                        ]), ';');
                    }
                });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Apagamento individual — é isto que serve o direito ao esquecimento.
     *
     * Fica uma linha de auditoria (quem, o quê, quando) SEM os dados pessoais
     * da lead: ver CreditSimulationLeadDeletion.
     */
    public function destroy(Request $request, CreditSimulationLead $lead)
    {
        // Apagar serve o direito ao esquecimento e é irreversível — continua a
        // exigir acesso total, mesmo que a lead esteja atribuída a quem pede.
        $this->requireFullAccess($request->user());

        $validated = $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);

        $user = $request->user();

        CreditSimulationLeadDeletion::create([
            'lead_id' => $lead->id,
            'lead_email_masked' => CreditSimulationLeadDeletion::maskEmail($lead->email),
            'lead_created_at' => $lead->created_at,
            'deleted_by' => $user?->id,
            // Nome desnormalizado: o registo tem de continuar legível mesmo que
            // a conta de quem apagou seja removida (a FK é nullOnDelete).
            'deleted_by_name' => $user?->name,
            'reason' => $validated['reason'] ?? null,
            'created_at' => now(),
        ]);

        $lead->delete();

        Log::info('LF-1131: lead do simulador apagada', [
            'lead_id' => $lead->id,
            'user_id' => $user?->id,
        ]);

        return redirect()
            ->route('admin.credit-leads.index')
            ->with('success', 'Lead apagada. O apagamento ficou registado.');
    }

    /**
     * Números no CSV com vírgula decimal (convenção PT do Excel).
     */
    private function csvNumber(?float $value): ?string
    {
        return $value === null ? null : number_format($value, 2, ',', '');
    }

    // ----------------------------------------------------------- autorização

    /**
     * Ações reservadas a acesso total: exportar, apagar e atribuir.
     *
     * 403 e não redirect: quem chega aqui JÁ passou o middleware (tem leads
     * atribuídas), portanto não é "não tens nada aqui" — é "esta ação em
     * concreto não é tua". Quem não tem acesso nenhum nunca chega a este ponto:
     * é o middleware que o manda para a homepage com o aviso.
     */
    private function requireFullAccess(?User $user): void
    {
        if (!CreditLeadsManagementAccess::hasFullAccess($user)) {
            abort(403, 'Não tem permissão para gerir as leads do simulador.');
        }
    }

    /**
     * Quem entra pelo caminho restrito só abre as leads que lhe pertencem.
     */
    private function authorizeLead(CreditSimulationLead $lead, ?User $user): void
    {
        if (CreditLeadsManagementAccess::hasFullAccess($user)) {
            return;
        }

        if ($user && (int) $lead->assigned_user_id === (int) $user->id) {
            return;
        }

        abort(403, 'Esta lead não lhe está atribuída.');
    }

    /**
     * Candidatos a receber uma lead — ver ASSIGNABLE_ROLES.
     *
     * Utilizadores marcados como 'Inactive' ficam de fora: atribuir trabalho a
     * quem já não entra na plataforma é perder a lead em silêncio.
     *
     * `whereHas` e não `User::role()`: o scope do Spatie ATIRA
     * RoleDoesNotExist se UM dos papéis não existir, e nesse caso perder-se-iam
     * também os candidatos dos papéis que existem (numa instalação com o
     * RolesSeeder por correr, ou depois de alguém renomear um papel). Aqui um
     * papel em falta simplesmente não contribui com ninguém.
     */
    private function assignableUsers(): array
    {
        return User::whereHas('roles', fn ($q) => $q->whereIn('name', self::ASSIGNABLE_ROLES))
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Inactive'))
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => $u->name, 'email' => $u->email])
            ->all();
    }
}

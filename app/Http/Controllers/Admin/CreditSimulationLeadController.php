<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreditSimulationLead;
use App\Models\CreditSimulationLeadDeletion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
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
 * O acesso é decidido no CreditLeadsManagementAccess (uma lista de papéis).
 */
class CreditSimulationLeadController extends Controller
{
    private const PER_PAGE = 20;

    /**
     * Listagem: pesquisa (nome/email/telefone), paginação, mais recentes primeiro.
     */
    public function index(Request $request)
    {
        $search = $request->string('search')->toString();

        $leads = CreditSimulationLead::query()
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
        ]);
    }

    /**
     * Detalhe: contactos, inputs da simulação e consentimentos com a evidência
     * que existe (ver toAdminPayload).
     */
    public function show(CreditSimulationLead $lead)
    {
        return Inertia::render('Admin/CreditLeads/Show', [
            'lead' => $lead->toAdminPayload(),
        ]);
    }

    /**
     * Exportação CSV — respeita a mesma pesquisa da listagem (e o mesmo
     * middleware de acesso, declarado na rota).
     */
    public function export(Request $request): StreamedResponse
    {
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
            fputcsv($handle, $columns, ';');

            CreditSimulationLead::query()
                ->search($search)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->chunk(500, function ($leads) use ($handle) {
                    foreach ($leads as $lead) {
                        $row = $lead->toAdminPayload();
                        fputcsv($handle, [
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
                        ], ';');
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
}

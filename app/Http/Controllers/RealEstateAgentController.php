<?php

namespace App\Http\Controllers;

use App\Models\House;
use App\Models\RealEstateLead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;

class RealEstateAgentController extends Controller
{
    /**
     * Colunas de `real_estate_leads` que podem ser enviadas para o frontend do agente.
     *
     * Deliberadamente exclui `ip_address` e `user_agent` (dados pessoais dos visitantes
     * públicos que preencheram o formulário) e `agent_id`/`assigned_id`/timestamps, que
     * a página não utiliza. `house_id` é necessário para o eager loading de `house`.
     */
    private const LEAD_PUBLIC_COLUMNS = [
        'id',
        'house_id',
        'name',
        'email',
        'phone',
        'inquiry_date',
        'status',
        'notes',
        'follow_up_date',
    ];

    /**
     * LF-100326 — quem abre as páginas de LEITURA (estatísticas e leads). O
     * agente vê as suas; o Gestor(a) de Imobiliário vê as de todos os agentes
     * (decisão do André, 24/09). A rota lê esta mesma lista (routes/web.php).
     */
    public const VIEWER_ROLES = ['RealEstateAgent', 'RealEstateManager'];

    /** Papel que vê as casas e as leads de TODOS os agentes, só em leitura. */
    public const SEES_ALL_AGENTS_ROLE = 'RealEstateManager';

    private function authorizeViewer($user): bool
    {
        if (! $user->hasAnyRole(self::VIEWER_ROLES)) {
            abort(403, 'Apenas agentes imobiliários podem aceder a esta página.');
        }

        return $user->hasRole(self::SEES_ALL_AGENTS_ROLE);
    }

    /**
     * Display statistics for the agent
     */
    public function statistics()
    {
        $user = Auth::user();
        $seesAll = $this->authorizeViewer($user);

        // O agente: as suas casas e leads. O gestor: as de todos os agentes.
        $ownedByViewer = fn ($query) => $seesAll ? $query : $query->where('agent_id', $user->id);

        // Get houses by status
        $houses = $ownedByViewer(House::query())->get();
        $totalHouses = $houses->count();
        $pendingHouses = $houses->where('status', 'pending')->count();
        $approvedHouses = $houses->where('status', 'approved')->count();
        $activeHouses = $houses->where('is_active', true)->count();

        // Get total inquiries (leads)
        $totalInquiries = $ownedByViewer(RealEstateLead::query())->count();

        // Get recent inquiries (current month)
        $recentInquiries = $ownedByViewer(RealEstateLead::query())
            ->where('inquiry_date', '>=', now()->startOfMonth())
            ->count();

        return Inertia::render('RealEstateAgent/Statistics', [
            'statistics' => [
                'total_houses' => $totalHouses,
                'pending_houses' => $pendingHouses,
                'approved_houses' => $approvedHouses,
                'active_houses' => $activeHouses,
                'total_inquiries' => $totalInquiries,
                'recent_inquiries' => $recentInquiries,
            ],
            'seesAllAgents' => $seesAll,
        ]);
    }

    /**
     * Display leads management page
     */
    public function leads(Request $request)
    {
        $user = Auth::user();
        $seesAll = $this->authorizeViewer($user);

        // Projeção explícita: o payload enviado para o browser do agente só deve conter
        // as colunas que a página usa. Em particular, `ip_address` e `user_agent` são
        // dados pessoais de visitantes públicos e NUNCA devem sair para o frontend.
        $query = RealEstateLead::query()
            ->select(self::LEAD_PUBLIC_COLUMNS)
            ->when(! $seesAll, fn ($q) => $q->where('agent_id', $user->id))
            ->with(['house:id,title,location'])
            ->orderBy('inquiry_date', 'desc');

        // Filter by status if provided
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        // Filter by house if provided
        if ($request->has('house_id') && $request->house_id) {
            $query->where('house_id', $request->house_id);
        }

        $leads = $query->paginate(20);

        // Get houses for filter dropdown
        $houses = House::query()
            ->when(! $seesAll, fn ($q) => $q->where('agent_id', $user->id))
            ->orderBy('title')
            ->get(['id', 'title', 'location']);

        return Inertia::render('RealEstateAgent/Leads', [
            'leads' => $leads,
            'houses' => $houses,
            'filters' => [
                'status' => $request->status,
                'house_id' => $request->house_id,
            ],
            // Criar/editar/apagar é só do agente dono da lead (as rotas de
            // escrita são role:RealEstateAgent); o gestor só lê.
            'canManageLeads' => ! $seesAll,
        ]);
    }

    /**
     * Store a new lead
     */
    public function storeLead(Request $request)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        if ($userRole !== 'RealEstateAgent') {
            abort(403, 'Apenas agentes imobiliários podem criar leads.');
        }

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'house_id' => 'required|exists:houses,id',
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'phone' => 'required|string|max:255',
            'inquiry_date' => 'required|date',
            'status' => 'nullable|in:interested,viewing,offer,closed,lost',
            'notes' => 'nullable|string',
            'follow_up_date' => 'nullable|date',
        ]);

        // Verify the house belongs to the agent
        $house = House::findOrFail($validated['house_id']);
        if ($house->agent_id !== $user->id) {
            abort(403, 'Esta casa não pertence a si.');
        }

        $validated['agent_id'] = $user->id;
        $validated['status'] = $validated['status'] ?? 'interested';

        $realEstateLead = RealEstateLead::create($validated);

        // Reconcile into the general CRM pipeline (de-duped by the real-estate
        // link, then phone/email). Best-effort — never block the agent flow.
        // LF-100637 — typed by the logged-in agent, not an anonymous visitor.
        \App\Services\LeadCaptureService::captureFromRealEstate($realEstateLead, null, true);

        return redirect()->back()->with('success', 'Lead criado com sucesso.');
    }

    /**
     * Update a lead
     */
    public function updateLead(Request $request, $id)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        if ($userRole !== 'RealEstateAgent') {
            abort(403, 'Apenas agentes imobiliários podem atualizar leads.');
        }

        $lead = RealEstateLead::findOrFail($id);

        if ($lead->agent_id !== $user->id) {
            abort(403, 'Este lead não pertence a si.');
        }

        // LF-100376: antes da validação (o pedido expurgado não tem nome nem
        // email, e o «campo obrigatório» escondia a razão). Relida abaixo.
        if (\App\Models\Lead::anyProcessRgpdLocked(\App\Models\Lead::where('real_estate_lead_id', $lead->id)->pluck('proposal_id'))) {
            abort(403, \App\Models\Lead::RGPD_REFUSED_EDIT_REFUSAL, ['X-Refusal-Reason' => '1']);
        }

        // LF-100644: um pedido apagado no Centro de Leads já não tem pessoa. O
        // trigger real_estate_leads_erased_fence põe nome/email/telefone/notas a
        // nulo em qualquer escrita (também a de um formulário antigo); aqui só
        // se deixa de os exigir, para o estado e as datas continuarem editáveis.
        $personal = $lead->erased_at ? 'nullable' : 'required';
        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'name' => $personal.'|string|max:255',
            'email' => $personal.'|string|email|max:255',
            'phone' => $personal.'|string|max:255',
            'inquiry_date' => 'required|date',
            'status' => 'required|in:interested,viewing,offer,closed,lost',
            'notes' => 'nullable|string',
            'follow_up_date' => 'nullable|date',
        ]);

        // LF-100376: o pedido do site que trouxe a lead de um processo «Recusado
        // RGPD» foi expurgado pela retirada (nome, email, telefone, notas a
        // nulo). Editá-lo voltava a escrevê-los. Mesma tranca, relida debaixo do
        // bloqueio do processo, do LeadController::update.
        \Illuminate\Support\Facades\DB::transaction(function () use ($lead, $validated) {
            $proposalIds = \App\Models\Lead::where('real_estate_lead_id', $lead->id)->pluck('proposal_id');
            if (\App\Models\Lead::anyProcessRgpdLocked($proposalIds, lock: true)) {
                abort(403, \App\Models\Lead::RGPD_REFUSED_EDIT_REFUSAL, ['X-Refusal-Reason' => '1']);
            }
            $lead->update($validated);
        });

        return redirect()->back()->with('success', 'Lead atualizado com sucesso.');
    }

    /**
     * Delete a lead
     */
    public function deleteLead($id)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        if ($userRole !== 'RealEstateAgent') {
            abort(403, 'Apenas agentes imobiliários podem eliminar leads.');
        }

        $lead = RealEstateLead::findOrFail($id);

        if ($lead->agent_id !== $user->id) {
            abort(403, 'Este lead não pertence a si.');
        }

        $lead->delete();

        return redirect()->back()->with('success', 'Lead eliminado com sucesso.');
    }
}

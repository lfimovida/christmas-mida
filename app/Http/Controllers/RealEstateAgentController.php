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
     * Display statistics for the agent
     */
    public function statistics()
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        if ($userRole !== 'RealEstateAgent') {
            abort(403, 'Apenas agentes imobiliários podem aceder a esta página.');
        }

        // Get houses by status
        $houses = House::where('agent_id', $user->id)->get();
        $totalHouses = $houses->count();
        $pendingHouses = $houses->where('status', 'pending')->count();
        $approvedHouses = $houses->where('status', 'approved')->count();
        $activeHouses = $houses->where('is_active', true)->count();

        // Get total inquiries (leads)
        $totalInquiries = RealEstateLead::where('agent_id', $user->id)->count();

        // Get recent inquiries (current month)
        $recentInquiries = RealEstateLead::where('agent_id', $user->id)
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
            ]
        ]);
    }

    /**
     * Display leads management page
     */
    public function leads(Request $request)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        if ($userRole !== 'RealEstateAgent') {
            abort(403, 'Apenas agentes imobiliários podem aceder a esta página.');
        }

        // Projeção explícita: o payload enviado para o browser do agente só deve conter
        // as colunas que a página usa. Em particular, `ip_address` e `user_agent` são
        // dados pessoais de visitantes públicos e NUNCA devem sair para o frontend.
        $query = RealEstateLead::query()
            ->select(self::LEAD_PUBLIC_COLUMNS)
            ->where('agent_id', $user->id)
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
        $houses = House::where('agent_id', $user->id)
            ->orderBy('title')
            ->get(['id', 'title', 'location']);

        return Inertia::render('RealEstateAgent/Leads', [
            'leads' => $leads,
            'houses' => $houses,
            'filters' => [
                'status' => $request->status,
                'house_id' => $request->house_id,
            ]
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
        \App\Services\LeadCaptureService::captureFromRealEstate($realEstateLead);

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

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'phone' => 'required|string|max:255',
            'inquiry_date' => 'required|date',
            'status' => 'required|in:interested,viewing,offer,closed,lost',
            'notes' => 'nullable|string',
            'follow_up_date' => 'nullable|date',
        ]);

        $lead->update($validated);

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

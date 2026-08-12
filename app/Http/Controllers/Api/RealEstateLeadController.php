<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RealEstateLead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RealEstateLeadController extends Controller
{
    /**
     * Store a new real estate lead.
     */
    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'house_id' => 'required|exists:houses,id',
                'agent_id' => 'nullable|exists:users,id',
                'source' => 'nullable|string|max:255',
            ]);

            $realEstateLead = RealEstateLead::create([
                'house_id' => $validated['house_id'],
                'agent_id' => $validated['agent_id'] ?? null,
                'source' => $validated['source'] ?? 'whatsapp_contact',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            // Reconcile into the general CRM pipeline (de-duped by the
            // real-estate link so a re-tracked interest never double-creates).
            // Best-effort — the tracker endpoint must always return 201.
            \App\Services\LeadCaptureService::captureFromRealEstate($realEstateLead);

            return response()->json(['success' => true], 201);
        } catch (\Exception $e) {
            Log::error('Failed to store real estate lead: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to track lead'], 500);
        }
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DynamicSettingChangeProposal;
use App\Services\DynamicSettings\DynamicSettingService;
use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class DynamicSettingsController extends Controller
{
    public function __construct(private DynamicSettingService $service) {}

    public function index(Request $request)
    {
        abort_unless(Features::dynamicFinancialSettings(), 404);
        abort_unless($this->service->canView(Auth::user()), 403);

        $proposals = DynamicSettingChangeProposal::with(['observation', 'decider'])
            ->when($request->integer('proposal'), fn ($query, $id) => $query->whereKey($id))
            ->latest('id')->paginate(25)->withQueryString();
        $proposals->through(function ($proposal) {
            $observation = $proposal->observation;

            return [
                'id' => $proposal->id,
                'current_value' => $proposal->current_value,
                'current_version' => $proposal->current_version,
                'proposed_value' => $observation?->value,
                'status' => $proposal->status,
                'decision_note' => $proposal->decision_note,
                'applied_value' => $proposal->applied_value,
                'decided_at' => $proposal->decided_at,
                'decider' => $proposal->decider?->name,
                'created_at' => $proposal->created_at,
                'effective_date' => data_get($observation?->metadata, 'effective_date'),
                'current_effective_value' => $observation ? $this->service->currentValue($observation->variable_key) : null,
                'observation' => $observation ? [
                    'provider' => $observation->provider,
                    'variable_key' => $observation->variable_key,
                    'value' => $observation->value,
                    'unit' => $observation->unit,
                    'source_url' => $observation->source_url,
                    'reference_date' => $observation->reference_date->format('Y-m-d'),
                    'publication_date' => $observation->publication_date?->format('Y-m-d'),
                    'fetched_at' => $observation->fetched_at,
                    'metadata' => $observation->metadata,
                ] : null,
            ];
        });

        return Inertia::render('Admin/DynamicSettings', [
            'proposals' => $proposals,
            'canDecide' => $this->service->canDecide(Auth::user()),
            'euriborFrequency' => config('dynamic_financial_settings.euribor_frequency'),
            'selectedProposal' => $request->integer('proposal') ?: null,
        ]);
    }

    public function decide(Request $request, int $proposal)
    {
        abort_unless(Features::dynamicFinancialSettings(), 404);
        abort_unless($this->service->canDecide(Auth::user()), 403);
        $data = $request->validate([
            'action' => ['required', 'in:approve,reject,review'],
            'note' => ['nullable', 'string', 'max:2000', 'required_if:action,review'],
        ]);
        $status = $this->service->decide($proposal, Auth::user(), $data['action'], $data['note'] ?? null);

        return redirect()->route('admin.dynamic-settings.index', ['proposal' => $proposal], 303)->with($status === 'stale' ? 'warning' : 'success',
            $status === 'stale' ? 'A proposta ficou desatualizada e não foi aplicada.' : 'Decisão registada.');
    }
}

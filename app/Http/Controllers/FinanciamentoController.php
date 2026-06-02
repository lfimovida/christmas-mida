<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;

class FinanciamentoController extends Controller
{
    public function show()
    {
        return Inertia::render('Financiamento', [
            'creditDisclosure' => [
                'civilLiabilityPolicyNumber' => GeneralSetting::getValue('credit_intermediation_civil_liability_policy_number', ''),
                'civilLiabilityPolicyValidUntil' => GeneralSetting::getValue('credit_intermediation_civil_liability_policy_valid_until', ''),
                'insuranceContractsNumber' => GeneralSetting::getValue('credit_intermediation_insurance_contracts_number', ''),
                'insuranceContractsValidityPeriod' => GeneralSetting::getValue('credit_intermediation_insurance_contracts_validity_period', ''),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['client_email' => $request->client_email ? Str::lower($request->client_email) : '']);
        $validated = $request->validate([
            'requested_capital' => 'required|numeric|min:0',
            'financing_type' => ['required', 'string', \Illuminate\Validation\Rule::in([
                'Financiamento a 100%', 'Nova Aquisição', 'Transferência', 'Crédito Pessoal',
            ])],
            'client_name' => 'required|string|max:255',
            'client_email' => 'required|string|email|max:255',
            'client_phone' => 'required|string|max:255',
        ]);

        try {
            DB::beginTransaction();

            // Get proposal status - required field
            $proposalStatus = ProposalStatus::where('business_sector_id', 2)
                ->where('slug', 'funding-pending-validation')
                ->first();

            if (!$proposalStatus) {
                throw new \Exception('Proposal status "funding-pending-validation" not found for business sector 2 (Funding)');
            }

            // Create proposal
            $proposal = new Proposal();
            $proposal->business_sector_id = 2; // Funding
            $proposal->creator_id = null; // Public form, no creator
            $proposal->proposal_status_id = $proposalStatus->id;
            $proposal->stage = 'Novo';
            $proposal->priority = 'media'; // Default priority for public submissions
            $proposal->pending_side = 'Cliente';

            $proposal->save();

            // Initial status-history entry (parity with the staff create flow).
            // No user_id: the public form has no associated collaborator — the
            // description carries the origin instead.
            $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id' => null,
                'description' => 'Pedido submetido pelo cliente através do formulário público',
            ]));

            // Create funding proposal
            $fundingProposal = new FundingProposal();
            $fundingProposal->requested_capital = $validated['requested_capital'];
            $fundingProposal->loan_capital = $validated['requested_capital']; // Set initially to requested capital
            $fundingProposal->financing_type = $validated['financing_type'];
            $proposal->proposalDetails()->save($fundingProposal);

            // Create first account holder
            $accountHolder = new AccountHolder();
            $accountHolder->name = $validated['client_name'];
            $accountHolder->email = $validated['client_email'];
            $accountHolder->phone_number = $validated['client_phone'];
            $accountHolder->first_holder = true;
            $fundingProposal->accountHolders()->save($accountHolder);

            DB::commit();

            // Send email notification
            try {
                EmailNotificationService::send('new_funding_proposal', [
                    'client_name' => $validated['client_name'],
                    'client_email' => $validated['client_email'],
                    'client_phone' => $validated['client_phone'],
                    'requested_capital' => $validated['requested_capital'],
                    'proposal_id' => $proposal->id,
                ], $proposal);
            } catch (\Exception $e) {
                Log::warning('Failed to send new funding proposal notification: ' . $e->getMessage());
            }

            // Dispatch RGPD consent to every holder + advance stage, keeping the
            // public form in lockstep with the staff create flow. Best-effort:
            // a failure here must never block the submission.
            try {
                ProposalRgpdConsent::dispatchForProposal($proposal);
            } catch (\Throwable $e) {
                Log::warning('Failed to dispatch RGPD consent requests on public funding submission: ' . $e->getMessage(), [
                    'proposal_id' => $proposal->id,
                ]);
            }

            return back()->with('success', 'O seu pedido de financiamento foi enviado com sucesso! Entraremos em contacto em breve.');
        } catch (\Exception $e) {
            DB::rollBack();

            // Log the actual error for debugging
            Log::error('Financiamento form submission error', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'data' => $validated ?? []
            ]);

            // Return user-friendly error message
            return back()->withErrors(['error' => 'Ocorreu um erro ao enviar o pedido. Por favor, tente novamente mais tarde.']);
        }
    }
}


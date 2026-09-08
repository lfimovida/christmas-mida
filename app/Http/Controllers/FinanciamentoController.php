<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Services\EmailNotificationService;
use App\Services\ProcessAssignmentService;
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
            // LF-264 — o atalho para o simulador de crédito só aparece com a
            // superfície pública LIGADA. Ela sai desligada de origem, e um
            // convite em destaque que leva sempre a "temporariamente
            // indisponível" é pior do que convite nenhum.
            'creditSimulatorEnabled' => (bool) \App\Services\CreditSimulatorSettings::all()['simulador_publico_ativo'],
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['client_email' => $request->client_email ? Str::lower($request->client_email) : '']);
        $validated = $request->validate([
            'requested_capital' => 'required|numeric|min:0',
            'financing_type' => ['required', 'string', \Illuminate\Validation\Rule::in([
                'Financiamento a 100%', 'Nova Aquisição', 'Transferência', 'Crédito Pessoal',
                // Consumer credit (LF-267). Offered exclusively through Novo Banco;
                // stored as a distinct financing type so the process routes to it.
                'Crédito ao Consumo',
            ])],
            'client_name' => 'required|string|max:255',
            'client_email' => 'required|string|email|max:255',
            'client_phone' => 'required|string|max:255',
            // Optional by design: marketing consent must never gate a
            // financing request.
            'marketing_consent' => 'sometimes|boolean',
            // Same rule for the WhatsApp channel (LF-152): ticking it must never
            // gate a financing request either. 'sometimes|boolean' and not
            // 'nullable|boolean' — an explicit null has to fail here rather than
            // be coerced into a false, the trap ProcessManagementController's
            // updateAccountHolder documents at length.
            'whatsapp_opt_in' => 'sometimes|boolean',
        ]);

        // Kept out of $validated so it does not leak into the notification
        // template's payload — or into the Log::error data dump below.
        unset($validated['marketing_consent'], $validated['whatsapp_opt_in']);
        $marketingConsent = $request->boolean('marketing_consent');
        $whatsappOptIn = $request->boolean('whatsapp_opt_in');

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
            // Every website lead starts with the Super Gestor(a) de Crédito
            // (client rule, 2026-07-29); she reassigns by hand when a specific
            // process needs a different GC. Null when she cannot be resolved —
            // handled after the commit, where the triage alert goes out instead.
            $proposal->credit_manager_id = ProcessAssignmentService::creditManagerForWebsiteSubmission();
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

            // WhatsApp consent, given by the client himself on this form
            // (LF-152). It has to be written HERE, before the save and inside
            // the transaction, because dispatchForProposal() further down
            // re-reads the holders from the database — an opt-in set after the
            // commit would simply not be seen, and the RGPD request would go out
            // by email only.
            //
            // Set directly rather than through recordWhatsAppOptIn(): this is a
            // brand-new holder with no prior state, so there is no transition to
            // protect. _by stays null because a public route has no
            // authenticated user — whatsapp_opt_in_source is what identifies the
            // act, and a sentinel id here would collide with the User::find()
            // the process detail runs on _by.
            if ($whatsappOptIn) {
                $accountHolder->whatsapp_opt_in = true;
                $accountHolder->whatsapp_opt_in_at = now();
                $accountHolder->whatsapp_opt_in_by = null;
                $accountHolder->whatsapp_opt_in_source = AccountHolder::WHATSAPP_SOURCE_PUBLIC_FORM;
                $accountHolder->whatsapp_opt_in_text = AccountHolder::WHATSAPP_CONSENT_TEXT;
                $accountHolder->whatsapp_opt_in_ip = $request->ip();
            }

            $fundingProposal->accountHolders()->save($accountHolder);

            DB::commit();

            // After the commit, like the notification below: losing the consent
            // row must not cost us the lead.
            MarketingConsent::record(
                MarketingConsent::SOURCE_FINANCING,
                $validated['client_email'],
                $marketingConsent,
                $proposal,
                $validated['client_name'],
            );

            // Send email notification
            try {
                EmailNotificationService::send('new_funding_proposal', [
                    'client_name' => $validated['client_name'],
                    'client_email' => $validated['client_email'],
                    'client_phone' => $validated['client_phone'],
                    'requested_capital' => $validated['requested_capital'],
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                ], $proposal);
            } catch (\Exception $e) {
                Log::warning('Failed to send new funding proposal notification: ' . $e->getMessage());
            }

            // Assigned on arrival → audit it. Unassigned means the Super
            // Gestor(a) could not be resolved, which is exactly the case that
            // must not stay silent: a website lead has no consultant and no DDJ
            // to pick it up, so without this it sits invisible until somebody
            // opens the triage queue by hand. Same guard as the staff flows.
            try {
                if ($proposal->credit_manager_id) {
                    ProcessAssignmentService::recordWebsiteGcAssignment($proposal);
                } else {
                    EmailNotificationService::send('gc_process_unassigned', [
                        'proposal_id' => $proposal->id,
                        'proposal_number' => $proposal->number,
                        'client_name' => $validated['client_name'],
                        'submitted_by_name' => null,
                        'detail_url' => url("/processos/detalhe/{$proposal->id}"),
                    ], $proposal->fresh());
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to record/announce GC assignment on public funding submission: ' . $e->getMessage(), [
                    'proposal_id' => $proposal->id,
                ]);
            }

            // Dispatch RGPD consent to every holder + advance stage, keeping the
            // public form in lockstep with the staff create flow. Best-effort:
            // a failure here must never block the submission.
            // Best-effort quanto a bloquear a submissão, mas NUNCA silencioso: um
            // false (nada enviado) é registado pelo próprio dispatchForProposal,
            // com o motivo — e é o gestor(a) que tem de o corrigir.
            try {
                ProposalRgpdConsent::dispatchForProposal($proposal, 'public funding submission');
            } catch (\Throwable $e) {
                Log::error('Failed to dispatch RGPD consent requests on public funding submission: ' . $e->getMessage(), [
                    'proposal_id' => $proposal->id,
                ]);
            }

            // CRM capture: mirror this public funding request into the leads
            // pipeline (de-duped by phone/email) and link it to the proposal we
            // just created, so the commercial team sees it on the board.
            \App\Services\LeadCaptureService::capture([
                'source' => 'microsite',
                'interest' => 'financiamento',
                'name' => $validated['client_name'],
                'email' => $validated['client_email'],
                'phone' => $validated['client_phone'],
                'proposal_id' => $proposal->id,
            ]);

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


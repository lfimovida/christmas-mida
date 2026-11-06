<?php

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Notifications\NewFinancingRequestLeadNotification;
use App\Services\EmailNotificationService;
use App\Services\LeadCaptureService;
use Illuminate\Http\Request;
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
                // «Crédito Pessoal» é o produto do Novo Banco (LF-1142) e
                // «Crédito ao Consumo» o produto empresarial; a exclusividade
                // vive em App\Support\BankEligibility, não aqui.
                'Financiamento a 100%', 'Nova Aquisição', 'Transferência', 'Crédito Pessoal',
                'Crédito ao Consumo',
            ])],
            'client_name' => 'required|string|max:255',
            'client_email' => 'required|string|email|max:255',
            'client_phone' => 'required|string|max:255',
            // Optional by design: marketing consent must never gate a
            // financing request.
            'marketing_consent' => 'sometimes|boolean',
        ]);

        $marketingConsent = $request->boolean('marketing_consent');

        // LF-100248 — a request left on the public site is commercial interest,
        // not a process. It enters the Lead Centre pool (general pool rule,
        // LF-100251) and becomes a credit process only when someone qualifies
        // and converts it («Converter em proposta»), which is also when the
        // RGPD request goes out. No Proposal, no RGPD, no GC assignment here.
        $capital = number_format((float) $validated['requested_capital'], 2, ',', ' ');
        $lead = LeadCaptureService::capture([
            // LF-100249 — a public-website capture is a Lead Centre lead.
            'source' => 'centro_lf',
            'capture_channel' => Lead::CHANNEL_SITE_FINANCING,
            'interest' => 'financiamento',
            'name' => $validated['client_name'],
            'email' => $validated['client_email'],
            'phone' => $validated['client_phone'],
            'requested_capital' => $validated['requested_capital'],
            'financing_type' => $validated['financing_type'],
            'notes' => LeadCaptureService::FINANCING_NOTE_PREFIX . " {$validated['financing_type']} · {$capital} €",
        ]);

        // capture() swallows its own failures; the visitor must not be told the
        // request went through when nothing was stored.
        if (! $lead) {
            Log::error('Financiamento form submission: lead capture failed', [
                'email' => $validated['client_email'],
            ]);

            return back()->withErrors(['error' => 'Ocorreu um erro ao enviar o pedido. Por favor, tente novamente mais tarde.']);
        }

        // After the lead exists: losing the consent row must not cost us the lead.
        try {
            MarketingConsent::record(
                MarketingConsent::SOURCE_FINANCING,
                $validated['client_email'],
                $marketingConsent,
                $lead,
                $validated['client_name'],
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to record marketing consent on public funding submission: ' . $e->getMessage(), [
                'lead_id' => $lead->id,
            ]);
        }

        // A submission matching an open lead that is already being worked: the
        // alert must not say the lead is waiting to be assigned, and the assignee
        // has to hear about it. capture() updated its capital/type only when the
        // submission carried both contacts; otherwise (LF-100637) the lead did
        // not change and the alert says the contacts are unconfirmed.
        $assignee = ! $lead->wasRecentlyCreated && $lead->assigned_consultant_id
            ? User::find($lead->assigned_consultant_id)
            : null;

        // LF-100637 — at most one "unconfirmed" alert per lead per hour; the same
        // answer to the visitor, and the timeline keeps every submission.
        if ($lead->captureContactsUnconfirmed && ! LeadCaptureService::claimUnconfirmedAlert($lead)) {
            return back()->with('success', 'O seu pedido de financiamento foi enviado com sucesso! Entraremos em contacto em breve.');
        }

        $alert = [
            'lead_id' => $lead->id,
            'lead_name' => $validated['client_name'],
            'lead_email' => $validated['client_email'],
            'lead_phone' => $validated['client_phone'],
            'requested_capital' => $validated['requested_capital'],
            'financing_type' => $validated['financing_type'],
            'marketing_consent' => $marketingConsent,
            'detail_url' => route('leads.show', $lead->id),
            'assigned_name' => $assignee?->name,
            'contacts_unconfirmed' => $lead->captureContactsUnconfirmed,
        ];

        // The assignee is excluded from the role recipients so a manager who
        // holds the lead is not told twice.
        EmailNotificationService::send('new_financing_request_lead', $alert, $lead, null, $assignee?->id);

        if ($assignee) {
            try {
                $assignee->notify(new NewFinancingRequestLeadNotification($alert, $lead));
            } catch (\Throwable $e) {
                Log::warning('Failed to notify the assignee of a repeat financing request: ' . $e->getMessage(), [
                    'lead_id' => $lead->id,
                ]);
            }
        }

        return back()->with('success', 'O seu pedido de financiamento foi enviado com sucesso! Entraremos em contacto em breve.');
    }
}


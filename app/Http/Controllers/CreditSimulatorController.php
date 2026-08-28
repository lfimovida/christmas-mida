<?php

namespace App\Http\Controllers;

use App\Models\CreditSimulationLead;
use App\Models\GeneralSetting;
use App\Services\CreditSimulatorService;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;

// LF-264 — simulador de crédito genérico.
//
// Duas superfícies sobre o mesmo motor (CreditSimulatorService):
//  - Pública  (/simular-credito): lead ANTES dos resultados. O POST guarda o
//    lead + inputs em sessão e só a página de resultados calcula/mostra os
//    cenários — sem lead em sessão, os resultados não existem.
//  - Privada  (/simulador-credito): sem captura de lead; POST JSON devolve os
//    cenários (mesmo padrão dos restantes simuladores internos).
//
// Auto-contido: nada aqui escreve em proposals nem em mapas de simulação.
class CreditSimulatorController extends Controller
{
    private const SESSION_KEY = 'credit_simulator_public';

    // ---------------------------------------------------------------- público

    public function publicShow()
    {
        return Inertia::render('Public/SimularCredito', [
            'creditDisclosure' => $this->creditDisclosure(),
        ]);
    }

    public function publicStore(Request $request)
    {
        $request->merge(['client_email' => $request->client_email ? Str::lower($request->client_email) : '']);
        $validated = $request->validate([
            'client_name' => 'required|string|max:255',
            'client_email' => 'required|string|email|max:255',
            'client_phone' => 'required|string|max:255',
            // "accepted" e não "boolean": sem RGPD e política de privacidade
            // aceites não há lead nem resultados.
            'data_consent' => 'accepted',
            'privacy_consent' => 'accepted',
            'marketing_consent' => 'sometimes|boolean',
        ] + $this->simulationRules());

        $lead = CreditSimulationLead::create([
            'name' => $validated['client_name'],
            'email' => $validated['client_email'],
            'phone' => $validated['client_phone'],
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => (bool) ($validated['marketing_consent'] ?? false),
            'loan_amount' => $validated['loan_amount'],
            'acquisition_value' => $validated['acquisition_value'] ?? null,
            'term_years' => $validated['term_years'],
            'birth_date_1' => $validated['birth_date_1'],
            'birth_date_2' => $validated['birth_date_2'] ?? null,
        ]);

        session([self::SESSION_KEY => [
            'lead_id' => $lead->id,
            'inputs' => $this->simulationInputs($validated),
        ]]);

        return redirect()->route('credit-simulator.public.results');
    }

    public function publicResults(CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer)
    {
        $state = session(self::SESSION_KEY);
        if (! $state || empty($state['lead_id'])) {
            // Resultados só DEPOIS do lead — acesso direto volta ao formulário.
            return redirect()->route('credit-simulator.public');
        }

        // O prémio cotado fica em sessão: um refresh da página de resultados
        // não deve voltar a bater no SOAP do segurador.
        $result = $this->runSimulation($simulator, $insurer, $state['inputs'], $state['insurance_monthly'] ?? null);
        if (! $result['insurance_unavailable'] && ! isset($state['insurance_monthly'])) {
            $state['insurance_monthly'] = $result['insurance_monthly'];
            session([self::SESSION_KEY => $state]);
        }

        return Inertia::render('Public/SimularCreditoResultados', [
            'inputs' => $state['inputs'],
            'scenarios' => $result['scenarios'],
            'insuranceUnavailable' => $result['insurance_unavailable'],
            'creditDisclosure' => $this->creditDisclosure(),
        ]);
    }

    // ---------------------------------------------------------------- privado

    public function internalShow(Request $request)
    {
        // Pré-preenchível por query string (ex.: link enviado por um colega:
        // /simulador-credito?loan_amount=180000&term_years=30).
        $prefill = $request->only([
            'loan_amount', 'acquisition_value', 'term_years', 'birth_date_1', 'birth_date_2',
        ]);

        return Inertia::render('Simulate/CreditSimulator', [
            'prefill' => $prefill,
        ]);
    }

    public function internalSimulate(Request $request, CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer)
    {
        $validated = $request->validate($this->simulationRules());

        $result = $this->runSimulation($simulator, $insurer, $this->simulationInputs($validated));

        return response()->json([
            'scenarios' => $result['scenarios'],
            'insurance_unavailable' => $result['insurance_unavailable'],
        ]);
    }

    // ---------------------------------------------------------------- interno

    private function simulationRules(): array
    {
        return [
            'loan_amount' => 'required|numeric|min:1000|max:99999999',
            'acquisition_value' => 'nullable|numeric|min:0|max:99999999',
            'term_years' => 'required|integer|min:1|max:'.RealVidaHabitacaoSimulator::MAX_TERM_YEARS,
            'birth_date_1' => 'required|date|before:today',
            'birth_date_2' => 'nullable|date|before:today',
        ];
    }

    private function simulationInputs(array $validated): array
    {
        return [
            'loan_amount' => (float) $validated['loan_amount'],
            'acquisition_value' => isset($validated['acquisition_value']) && $validated['acquisition_value'] !== null
                ? (float) $validated['acquisition_value']
                : null,
            'term_years' => (int) $validated['term_years'],
            'birth_date_1' => $validated['birth_date_1'],
            'birth_date_2' => $validated['birth_date_2'] ?? null,
        ];
    }

    /**
     * Corre o motor: cota o seguro de vida no nosso simulador (RealVida) e
     * constrói os cenários. A cotação degrada graciosamente — SOAP em baixo ou
     * recusa do segurador nunca impedem a simulação, a linha fica "indicativo
     * indisponível".
     *
     * Sem PII para além do necessário à cotação (datas de nascimento + capital
     * + prazo); nenhum dado do cliente passa por IA.
     *
     * @return array{scenarios: array, insurance_unavailable: bool, insurance_monthly: ?float}
     */
    private function runSimulation(CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer, array $inputs, ?float $cachedLifeMonthly = null): array
    {
        $lifeMonthly = $cachedLifeMonthly;
        if ($lifeMonthly === null) {
            try {
                $quote = $insurer->quoteMonthly([
                    'birth_date_1' => $inputs['birth_date_1'],
                    'birth_date_2' => $inputs['birth_date_2'],
                    'capital' => $inputs['loan_amount'],
                    'term_years' => $inputs['term_years'],
                ]);
                $lifeMonthly = $quote['monthly'] ?? null;
            } catch (\Throwable $e) {
                Log::info('Credit simulator: life-insurance quote unavailable — '.$e->getMessage());
            }
        }

        return [
            'scenarios' => $simulator->buildScenarios(
                $inputs['loan_amount'],
                $inputs['acquisition_value'],
                $inputs['term_years'],
                $lifeMonthly
            ),
            'insurance_unavailable' => $lifeMonthly === null,
            'insurance_monthly' => $lifeMonthly,
        ];
    }

    private function creditDisclosure(): array
    {
        return [
            'civilLiabilityPolicyNumber' => GeneralSetting::getValue('credit_intermediation_civil_liability_policy_number', ''),
            'civilLiabilityPolicyValidUntil' => GeneralSetting::getValue('credit_intermediation_civil_liability_policy_valid_until', ''),
            'insuranceContractsNumber' => GeneralSetting::getValue('credit_intermediation_insurance_contracts_number', ''),
            'insuranceContractsValidityPeriod' => GeneralSetting::getValue('credit_intermediation_insurance_contracts_validity_period', ''),
        ];
    }
}

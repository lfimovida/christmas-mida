<?php

namespace App\Imports;

use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyPriceHistory;
use App\Models\User;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\PolicyStatus;
use App\Models\ImportConflict;
use Maatwebsite\Excel\Concerns\ToCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Carbon\Carbon;

abstract class RealVidaBaseImport implements ToCollection
{
    protected $headers = [];
    protected $conflicts = [];
    protected $stats = [
        'policies_created' => 0,
        'policies_updated' => 0,
        'payments_created' => 0,
        'payments_updated' => 0,
        'conflicts' => 0,
        'skipped' => 0,
    ];

    abstract protected function getPaymentStatus(): string;
    abstract protected function getSourceFileName(): string;

    public function collection(Collection $rows)
    {
        if ($rows->isEmpty()) {
            Log::warning("Excel file is empty or unreadable.");
            return;
        }

        Log::info("Processing Real Vida file: " . $this->getSourceFileName());

        // Map headers
        $this->mapHeaders($rows->first());

        // Process remaining rows
        foreach ($rows->skip(1) as $index => $row) {
            try {
                // Skip empty rows
                $situacao = $this->getValue($row, 'Situacao');
                if (empty($situacao)) {
                    continue;
                }

                $this->processRow($row, $index);
            } catch (\Exception $e) {
                Log::error("Error processing row {$index}: " . $e->getMessage());
                $this->stats['skipped']++;
            }
        }

        $this->logStats();
    }

    protected function processRow($row, $index)
    {
        // Extract policy data
        $modalidade = $this->getValue($row, 'Modalidade');
        $apolice = $this->getValue($row, 'Apolice');
        // Prevent double-prefixing if apolice already contains the modalidade prefix
        if (str_starts_with((string)$apolice, "{$modalidade}/")) {
            $policyNumber = $apolice;
        } else {
            $policyNumber = "{$modalidade}/{$apolice}";
        }
        $agentCode = $this->getValue($row, 'Cod. Agente');
        
        Log::info("Processing row {$index}: Policy {$policyNumber}, Agent Code: '{$agentCode}'");

        // Find or create policy
        $policy = $this->findOrCreatePolicy($row, $policyNumber, $agentCode);

        if (!$policy) {
            Log::warning("Could not find or create policy: {$policyNumber}");
            $this->stats['skipped']++;
            return;
        }

        // Process payment
        $this->processPayment($policy, $row);
    }

    protected function findOrCreatePolicy($row, string $policyNumber, ?string $agentCode): ?Policy
    {
        // Try to find existing policy
        $policy = Policy::where('number', $policyNumber)->first();

        if ($policy) {
            $changed = false;

            // Track price changes
            $newBaseApi = $this->parseDecimal($this->getValue($row, 'Premio Comercial'));
            if ($newBaseApi !== null && (float) $policy->base_api !== (float) $newBaseApi) {
                $emissionDate = $this->getFormattedDate($row, 'Data Emissao');
                PolicyPriceHistory::recordIfChanged(
                    $policy, $newBaseApi, (float) $policy->complementary_api, 'rvs_import',
                    $emissionDate ? Carbon::parse($emissionDate) : now()
                );
                $policy->base_api = $newBaseApi;
                $changed = true;
            }

            // Update agent code if missing
            if (empty($policy->real_vida_agent_code) && !empty($agentCode)) {
                $policy->real_vida_agent_code = $agentCode;
                $changed = true;
            }

            if ($changed) {
                $policy->save();
            }

            return $policy;
        }

        // Policy doesn't exist - create it
        Log::info("Creating new policy from Real Vida data: {$policyNumber}");

        // Find user by agent code (can be null)
        $user = $this->findOrCreateUser($agentCode);

        // Extract policy data
        $nif = $this->getValue($row, 'NIF');
        $produto = $this->getValue($row, 'Produto');
        $premioComercial = $this->parseDecimal($this->getValue($row, 'Premio Comercial'));
        $startDate = $this->getFormattedDate($row, 'Data Emissao');

        // Try to determine insurance type from product name
        $insuranceType = $this->findInsuranceTypeFromProduct($produto);
        if (!$insuranceType) {
            Log::warning("Could not determine insurance type for product: {$produto}");
            return null;
        }

        // Get default policy status
        $policyStatus = PolicyStatus::first();
        if (!$policyStatus) {
            Log::error("No policy status found in database");
            return null;
        }

        // Create the policy
        $policy = Policy::create([
            'number' => $policyNumber,
            'start_date' => $startDate ?: now(),
            'cancel_date' => null,
            'base_api' => $premioComercial, // Using commercial premium as API for now
            'complementary_api' => 0,
            'taxpayer_number' => $nif,
            'insurance_type_id' => $insuranceType->id,
            'policy_status_id' => $policyStatus->id,
            'payment_splitting_id' => null,
            'user_id' => $user?->id,
            'proposal_id' => null,
            'real_vida_agent_code' => $agentCode,
        ]);

        $this->stats['policies_created']++;
        Log::info("Created policy {$policyNumber}" . ($user ? " for user {$user->name}" : " without user assignment (agent code: {$agentCode})"));

        return $policy;
    }

    protected function findOrCreateUser(?string $agentCode): ?User
    {
        if (empty($agentCode)) {
            return null;
        }

        // Try to find user by agent code
        $user = User::where('agent_code', $agentCode)->first();

        if (!$user) {
            Log::warning("No user found with agent code: {$agentCode}");
            // Don't auto-create users - this should be done manually
            return null;
        }

        return $user;
    }

    protected function findInsuranceTypeFromProduct(string $produto): ?InsuranceType
    {
        // Map product names to insurance type slugs
        $productMapping = [
            'VIDA HABITAÇÃO' => 'home-life',
            'VIDA PLENO' => 'full-life',
            'SAÚDE' => 'health-hospitalization',
            'ACIDENTES PESSOAIS' => 'personal-accidents',
            'INCAPACIDADE POR ACIDENTE' => 'personal-accidents', // Map disability by accident to personal accidents
            'INCAPACIDADE POR DOENÇA' => 'health-hospitalization', // Map disability by illness to health
        ];

        foreach ($productMapping as $keyword => $slug) {
            if (stripos($produto, $keyword) !== false) {
                return InsuranceType::where('slug', $slug)->first();
            }
        }

        Log::warning("Could not find insurance type mapping for product: {$produto}");
        return null;
    }

    protected function processPayment(Policy $policy, $row)
    {
        $receiptNumber = $this->getValue($row, 'Recibo');

        // Check if payment already exists
        $existingPayment = PolicyPayment::where('receipt_number', $receiptNumber)->first();

        $paymentData = $this->extractPaymentData($row, $policy);

        if ($existingPayment) {
            // Check for conflicts
            if ($this->detectConflicts($existingPayment, $paymentData)) {
                $this->stats['conflicts']++;
                return;
            }

            // Update existing payment
            $existingPayment->update($paymentData);
            $this->stats['payments_updated']++;
            Log::info("Updated payment {$receiptNumber}");
        } else {
            // Create new payment
            PolicyPayment::create($paymentData);
            $this->stats['payments_created']++;
            Log::info("Created payment {$receiptNumber}");
        }

        // Update policy payment status
        $policy->updatePaymentStatus();
    }

    protected function extractPaymentData($row, Policy $policy): array
    {
        $receiptNumber = $this->getValue($row, 'Recibo');
        $premiumTotal = $this->parseDecimal($this->getValue($row, 'Prémio Total'));
        $premiumCommercial = $this->parseDecimal($this->getValue($row, 'Premio Comercial'));
        $commission = $this->parseDecimal($this->getValue($row, 'Comissao'));
        $emissionDate = $this->getFormattedDate($row, 'Data Emissao');
        $periodFrom = $this->getFormattedDate($row, 'Data Periodo De');
        $periodTo = $this->getFormattedDate($row, 'Data Periodo Ate');
        $dueDate = $this->getFormattedDate($row, 'Data Vencimento');
        $daysOverdue = intval($this->getValue($row, 'Dias Em Atraso') ?? 0);
        $situacao = $this->getValue($row, 'Situacao');
        $cobranca = $this->getValue($row, 'Cobrança');
        $posicaoSDD = $this->getValue($row, 'Posicao SDD');
        $policyType = $this->getValue($row, 'Espécie');

        return [
            'policy_id' => $policy->id,
            'receipt_number' => $receiptNumber,
            'premium_total' => $premiumTotal,
            'premium_commercial' => $premiumCommercial,
            'commission_amount' => $commission,
            'emission_date' => $emissionDate,
            'period_from' => $periodFrom,
            'period_to' => $periodTo,
            'due_date' => $dueDate,
            'payment_date' => $this->getPaymentStatus() === 'paid' ? now() : null,
            'payment_status' => $this->getPaymentStatus(),
            'collection_status' => $situacao,
            'cobranca_type' => $cobranca,
            'posicao_sdd' => $posicaoSDD,
            'days_overdue' => $daysOverdue,
            'policy_type' => $policyType,
            'source_file' => $this->getSourceFileName(),
            'import_date' => now(),
        ];
    }

    protected function detectConflicts(PolicyPayment $existingPayment, array $newData): bool
    {
        // Check if important fields differ
        $importantFields = ['payment_status', 'premium_commercial', 'commission_amount'];
        $hasConflict = false;

        foreach ($importantFields as $field) {
            if (isset($newData[$field]) && 
                $existingPayment->$field != $newData[$field]) {
                
                // Only consider it a conflict if the existing data is newer
                if ($existingPayment->import_date > now()->subMinutes(5)) {
                    $hasConflict = true;
                    break;
                }
            }
        }

        if ($hasConflict) {
            ImportConflict::createConflict(
                'payment_data_mismatch',
                $existingPayment->policy->number,
                $existingPayment->receipt_number,
                $existingPayment->only($importantFields),
                array_intersect_key($newData, array_flip($importantFields)),
                $this->getSourceFileName()
            );

            Log::warning("Conflict detected for payment {$existingPayment->receipt_number}");
            return true;
        }

        return false;
    }

    protected function mapHeaders($headerRow)
    {
        foreach ($headerRow as $index => $columnName) {
            $columnName = strtolower(trim($columnName));
            $this->headers[$columnName] = $index;
        }
    }

    protected function getValue($row, $columnName)
    {
        $columnName = strtolower(trim($columnName));
        $index = $this->headers[$columnName] ?? null;
        return $index !== null ? ($row[$index] ?? null) : null;
    }

    protected function getFormattedDate($row, $columnName)
    {
        $value = $this->getValue($row, $columnName);

        if (empty($value)) {
            return null;
        }

        // Check if value is a number (Excel date format)
        if (is_numeric($value)) {
            try {
                return Date::excelToDateTimeObject($value)->format('Y-m-d');
            } catch (\Exception $e) {
                Log::warning("Could not parse date: {$value}");
                return null;
            }
        }

        // Try to parse as date string
        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Exception $e) {
            Log::warning("Could not parse date string: {$value}");
            return null;
        }
    }

    protected function parseDecimal($value): ?float
    {
        if (empty($value)) {
            return null;
        }

        // Remove any spaces
        $value = str_replace(' ', '', $value);
        
        // Replace comma with dot for decimal parsing
        $value = str_replace(',', '.', $value);

        return floatval($value);
    }

    public function hasConflicts(): bool
    {
        return count($this->conflicts) > 0 || $this->stats['conflicts'] > 0;
    }

    public function getStats(): array
    {
        return $this->stats;
    }

    protected function logStats()
    {
        Log::info("Import completed for {$this->getSourceFileName()}:");
        Log::info("  Policies created: {$this->stats['policies_created']}");
        Log::info("  Policies updated: {$this->stats['policies_updated']}");
        Log::info("  Payments created: {$this->stats['payments_created']}");
        Log::info("  Payments updated: {$this->stats['payments_updated']}");
        Log::info("  Conflicts: {$this->stats['conflicts']}");
        Log::info("  Skipped: {$this->stats['skipped']}");
    }
}


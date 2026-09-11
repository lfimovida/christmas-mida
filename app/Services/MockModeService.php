<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

class MockModeService
{
    /**
     * Formando(a) e MAIS NADA — o único utilizador que entra em modo simulação.
     *
     * LF-100204: era hasRole('Trainee'). Um Consultor que também tivesse o
     * papel de Formando ficava "em simulação" para este serviço, enquanto os
     * controladores o tratavam como Consultor e seguiam para a base de dados,
     * onde ensureNotMockMode() rebentava com HTTP 500 (detalhe do processo).
     * Mesma regra que User::isTraineeOnly() do #293 (LF-100140).
     */
    public static function isFormandoUser(): bool
    {
        if (!Auth::check()) {
            return false;
        }

        $roles = Auth::user()->getRoleNames();
        return $roles->contains('Trainee') && $roles->diff(['Trainee'])->isEmpty();
    }

    /**
     * Check if mock mode is currently enabled
     * For Formando users: ALWAYS enabled (no session flag needed)
     * For other users: NEVER enabled (fail-safe)
     * 
     * FAIL-SAFE: Non-Formando users can NEVER be in mock mode, even if session flag is set
     */
    public static function isMockModeEnabled(): bool
    {
        // For Formando users, mock mode is ALWAYS enabled
        // No need to check session flag - they're always in mock mode
        return self::isFormandoUser();
    }

    /**
     * Enable mock mode for the current user
     * Only allowed if user has "Formando" role
     * 
     * @return bool True if mock mode was enabled, false otherwise
     */
    public static function enableMockMode(): bool
    {
        // Strict role check - only Formando users can enable mock mode
        if (!self::isFormandoUser()) {
            Log::warning('Attempt to enable mock mode by non-Formando user', [
                'user_id' => Auth::id(),
                'user_email' => Auth::user()?->email,
                'roles' => Auth::user()?->getRoleNames()->toArray(),
                'ip' => request()->ip(),
            ]);
            return false;
        }

        Session::put('mock_mode_enabled', true);
        
        Log::info('Mock mode enabled', [
            'user_id' => Auth::id(),
            'user_email' => Auth::user()?->email,
        ]);

        return true;
    }

    /**
     * Disable mock mode
     */
    public static function disableMockMode(): void
    {
        Session::forget('mock_mode_enabled');
        
        Log::info('Mock mode disabled', [
            'user_id' => Auth::id(),
            'user_email' => Auth::user()?->email,
        ]);
    }

    /**
     * Fail-safe check before database operations
     * Throws exception if mock mode is enabled
     * 
     * @throws \Exception If mock mode is enabled
     */
    public static function ensureNotMockMode(): void
    {
        if (self::isMockModeEnabled()) {
            Log::error('CRITICAL: Database operation attempted while mock mode is enabled', [
                'user_id' => Auth::id(),
                'user_email' => Auth::user()?->email,
                'route' => request()?->route()?->getName(),
                'url' => request()->fullUrl(),
            ]);
            
            throw new \Exception('Mock mode is enabled - database operations are not allowed');
        }
    }

    /**
     * Store mock proposal in session
     */
    public static function storeMockProposal(array $proposal): string
    {
        if (!self::isMockModeEnabled()) {
            throw new \Exception('Cannot store mock proposal - mock mode is not enabled');
        }

        $proposals = Session::get('mock_proposals', []);
        $id = 'mock_proposal_' . (count($proposals) + 1);
        $proposal['id'] = $id;
        $proposal['is_mock'] = true;
        $proposal['created_at'] = now()->toDateTimeString();
        
        $proposals[] = $proposal;
        Session::put('mock_proposals', $proposals);

        return $id;
    }

    /**
     * Get all mock proposals for current user
     */
    public static function getMockProposals(): array
    {
        if (!self::isMockModeEnabled()) {
            return [];
        }

        return Session::get('mock_proposals', []);
    }

    /**
     * Get a specific mock proposal by ID
     */
    public static function getMockProposal(string $id): ?array
    {
        if (!self::isMockModeEnabled()) {
            return null;
        }

        $proposals = self::getMockProposals();
        foreach ($proposals as $proposal) {
            if ($proposal['id'] === $id) {
                return $proposal;
            }
        }

        return null;
    }

    /**
     * Update a mock proposal
     */
    public static function updateMockProposal(string $id, array $data): bool
    {
        if (!self::isMockModeEnabled()) {
            return false;
        }

        $proposals = Session::get('mock_proposals', []);
        foreach ($proposals as $index => $proposal) {
            if ($proposal['id'] === $id) {
                $proposals[$index] = array_merge($proposal, $data);
                $proposals[$index]['updated_at'] = now()->toDateTimeString();
                Session::put('mock_proposals', $proposals);
                return true;
            }
        }

        return false;
    }

    /**
     * Delete a mock proposal
     */
    public static function deleteMockProposal(string $id): bool
    {
        if (!self::isMockModeEnabled()) {
            return false;
        }

        $proposals = Session::get('mock_proposals', []);
        $proposals = array_filter($proposals, function ($proposal) use ($id) {
            return $proposal['id'] !== $id;
        });
        Session::put('mock_proposals', array_values($proposals));

        return true;
    }

    /**
     * Store mock policy in session
     */
    public static function storeMockPolicy(array $policy): string
    {
        if (!self::isMockModeEnabled()) {
            throw new \Exception('Cannot store mock policy - mock mode is not enabled');
        }

        $policies = Session::get('mock_policies', []);
        $id = 'mock_policy_' . (count($policies) + 1);
        $policy['id'] = $id;
        $policy['is_mock'] = true;
        $policy['created_at'] = now()->toDateTimeString();
        
        $policies[] = $policy;
        Session::put('mock_policies', $policies);

        return $id;
    }

    /**
     * Get all mock policies for current user
     */
    public static function getMockPolicies(): array
    {
        if (!self::isMockModeEnabled()) {
            return [];
        }

        return Session::get('mock_policies', []);
    }

    /**
     * Get a specific mock policy by ID
     */
    public static function getMockPolicy(string $id): ?array
    {
        if (!self::isMockModeEnabled()) {
            return null;
        }

        $policies = self::getMockPolicies();
        foreach ($policies as $policy) {
            if ($policy['id'] === $id) {
                return $policy;
            }
        }

        return null;
    }

    /**
     * Store mock simulation in session
     */
    public static function storeMockSimulation(array $simulation): string
    {
        if (!self::isMockModeEnabled()) {
            throw new \Exception('Cannot store mock simulation - mock mode is not enabled');
        }

        $simulations = Session::get('mock_simulations', []);
        $id = 'mock_simulation_' . (count($simulations) + 1);
        $simulation['id'] = $id;
        $simulation['is_mock'] = true;
        $simulation['created_at'] = now()->toDateTimeString();
        
        $simulations[] = $simulation;
        Session::put('mock_simulations', $simulations);

        return $id;
    }

    /**
     * Get all mock simulations for current user
     */
    public static function getMockSimulations(): array
    {
        if (!self::isMockModeEnabled()) {
            return [];
        }

        return Session::get('mock_simulations', []);
    }

    /**
     * Store mock process in session
     */
    public static function storeMockProcess(array $process): string
    {
        if (!self::isMockModeEnabled()) {
            throw new \Exception('Cannot store mock process - mock mode is not enabled');
        }

        $processes = Session::get('mock_processes', []);
        $id = 'mock_process_' . (count($processes) + 1);
        $process['id'] = $id;
        $process['is_mock'] = true;
        $process['created_at'] = now()->toDateTimeString();
        
        $processes[] = $process;
        Session::put('mock_processes', $processes);

        return $id;
    }

    /**
     * Get all mock processes for current user
     */
    public static function getMockProcesses(): array
    {
        if (!self::isMockModeEnabled()) {
            return [];
        }

        return Session::get('mock_processes', []);
    }

    /**
     * Update a mock process
     */
    public static function updateMockProcess(string $id, array $data): bool
    {
        if (!self::isMockModeEnabled()) {
            return false;
        }

        $processes = Session::get('mock_processes', []);
        foreach ($processes as $index => $process) {
            if ($process['id'] === $id) {
                $processes[$index] = array_merge($process, $data);
                $processes[$index]['updated_at'] = now()->toDateTimeString();
                Session::put('mock_processes', $processes);
                return true;
            }
        }

        return false;
    }

    /**
     * Store mock performance analysis in session
     */
    public static function storeMockPerformanceAnalysis(array $analysis): string
    {
        if (!self::isMockModeEnabled()) {
            throw new \Exception('Cannot store mock performance analysis - mock mode is not enabled');
        }

        $analyses = Session::get('mock_performance_analyses', []);
        $key = 'mock_performance_' . Auth::id() . '_' . $analysis['year'] . '_' . $analysis['month'];
        $analysis['id'] = $key;
        $analysis['is_mock'] = true;
        $analysis['created_at'] = now()->toDateTimeString();
        $analysis['updated_at'] = now()->toDateTimeString();
        
        // Store or update by key (year_month combination)
        $analyses[$key] = $analysis;
        Session::put('mock_performance_analyses', $analyses);

        return $key;
    }

    /**
     * Get mock performance analysis for current user and month
     */
    public static function getMockPerformanceAnalysis(int $year, int $month): ?array
    {
        if (!self::isMockModeEnabled()) {
            return null;
        }

        $analyses = Session::get('mock_performance_analyses', []);
        $key = 'mock_performance_' . Auth::id() . '_' . $year . '_' . $month;
        
        return $analyses[$key] ?? null;
    }

    /**
     * Get all mock performance analyses for current user
     */
    public static function getMockPerformanceAnalyses(): array
    {
        if (!self::isMockModeEnabled()) {
            return [];
        }

        $analyses = Session::get('mock_performance_analyses', []);
        $userId = Auth::id();
        
        // Filter to only return analyses for current user
        return array_filter($analyses, function($key) use ($userId) {
            return str_starts_with($key, 'mock_performance_' . $userId . '_');
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Store mock commission receipt in session
     */
    public static function storeMockCommissionReceipt(int|string $commissionId, array $receiptData): void
    {
        if (!self::isMockModeEnabled()) {
            throw new \Exception('Cannot store mock commission receipt - mock mode is not enabled');
        }

        $receipts = Session::get('mock_commission_receipts', []);
        $key = 'mock_receipt_' . $commissionId;
        $receiptData['id'] = $key;
        $receiptData['commission_id'] = $commissionId;
        $receiptData['is_mock'] = true;
        $receiptData['created_at'] = now()->toDateTimeString();
        $receiptData['updated_at'] = now()->toDateTimeString();
        
        $receipts[$key] = $receiptData;
        Session::put('mock_commission_receipts', $receipts);
    }

    /**
     * Get mock commission receipt
     */
    public static function getMockCommissionReceipt(int|string $commissionId): ?array
    {
        if (!self::isMockModeEnabled()) {
            return null;
        }

        $receipts = Session::get('mock_commission_receipts', []);
        $key = 'mock_receipt_' . $commissionId;
        
        return $receipts[$key] ?? null;
    }

    /**
     * Clear all mock data from session
     */
    public static function clearAllMockData(): void
    {
        Session::forget('mock_proposals');
        Session::forget('mock_policies');
        Session::forget('mock_simulations');
        Session::forget('mock_processes');
        Session::forget('mock_performance_analyses');
        Session::forget('mock_commission_receipts');
        Session::forget('mock_mode_enabled');
    }
}

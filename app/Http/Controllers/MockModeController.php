<?php

namespace App\Http\Controllers;

use App\Services\MockModeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class MockModeController extends Controller
{
    /**
     * Enable mock mode for the current user
     */
    public function enable(Request $request)
    {
        $enabled = MockModeService::enableMockMode();
        
        if (!$enabled) {
            return response()->json([
                'success' => false,
                'message' => 'O modo de simulação só pode ser ativado por utilizadores Formando.'
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Mock mode enabled',
            'mock_mode_enabled' => true
        ]);
    }

    /**
     * Disable mock mode for the current user
     */
    public function disable(Request $request)
    {
        MockModeService::disableMockMode();

        return response()->json([
            'success' => true,
            'message' => 'Mock mode disabled',
            'mock_mode_enabled' => false
        ]);
    }

    /**
     * Check if mock mode is enabled
     */
    public function status(Request $request)
    {
        $isEnabled = MockModeService::isMockModeEnabled();
        $canEnable = MockModeService::isFormandoUser();

        return response()->json([
            'mock_mode_enabled' => $isEnabled,
            'can_enable' => $canEnable
        ]);
    }
}

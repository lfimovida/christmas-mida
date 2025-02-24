<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Commissions\CommissionGenerator;
use App\Services\WalletUnlock\WalletUnlockVerifier;
use Illuminate\Http\Request;
use Carbon\Carbon;

class CommissionController extends Controller
{
    protected CommissionGenerator $commission_generator;
    protected WalletUnlockVerifier $wallet_unlock_verifier;


    public function __construct(CommissionGenerator $commission_generator, WalletUnlockVerifier $wallet_unlock_verifier)
    {
        $this->commission_generator = $commission_generator;
        $this->wallet_unlock_verifier = $wallet_unlock_verifier;
    }


    public function generateCommission(Request $request) {

        $validated = $request->validate([
            'current_date' => 'nullable|date',
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $currentDate = Carbon::parse($request->input('current_date')) ?? Carbon::now();

        $user = User::where('id', $request->input('user_id'))->first();
        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => 'Invalid user provided',
            ], 500);
        }
        dd($this->commission_generator->generateCommission($user, $currentDate));
    }

    public function verifyWalletUnlock(Request $request) {

        $validated = $request->validate([
            'current_date' => 'nullable|date',
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $currentDate = Carbon::parse($request->input('current_date')) ?? Carbon::now();

        $user = User::where('id', $request->input('user_id'))->first();
        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => 'Invalid user provided',
            ], 500);
        }
        $this->wallet_unlock_verifier->verifyWalletUnlock($user, $currentDate);
    }



}

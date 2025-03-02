<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Commissions\CommissionGenerator;
use App\Services\WalletUnlock\WalletUnlockVerifier;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\CancelledDataImport;
use Illuminate\Support\Facades\Storage;



class CommissionController extends Controller
{
    protected CommissionGenerator $commission_generator;
    protected WalletUnlockVerifier $wallet_unlock_verifier;


    public function __construct(CommissionGenerator $commission_generator, WalletUnlockVerifier $wallet_unlock_verifier)
    {
        $this->commission_generator = $commission_generator;
        $this->wallet_unlock_verifier = $wallet_unlock_verifier;
    }

    public function generateCommissions() {
        return Inertia::render('Commissions/Generate');
    }

    public function generateCommissionsPost(Request $request) {

         $request->validate([
            'file' => 'required|mimes:xls,xlsx|max:2048'
        ]);

        Excel::import(new CancelledDataImport, $request->file('file'));

        return redirect()->intended(route('homepage'));

    }

    public function generateCommissionForUser(Request $request) {

        $validated = $request->validate([
            'month' => 'required|integer',
            'year' => 'required|integer',
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $user = User::where('id', $request->input('user_id'))->first();
        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => 'Invalid user provided',
            ], 500);
        }
        dd($this->commission_generator->generateCommission($user, $request->month, $request->year));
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

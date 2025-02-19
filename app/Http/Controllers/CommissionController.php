<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Commissions\CommissionGenerator;
use Illuminate\Http\Request;
use Carbon\Carbon;

class CommissionController extends Controller
{
    protected CommissionGenerator $commission_generator;

    public function __construct(CommissionGenerator $commission_generator)
    {
        $this->commission_generator = $commission_generator;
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
        $this->commission_generator->generateCommission($user, $currentDate);
    }
}

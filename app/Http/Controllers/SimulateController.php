<?php

namespace App\Http\Controllers;

use App\Models\FamilyRelationship;
use App\Models\PaymentOption;
use App\Models\PaymentSplitting;
use Inertia\Inertia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class SimulateController extends Controller
{
    private function getRVToken()
    {
        $url = 'https://sims.realvidaseguros.pt/authentication/authenticate';
        $credentials = [
            'Username' => env("RV_USERNAME"),
            'Password' => env("RV_PASSWORD"),
        ];


        try {
            $response = Http::asForm()->post($url, $credentials);

            if ($response->successful()) {
                $data = $response->json();
                return $data['token'] ?? null;
            }

            throw new \Exception('Failed to retrieve token: ' . $response->body());
        } catch (\Exception $e) {
            throw new \Exception('Error fetching token: ' . $e->getMessage());
        }
    }

    private function getSimulationResultForVP($formData, $token)
    {
        Log::info("FORMDATA:", $formData);

        // Fields to filter out
        $keysToRemove = ["name1", "name2", "policyHolderNIF"];

        if (!in_array("18", $formData["risks"])) {
            $keysToRemove[] = "risk18value";
        }

        $filteredFormData = array_diff_key($formData, array_flip($keysToRemove));
        Log::info($filteredFormData);

        $url = 'https://sims.realvidaseguros.pt/sims/fulllife/8/71';
        try {
            $response = Http::withToken($token)
                ->asJson()->post($url, $filteredFormData);
            Log::info($response);

            if ($response->successful()) {
                $data = $response->json();
                Log::info($data);
                return $data;
            }

            throw new \Exception('API call failed: ' . $response->body());
        } catch (\Exception $e) {
            throw new \Exception('Error fetching token: ' . $e->getMessage());
        }
    }

    private function getSimulationResultForHealth($formData, $token)
    {
        Log::info("FORMDATA:", $formData);

        // Fields to filter out
        $keysToRemove = ["policyHolderNIF"];

        $filteredFormData = array_diff_key($formData, array_flip($keysToRemove));

        $houseHolders = [];

        if (!empty($filteredFormData['policyHolderAge'])) {
            $houseHolders[] = [
                'idade' => (int) $filteredFormData['policyHolderAge'],
                'grauParentesco' => 1
            ];
        }

        $amount = null;
        if (!empty($filteredFormData['amount'])) {
            $amount = (int) $filteredFormData['amount'];
        }

        foreach ($filteredFormData['houseHolders'] ?? [] as $holder) {

            $houseHolders[] = [
                'idade' => (int) $holder['age'],
                'grauParentesco' => (int) $holder['relationship'],
            ];
        }

        $payload = [
            'agregados' => $houseHolders,
        ];

        if (!empty($amount)) {
            $payload['valorPretendido'] = $amount;
        }
        Log::info($payload);

        $url = 'https://sims.realvidaseguros.pt/sims/health/aggregate/ext';
        try {
            $response = Http::withToken($token)
                ->asJson()->post($url, $payload);
            Log::info($response);

            if ($response->successful()) {
                $data = $response->json();
                Log::info($data);
                return $data;
            }

            throw new \Exception('API call failed: ' . $response->body());
        } catch (\Exception $e) {
            throw new \Exception('Error fetching token: ' . $e->getMessage());
        }
    }


    public function index()
    {
        return Inertia::render('Simulate/Index');
    }

    public function vp()
    {
        $coverages = config('lf.vp_coverages');
        $props = [
            'title' => 'Simular VP',
            'type' => 'vp',
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
            'paymentOptions' => PaymentOption::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }
    public function vh()
    {
        $coverages = config('lf.vh_coverages');


        $props = [
            'title' => 'Simular VH',
            'type' => 'vh',
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
        ];

        return Inertia::render('Simulate/Index', $props);
    }
    public function health()
    {
        $props = [
            'title' => 'Simular health',
            'type' => 'health',
            'familyRelationships' => FamilyRelationship::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function simulateVP(Request $request)
    {
        Log::info($request->all());

        try {
            // Fetch the token
            $token = $this->getRVToken();

            try {
                $result = $this->getSimulationResultForVP($request->all(), $token);
                Log::info($result);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'error' => $e->getMessage(),
                ], 500);
            }

            return response()->json([
                'success' => true,
                'message' => 'Form submitted successfully',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulateHealth(Request $request)
    {

        try {
            // Fetch the token
            $token = $this->getRVToken();

            try {
                $result = $this->getSimulationResultForHealth($request->all(), $token);
                Log::info($result);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'error' => $e->getMessage(),
                ], 500);
            }

            return response()->json(
                $result,
                200
            );
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}

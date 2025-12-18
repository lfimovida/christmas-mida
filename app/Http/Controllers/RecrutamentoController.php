<?php

namespace App\Http\Controllers;

use App\Models\AcademyCandidate;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RecrutamentoController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'nomeCompleto' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'contacto' => 'required|string|max:255',
        ]);

        Log::info('Recruitment form submitted', [
            'data' => $validated
        ]);

        try {
            // Create academy candidate
            $candidate = AcademyCandidate::create([
                'nome_completo' => $validated['nomeCompleto'],
                'email' => $validated['email'],
                'contacto' => $validated['contacto'],
                'status' => 'pending',
            ]);

            Log::info('Academy candidate created', [
                'candidate_id' => $candidate->id,
                'email' => $candidate->email
            ]);

            // Add submission timestamp to data
            $dataWithTimestamp = array_merge($validated, [
                'submitted_at' => now()->format('d/m/Y H:i'),
            ]);

            // Send notification email to staff
            try {
                EmailNotificationService::send('recruitment_form_submitted', $dataWithTimestamp);
                Log::info('Recruitment staff notification sent successfully');
            } catch (\Exception $e) {
                Log::warning('Failed to send recruitment staff email: ' . $e->getMessage());
            }

            // Send confirmation email to the candidate (using dynamic email)
            try {
                EmailNotificationService::send(
                    'recruitment_candidate_confirmation',
                    $dataWithTimestamp,
                    null,
                    $validated['email'] // Dynamic email from form
                );
                Log::info('Candidate confirmation email sent to: ' . $validated['email']);
            } catch (\Exception $e) {
                Log::warning('Failed to send candidate confirmation email: ' . $e->getMessage());
            }
            
            return redirect()->route('recrutamento')->with('success', 'A sua candidatura foi enviada com sucesso! Entraremos em contacto em breve.');
        } catch (\Exception $e) {
            Log::error('Error creating academy candidate: ' . $e->getMessage(), [
                'exception' => $e->getTraceAsString()
            ]);
            return back()->withErrors([
                'email' => 'Ocorreu um erro ao enviar a candidatura. Por favor, tente novamente mais tarde.'
            ])->withInput();
        }
    }
}


<?php

namespace App\Http\Controllers;

use App\Mail\RecrutamentoMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class RecrutamentoController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'nomeCompleto' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'contacto' => 'required|string|max:255',
        ]);

        $recruitmentEmail = config('mail.contact.recruitment');
        $mailDriver = config('mail.default');
        
        Log::info('Recruitment form submitted', [
            'email' => $recruitmentEmail,
            'mail_driver' => $mailDriver,
            'data' => $validated
        ]);
        
        if (!$recruitmentEmail) {
            Log::warning('Recruitment email not configured');
            return back()->withErrors([
                'email' => 'O email de recrutamento não está configurado. Por favor, contacte o administrador.'
            ])->withInput();
        }

        // Check if mail is configured to actually send (not just log)
        if ($mailDriver === 'log') {
            Log::warning('Mail driver is set to "log" - emails will not be sent, only logged');
            return back()->withErrors([
                'email' => 'O sistema de email não está configurado. As mensagens estão a ser registadas nos logs mas não estão a ser enviadas. Por favor, configure SMTP no ficheiro .env.'
            ])->withInput();
        }

        try {
            Mail::to($recruitmentEmail)->send(new RecrutamentoMail($validated));
            Log::info('Recruitment email sent successfully');
            
            return redirect()->route('recrutamento')->with('success', 'A sua candidatura foi enviada com sucesso! Entraremos em contacto em breve.');
        } catch (\Exception $e) {
            Log::error('Error sending recruitment email: ' . $e->getMessage(), [
                'exception' => $e->getTraceAsString()
            ]);
            return back()->withErrors([
                'email' => 'Ocorreu um erro ao enviar a candidatura. Por favor, tente novamente mais tarde.'
            ])->withInput();
        }
    }
}


<?php

namespace App\Http\Controllers;

use App\Exceptions\AccountHasRetainedRecordsException;
use App\Http\Requests\ProfileUpdateRequest;
use App\Support\AccountDeletionGuard;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            // LF-100331 — o link do microsite vem do helper (hasLiveMicrosite),
            // não do slug cru: um slug antigo de quem saiu da venda abria 404.
            'micrositeUrl' => $request->user()->micrositeUrl(),
            // LF-100432 — quem tem comissões/recibos/pagamentos/processos lê
            // porquê em vez do botão «Eliminar Conta»; o destroy recusa na mesma.
            'accountDeletionBlocked' => AccountDeletionGuard::canDelete($request->user())
                ? null
                : AccountHasRetainedRecordsException::MESSAGE,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        // Explicitly exclude password to prevent accidental password changes
        $validated = $request->validated();
        unset($validated['password']);
        
        // Log profile update attempt
        Log::info('Profile update attempt', [
            'user_id' => $request->user()->id,
            'user_email' => $request->user()->email,
            'validated_fields' => array_keys($validated),
            'request_has_password' => $request->has('password'),
            'ip' => $request->ip(),
        ]);
        
        $request->user()->fill($validated);

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        // LF-100432 — a cascata a partir de `users` apagava comissões pagas,
        // recibos e processos. Recusa ANTES do logout, para a pessoa ficar no
        // perfil a ler porquê.
        try {
            AccountDeletionGuard::assertDeletable($user, ['via' => 'profile.destroy']);
        } catch (AccountHasRetainedRecordsException $e) {
            return Redirect::route('profile.edit')->withErrors(['account' => $e->getMessage()]);
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}

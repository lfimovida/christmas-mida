<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'token' => 'required',
            'email' => 'required|string|email',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        $status = Password::reset(
            array_merge($validated, ['password' => $request->password, 'password_confirmation' => $request->password_confirmation]),
            function ($user) use ($request) {
                Log::info('Legitimate password reset via NewPasswordController', [
                    'user_id' => $user->id,
                ]);

                $user->forceFill([
                    'password' => $request->password, // hashed cast handles hashing automatically
                    'remember_token' => Str::random(60),
                ])->save();

                // LF-100648 — repor a password termina todas as sessões abertas.
                $user->endAllSessions();

                event(new PasswordReset($user));
            }
        );

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        if ($status == Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('status', __($status));
        }

        // LF-100648 — um email sem conta recebe a mesma resposta que um link
        // inválido: a submissão não revela quem tem conta (cf. LF-100369).
        if ($status === Password::INVALID_USER) {
            $status = Password::INVALID_TOKEN;
        }

        throw ValidationException::withMessages([
            'email' => [trans($status)],
        ]);
    }
}

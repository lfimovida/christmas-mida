<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Str;


class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): Response
    {
        $this->authorizeRegistrar();

        // LF-100495 — só o que o select usa: os atributos do papel (visibility_scope…)
        // não vão para o browser.
        return Inertia::render('Auth/Register', ['roles' => Role::all(['id', 'name', 'display_name'])]);
    }

    /**
     * Both verbs of this route are reserved to SuperAdmin.
     *
     * The route already carries 'role:SuperAdmin' middleware; this second layer keeps the
     * guard attached to the controller so it survives the route being re-registered
     * elsewhere without that middleware.
     *
     * Uses hasRole() rather than getRoleNames()->first(): the latter collapses a multi-role
     * user down to whichever role the relation happens to return first, which would refuse a
     * genuine SuperAdmin who also holds another role (see LF-100140).
     */
    private function authorizeRegistrar(): void
    {
        if (!auth()->user()?->hasRole('SuperAdmin')) {
            abort(404);
        }
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request)
    {
        $this->authorizeRegistrar();

        $roles_names  = Role::all()->map(function ($role) {
            return $role->name;
        });

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:' . User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // Was `'role' => 'required', Rule::in($roles_names)` — a stray comma that put the
            // Rule::in under numeric key 0, so it validated a non-existent field "0" and the
            // role was never checked against the role list at all.
            'role' => ['required', Rule::in($roles_names)],
            'register_date' => 'required'
        ]);


        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'password' => $request->password, // hashed cast handles hashing automatically
            'api_token' => Str::random(60),
            'register_date' => $request->register_date
        ];

        if ($request->role == 'Consultant') {
            $data['unlock_start_date'] = $request->register_date;
        } else if ($request->role == 'TeamDirector') {
            $data['unlock_start_date'] = $request->register_date;
            $data['team_unlock_start_date'] = $request->register_date;
        }


        $user = User::create($data);
        $user->assignRole($request->role);

        // Send new user registered notification
        try {
            \App\Services\EmailNotificationService::send('new_user_registered', [
                'user_id' => $user->id,
                'user_name' => $user->name,
                'user_email' => $user->email,
                'role' => $request->role,
            ], $user);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send new user registered notification: ' . $e->getMessage());
        }
    }
}

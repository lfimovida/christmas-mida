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
        $user_role = auth()->user()->getRoleNames()->first();
        if ($user_role != 'SuperAdmin') {
            abort(404);
        }

        return Inertia::render('Auth/Register', ['roles' => Role::all()]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request)
    {
        $roles_names  = Role::all()->map(function ($role) {
            return $role->name;
        });

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:' . User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'role' => 'required', Rule::in($roles_names),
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

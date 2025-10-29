<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;


class HomepageController extends Controller
{
    public function __invoke()
    {
        $user_role = Auth::user()->roles->first()?->name;

        if ($user_role == 'SuperAdmin') {
            $user_role = 'CEO';
        }

        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will be DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);
        return Inertia::render('Homepage/' . $user_role, [
            'userRole' => $user_role
        ]);

    }
}

<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ComissoesController extends Controller
{
    public function __invoke()
    {
        return Inertia::render('Comissoes/Consultor');
    }

    public function last()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'list'
        ];

        return Inertia::render('Comissoes/Last', $props);
    }
}

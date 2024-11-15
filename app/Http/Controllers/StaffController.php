<?php

namespace App\Http\Controllers;

use App\Models\CommissionType;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\Hash;
use Illuminate\Auth\Events\Registered;



class StaffController extends Controller
{
    private function getMembersFromRoles($roles)
    {
        $members = User::role($roles)->with('roles')->get();
        $members->each(function ($member) {
            $member->role = $member->roles->pluck('display_name')->first(); // Collect role names
        });
        return $members;
    }

    private function getAllowedSupervisors()
    {
        $team_directors = $this->getMembersFromRoles(['TeamDirector']);
        $junior_district_directors = $this->getMembersFromRoles(['JuniorDistrictDirector']);
        $coordinators = $this->getMembersFromRoles(['Coordinator']);
        $internal_members = $this->getMembersFromRoles(['CEO', 'OperationsDirector', 'NationalCoordinator']);

        $supervisors = $team_directors->merge($junior_district_directors)->merge($coordinators)->merge($internal_members);

        return $supervisors;
    }

    private function getAllowedRolesToRegister()
    {
        $roles = Role::whereIn('name', ['JuniorDistrictDirector', 'TeamDirector', 'Consultant'])->orderBy('display_name', 'asc')->get();
        return $roles;

    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $consultants = $this->getMembersFromRoles(['Consultant']);
        $team_directors = $this->getMembersFromRoles(['TeamDirector']);
        $junior_district_directors = $this->getMembersFromRoles(['JuniorDistrictDirector']);
        $coordinators = $this->getMembersFromRoles(['Coordinator']);
        $internal_members = $this->getMembersFromRoles(['CEO', 'OperationsDirector', 'NationalCoordinator', 'FinancialDirector', 'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector', 'CreditManager']);
        $inactive_members = $this->getMembersFromRoles(['Inactive']);

        return Inertia::render('Staff/Display', ['internal_members' =>  $internal_members, 'consultants' => $consultants, 'team_directors' => $team_directors, 'junior_district_directors' => $junior_district_directors, 'coordinators' => $coordinators, 'inactive_members' => $inactive_members]);
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return Inertia::render("Staff/Create", ['roles' => $this->getAllowedRolesToRegister(), 'commissionTypes' => CommissionType::all(), 'possibleSupervisors' => $this->getAllowedSupervisors()]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        dd($request->all());

        $allowed_roles_names = $this->getAllowedRolesToRegister();
        $allowed_supervisors = $this->getAllowedSupervisors();

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:' . User::class,
            'role' => 'required', Rule::in($allowed_roles_names),
            'supervisor' => 'required', Rule::in($allowed_supervisors)
        ]);


        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make('lfseguros'),
        ]);

        $user->assignRole($request->role);

        event(new Registered($user));

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            ''
        ]);

        return redirect()->intended(route('staff.create'));
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}

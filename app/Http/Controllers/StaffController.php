<?php

namespace App\Http\Controllers;

use App\Models\CommissionType;
use App\Models\Supervision;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\Hash;
use Illuminate\Auth\Events\Registered;
use Carbon\Carbon;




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

    private function getAllowedResponsiblePersons()
    {
        $supervisors = $this->getAllowedSupervisors();
        $consultants = $this->getMembersFromRoles(['Consultant']);
        return [...$supervisors, ...$consultants];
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
        return Inertia::render("Staff/Create", ['roles' => $this->getAllowedRolesToRegister(), 'commissionTypes' => CommissionType::all(), 'possibleSupervisors' => $this->getAllowedSupervisors(), 'possibleResponsiblePersons' => $this->getAllowedResponsiblePersons()]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $allowed_roles_names = $this->getAllowedRolesToRegister();
        $allowed_supervisors = $this->getAllowedSupervisors();

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:' . User::class,
            'role' => 'required',
            Rule::in($allowed_roles_names->pluck('id')->toArray()),
            'supervisor' => 'required',
            Rule::in($allowed_supervisors->pluck('id')->toArray()),
            'commission_type' => [
                Rule::requiredIf(function () use ($request) {
                    return $request->role === Role::where('name', 'Consultant')->first()->id;
                }),
                'nullable',
                'string',
                'exists:commission_types,id'
            ],
            'birth_date' => 'required|date',
            'iban' => 'required|string',
            'taxpayer_number' => 'required|string',
            'phone_number' => 'required|string'
        ]);


        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make('lfseguros'),
            'commission_type_id' => $request->commission_type,
            'supervisor_id' => $request->supervisor,
            'phone_number' => $request->phone_number,
            "taxpayer_number" => $request->taxpayer_number,
            "entry_responsible_id" => $request->responsible_person,
            "birth_date" => $request->birth_date,
            "iban" => $request->iban
        ]);

        if ($request->supervisor) {
            Supervision::create([
                'user_id' => $user->id,
                'supervisor_id' => $request->supervisor,
                'start_date' => Carbon::now(),
                'end_date' => null,
            ]);
        }

        $role_name = Role::where('id', $request->role)->first()->name;
        $user->assignRole($role_name);

        event(new Registered($user));

        return redirect()->intended(route('staff'));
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

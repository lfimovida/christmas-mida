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
use Illuminate\Support\Str;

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

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:' . User::class,
            'role' => 'required',
            Rule::in($allowed_roles_names->pluck('id')->toArray()),
            'birth_date' => 'required|date',
            'iban' => 'required|string',
            'taxpayer_number' => 'required|string',
            'phone_number' => 'required|string',
            'register_date' => 'required|date',
            'agent_code' => 'nullable|string|max:50|unique:users,agent_code',
        ]);


        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make('lfseguros2025'),
            'supervisor_id' => $request->supervisor,
            'phone_number' => $request->phone_number,
            'taxpayer_number' => $request->taxpayer_number,
            'entry_responsible_id' => $request->responsible_person,
            'birth_date' => $request->birth_date,
            'iban' => $request->iban,
            'api_token' => Str::random(60),
            'register_date' => $request->register_date,
            'agent_code' => $request->agent_code,
        ];

        $role_name = Role::where('id', $request->role)->first()->name;
        if ($role_name == 'Consultant') {
            $data['unlock_start_date'] = $request->register_date;
        } else if ($role_name == 'TeamDirector') {
            $data['unlock_start_date'] = $request->register_date;
            $data['team_unlock_start_date'] = $request->register_date;
        }


        $user = User::create($data);

        if ($request->supervisor) {
            Supervision::create([
                'user_id' => $user->id,
                'supervisor_id' => $request->supervisor,
                'start_date' => Carbon::now(),
                'end_date' => null,
            ]);
        }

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
        $user = User::findOrFail($id);
        $user->role = $user->getRoleNames()->first();
        
        return Inertia::render("Staff/Edit", [
            'user' => $user,
            'roles' => $this->getAllowedRolesToRegister(),
            'possibleSupervisors' => $this->getAllowedSupervisors(),
            'possibleResponsiblePersons' => $this->getAllowedResponsiblePersons()
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        $allowed_roles_names = $this->getAllowedRolesToRegister();

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:users,email,' . $id,
            'role' => 'required',
            Rule::in($allowed_roles_names->pluck('id')->toArray()),
            'birth_date' => 'required|date',
            'iban' => 'required|string',
            'taxpayer_number' => 'required|string',
            'phone_number' => 'required|string',
            'register_date' => 'required|date',
            'agent_code' => 'nullable|string|max:50|unique:users,agent_code,' . $id,
        ]);

        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'supervisor_id' => $request->supervisor,
            'phone_number' => $request->phone_number,
            'taxpayer_number' => $request->taxpayer_number,
            'entry_responsible_id' => $request->responsible_person,
            'birth_date' => $request->birth_date,
            'iban' => $request->iban,
            'register_date' => $request->register_date,
            'agent_code' => $request->agent_code,
        ];

        $role_name = Role::where('id', $request->role)->first()->name;
        if ($role_name == 'Consultant') {
            $data['unlock_start_date'] = $request->register_date;
        } else if ($role_name == 'TeamDirector') {
            $data['unlock_start_date'] = $request->register_date;
            $data['team_unlock_start_date'] = $request->register_date;
        }

        $user->update($data);

        // Update supervision if supervisor changed
        if ($request->supervisor) {
            $existingSupervision = Supervision::where('user_id', $user->id)
                ->whereNull('end_date')
                ->first();
            
            if ($existingSupervision) {
                $existingSupervision->update(['end_date' => Carbon::now()]);
            }
            
            Supervision::create([
                'user_id' => $user->id,
                'supervisor_id' => $request->supervisor,
                'start_date' => Carbon::now(),
                'end_date' => null,
            ]);
        }

        // Update role if changed
        if ($user->getRoleNames()->first() !== $role_name) {
            $user->syncRoles([$role_name]);
        }

        return redirect()->route('staff')->with('success', 'Utilizador atualizado com sucesso!');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}

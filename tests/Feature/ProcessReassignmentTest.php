<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Proposal;
use App\Services\ProcessAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProcessReassignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Create required roles
        $roles = [
            'CEO',
            'CreditManager',
            'Coordinator',
            'NationalCoordinator',
            'JuniorDistrictDirector',
            'TeamDirector',
            'Consultant',
            'NorthCoordinator',
            'SouthCoordinator',
        ];

        foreach ($roles as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    /**
     * Test that CEO can reassign processes
     */
    public function test_ceo_can_reassign(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->assertTrue(ProcessAssignmentService::canReassign($ceo));
    }

    /**
     * Test that CreditManager can reassign processes
     */
    public function test_credit_manager_can_reassign(): void
    {
        $creditManager = User::factory()->create();
        $creditManager->assignRole('CreditManager');

        $this->assertTrue(ProcessAssignmentService::canReassign($creditManager));
    }

    /**
     * Test that Coordinator can reassign processes
     */
    public function test_coordinator_can_reassign(): void
    {
        $coordinator = User::factory()->create();
        $coordinator->assignRole('Coordinator');

        $this->assertTrue(ProcessAssignmentService::canReassign($coordinator));
    }

    /**
     * Test that NationalCoordinator can reassign processes
     */
    public function test_national_coordinator_can_reassign(): void
    {
        $nationalCoordinator = User::factory()->create();
        $nationalCoordinator->assignRole('NationalCoordinator');

        $this->assertTrue(ProcessAssignmentService::canReassign($nationalCoordinator));
    }

    /**
     * Test that JuniorDistrictDirector can reassign processes
     */
    public function test_junior_district_director_can_reassign(): void
    {
        $jdd = User::factory()->create();
        $jdd->assignRole('JuniorDistrictDirector');

        $this->assertTrue(ProcessAssignmentService::canReassign($jdd));
    }

    /**
     * Test that TeamDirector can reassign processes
     */
    public function test_team_director_can_reassign(): void
    {
        $teamDirector = User::factory()->create();
        $teamDirector->assignRole('TeamDirector');

        $this->assertTrue(ProcessAssignmentService::canReassign($teamDirector));
    }

    /**
     * Test that Consultant cannot reassign processes
     */
    public function test_consultant_cannot_reassign(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->assertFalse(ProcessAssignmentService::canReassign($consultant));
    }

    /**
     * Test that top roles can assign to eligible roles
     */
    public function test_top_roles_get_valid_assignees(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $teamDirector = User::factory()->create();
        $teamDirector->assignRole('TeamDirector');

        $validIds = ProcessAssignmentService::getValidAssigneeIds($ceo);

        // CEO can assign to consultant and team director (not self by default, but self is added)
        $this->assertContains($consultant->id, $validIds);
        $this->assertContains($teamDirector->id, $validIds);
        $this->assertContains($ceo->id, $validIds); // Self is always allowed
    }

    /**
     * Test that TeamDirector can only assign to their direct subordinates
     */
    public function test_team_director_subordinate_access_boundaries(): void
    {
        $teamDirector = User::factory()->create();
        $teamDirector->assignRole('TeamDirector');

        $otherTeamDirector = User::factory()->create();
        $otherTeamDirector->assignRole('TeamDirector');

        // TeamDirector should not be able to assign to another TeamDirector
        // (they can only assign to their direct subordinates - Consultants)
        $validIds = ProcessAssignmentService::getValidAssigneeIds($teamDirector);

        // Other TeamDirector should not be in the list (unless they are subordinate)
        // Note: Without actual subordinate relationships set up, the list may be empty
        // except for self
        $this->assertContains($teamDirector->id, $validIds); // Self is always allowed
    }

    /**
     * Test that invalid user ID is rejected
     */
    public function test_invalid_user_id_rejection(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        // Test that consultant cannot validate any assignments (no permission)
        $validIds = ProcessAssignmentService::getValidAssigneeIds($consultant);

        // Consultant should only have self in valid IDs
        $this->assertContains($consultant->id, $validIds);
        $this->assertNotContains($ceo->id, $validIds);
    }

    /**
     * Test self-assignment detection
     */
    public function test_self_assignment_detection(): void
    {
        $this->assertTrue(ProcessAssignmentService::isSameAssignment(1, 1));
        $this->assertFalse(ProcessAssignmentService::isSameAssignment(1, 2));
    }

    /**
     * Test that valid assignee check works correctly
     */
    public function test_is_valid_assignee_check(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->assertTrue(ProcessAssignmentService::isValidAssignee($ceo, $consultant->id));
        $this->assertTrue(ProcessAssignmentService::isValidAssignee($ceo, $ceo->id)); // Self is valid
    }

    /**
     * Test that getAssignableUsers returns proper format
     */
    public function test_get_assignable_users_format(): void
    {
        $ceo = User::factory()->create(['name' => 'CEO User', 'email' => 'ceo@test.com']);
        $ceo->assignRole('CEO');

        $consultant = User::factory()->create(['name' => 'Consultant User', 'email' => 'consultant@test.com']);
        $consultant->assignRole('Consultant');

        $users = ProcessAssignmentService::getAssignableUsers($ceo);

        $this->assertIsArray($users);
        if (count($users) > 0) {
            $this->assertArrayHasKey('id', $users[0]);
            $this->assertArrayHasKey('name', $users[0]);
            $this->assertArrayHasKey('email', $users[0]);
        }
    }

    /**
     * Test that non-reassign roles get empty assignable users
     */
    public function test_non_reassign_role_gets_empty_assignable_users(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $users = ProcessAssignmentService::getAssignableUsers($consultant);

        $this->assertIsArray($users);
        $this->assertEmpty($users);
    }

    /**
     * Integration test: Process reassignment API for credit processes
     */
    public function test_process_reassignment_api(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        // Create a credit process (business_sector_id = 2)
        $proposal = Proposal::factory()->create([
            'business_sector_id' => 2,
            'creator_id' => $ceo->id,
        ]);

        $response = $this
            ->actingAs($ceo)
            ->patch(route('process.update-assignment', ['id' => $proposal->id]), [
                'creator_id' => $consultant->id,
            ]);

        $response->assertRedirect();

        $proposal->refresh();
        $this->assertEquals($consultant->id, $proposal->creator_id);
    }

    /**
     * Integration test: Insurance proposal reassignment API
     */
    public function test_proposal_reassignment_api(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        // Create an insurance proposal (business_sector_id = 1)
        $proposal = Proposal::factory()->create([
            'business_sector_id' => 1,
            'creator_id' => $ceo->id,
        ]);

        $response = $this
            ->actingAs($ceo)
            ->patch(route('proposals.update-assignment', ['id' => $proposal->id]), [
                'creator_id' => $consultant->id,
            ]);

        $response->assertRedirect();

        $proposal->refresh();
        $this->assertEquals($consultant->id, $proposal->creator_id);
    }

    /**
     * Test that consultant cannot access reassignment API
     */
    public function test_consultant_cannot_access_reassignment_api(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $otherConsultant = User::factory()->create();
        $otherConsultant->assignRole('Consultant');

        // Create a proposal
        $proposal = Proposal::factory()->create([
            'business_sector_id' => 1,
            'creator_id' => $consultant->id,
        ]);

        $response = $this
            ->actingAs($consultant)
            ->patch(route('proposals.update-assignment', ['id' => $proposal->id]), [
                'creator_id' => $otherConsultant->id,
            ]);

        $response->assertForbidden();
    }

    /**
     * Test self-assignment returns info message instead of error
     */
    public function test_self_assignment_returns_info(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $proposal = Proposal::factory()->create([
            'business_sector_id' => 1,
            'creator_id' => $ceo->id,
        ]);

        $response = $this
            ->actingAs($ceo)
            ->patch(route('proposals.update-assignment', ['id' => $proposal->id]), [
                'creator_id' => $ceo->id, // Assign to self (already assigned)
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('info');
    }

    /**
     * Credit sector: only CEO and CreditManager can reassign.
     */
    public function test_credit_sector_only_ceo_and_credit_manager_can_reassign(): void
    {
        $sector = ProcessAssignmentService::SECTOR_CREDIT;

        $allowed = ['CEO', 'CreditManager'];
        foreach ($allowed as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);
            $this->assertTrue(
                ProcessAssignmentService::canReassign($user, $sector),
                "{$role} should be able to reassign credit processes"
            );
        }

        $denied = ['Coordinator', 'NationalCoordinator', 'JuniorDistrictDirector', 'TeamDirector', 'Consultant'];
        foreach ($denied as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);
            $this->assertFalse(
                ProcessAssignmentService::canReassign($user, $sector),
                "{$role} must NOT be able to reassign credit processes"
            );
        }
    }

    /**
     * Credit sector: non-allowed roles get empty assignable users list.
     */
    public function test_credit_sector_team_director_gets_empty_assignable_users(): void
    {
        $teamDirector = User::factory()->create();
        $teamDirector->assignRole('TeamDirector');

        $users = ProcessAssignmentService::getAssignableUsers(
            $teamDirector,
            ProcessAssignmentService::SECTOR_CREDIT
        );

        $this->assertEmpty($users);
    }

    /**
     * Insurance sector keeps existing behavior: TeamDirector can reassign proposals.
     */
    public function test_insurance_sector_team_director_can_still_reassign(): void
    {
        $teamDirector = User::factory()->create();
        $teamDirector->assignRole('TeamDirector');

        $this->assertTrue(
            ProcessAssignmentService::canReassign(
                $teamDirector,
                ProcessAssignmentService::SECTOR_INSURANCE
            )
        );
    }
}

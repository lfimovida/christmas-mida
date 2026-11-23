<?php

namespace App\Http\Controllers;

use App\Models\Bank;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\HomeLifeInsuranceType;
use App\Models\InsuranceCoverage;
use App\Models\InsurancePlan;
use App\Models\InsuranceRisk;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\ProcessAssignmentService;
use App\Services\Reminders\ClientContactVisibility;
use App\Support\ClientIdentityScrubber;
use App\Support\CommissionMonthLock;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Services\MockModeService;


class ProposalsController extends Controller
{
    /**
     * The ids a dashboard team counter was built from, or null when the
     * parameter is absent.
     *
     * The Equipa tab counts the viewer's direct subordinates, while this page's
     * role scope is the whole structure below them — so "Todos" used to promise
     * 6 and deliver 22. Sending the ids keeps the two in step. Every caller
     * applies it as a narrowing on top of the role scope (and the team branches
     * intersect it with the team), so it can never widen visibility.
     *
     * An empty list is a real answer, not a missing one: a director with no
     * subordinates should see an empty list, not everybody's.
     */
    private function requestedUserIds(Request $request): ?array
    {
        return self::idList($request->input('user_ids'))
            ?? $this->networkScopeIds($request);
    }

    /**
     * `scope=network&network_role=Consultant` — "every consultant in the
     * company", resolved here instead of enumerated in the URL.
     *
     * LF-1374: the Coordenador Nacional's C's tab counts every consultant, and
     * its "Mais >>" used to spell all of their ids into the query string twice
     * (user_ids + team_roots). On a staging with a handful of people that was
     * already 4 478 characters — 55% of nginx's default 8 KB request line —
     * and it simply breaks somewhere above ~700 consultants.
     *
     * A marker is not a permission: it is honoured only for the roles whose
     * dashboard actually reports on the whole network (asked of
     * DashboardController, the one place that decides), and only for the three
     * roles those tabs are about. For anyone else it resolves to null, which
     * means "no narrowing" — the caller's own role scope then applies, exactly
     * as if the parameter had not been there. It can never widen what a role
     * may see.
     */
    private function networkScopeIds(Request $request): ?array
    {
        if ($request->input('scope') !== 'network') {
            return null;
        }

        // Not (string) on the raw input: `?network_role[]=x` arrives as an
        // array and the cast raises "Array to string conversion", turning a
        // hand-typed URL into a 500 for any logged-in user — our bug in
        // GlitchTip, not theirs. Anything that is not a plain string is simply
        // not one of the three roles.
        $role = $request->input('network_role');

        if (!is_string($role) || !in_array($role, \App\Http\Controllers\DashboardController::NETWORK_MARKER_ROLES, true)) {
            return null;
        }

        if (!\App\Http\Controllers\DashboardController::readsWholeNetwork(Auth::user())) {
            return null;
        }

        return \App\Models\User::role($role)->orderBy('name')->pluck('id')->all();
    }

    /**
     * The coordinator roles: they follow the whole network's production but
     * never see who the client is.
     *
     * This was three copies of the same literal (the insurance proposal detail,
     * the CC documents, the "Documento Importante" list). LF-1374 adds two more
     * callers — the policy detail and the consolidated list, both of which the
     * Coordenador Nacional can now open for the WHOLE company — so the rule
     * lives in one place and cannot be half-applied.
     */
    private static function anonymisesClientData(?string $role): bool
    {
        // A mesma lista que decide o contacto do cliente (LF-100324): uma só.
        return in_array($role, ClientContactVisibility::NEVER_ROLES, true);
    }

    /**
     * LF-100916 — a User in these pages' props carries only what the screens
     * show. User::$hidden keeps IBAN, NIF, birth date, phone and address on
     * purpose (the staff card needs them), so a whole User model in a payload
     * hands them to every viewer of the page (LF-100216, LF-100320).
     *
     * @param  list<string>  $extra  further columns the screen reads
     */
    private static function userForProps(?\App\Models\User $user, array $extra = []): ?array
    {
        if ($user === null) {
            return null;
        }
        $out = ['id' => $user->id, 'name' => $user->name];
        foreach ($extra as $column) {
            $out[$column] = $user->{$column};
        }

        return $out;
    }

    private static function supervisorForProps(?\App\Models\User $supervisor): ?array
    {
        if ($supervisor === null) {
            return null;
        }

        return self::userForProps($supervisor) + [
            'role' => Role::where('name', $supervisor->getRoleNames()->first())->first()?->display_name,
        ];
    }

    /** The status history with each author reduced to name + role labels. */
    private static function historyForProps(iterable $histories): array
    {
        return collect($histories)->map(fn ($history) => array_merge($history->toArray(), [
            'user' => $history->user === null ? null : self::userForProps($history->user) + [
                'roles' => $history->user->roles->map(fn ($role) => ['name' => $role->name, 'display_name' => $role->display_name])->values()->all(),
            ],
        ]))->values()->all();
    }

    /**
     * The strip itself lives in App\Support\ClientIdentityScrubber (LF-100324:
     * the at-risk list needs the same one). Kept under this name so every call
     * site and comment in this controller still reads the same.
     */
    private static function withoutClientIdentity(array $row): array
    {
        return ClientIdentityScrubber::withoutClientIdentity($row);
    }

    /** What a coordinator sees where a client's name would be. */
    private const ANONYMOUS_CLIENT = ClientIdentityScrubber::ANONYMOUS_CLIENT;

    /** Comma-separated ids from a query string, or null when absent. */
    private static function idList($raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $ids = array_filter(
            array_map('intval', explode(',', (string) $raw)),
            fn ($id) => $id > 0
        );

        return array_values(array_unique($ids));
    }

    public function reviewProposals(Request $request): Response
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // LF-100272 — quem entra aqui é decidido num só sítio, o mesmo que
        // decide se a página inicial desenha o cartão «Rever Propostas»
        // (inclui o muro dos utilizadores só-crédito, can_access_insurance).
        // Os ramos abaixo continuam a escolher O QUE cada papel vê; o `else`
        // com abort(404) fica como rede, e ReviewProposalsAccess::ROLES tem de
        // ter exatamente os papéis que têm ramo.
        if (! \App\Support\ReviewProposalsAccess::allows($user)) {
            abort(404);
        }

        // Free-text search from the search bar. When present it searches across
        // ALL months (the date range is ignored on purpose) and also matches the
        // client/policyholder name — not just the proposal/policy number.
        $search = trim((string) $request->input('search', ''));
        $hasSearch = $search !== '';

        $businessSector = null;
        $statuses = [];
        $proposals = collect();
        $policies = collect();
        $users = collect();

        // Whether this viewer gets the client anonymised. Decided up here
        // because it governs the QUERY as well as the payload — see the search
        // blocks below.
        $anonymise = self::anonymisesClientData($user_role);

        // Determine business sector and access level
        // Note: Fundings are now handled in Process Management / Gestao de Credito
        // This page only handles insurances
        // LF-1374 — the Coordenador Nacional reads the whole network here, the
        // same as the Coordinator: the C's / DE's / DDJ's tabs of the national
        // dashboard count every consultant in the company and their "Mais >>"
        // opens this list with those ids — it used to abort(404) for the role.
        if (in_array($user_role, ['CEO', 'Coordinator', 'NationalCoordinator', 'FinancialDirector'])) {
            // CEO, Coordinator and FinancialDirector can see everyone
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();
            // Get distinct users for proposals (creators) and policies (owners)
            $creatorIds = Proposal::where('business_sector_id', $businessSector->id)
                ->whereNotNull('creator_id')
                ->distinct()
                ->pluck('creator_id')
                ->toArray();
            $users = \App\Models\User::whereIn('id', $creatorIds)->get(['id', 'name'])->sortBy('name')->values();
            $policyOwnerIds = Policy::whereNotNull('user_id')
                ->distinct()
                ->pluck('user_id')
                ->toArray();
            $policyUsers = \App\Models\User::whereIn('id', $policyOwnerIds)->get(['id', 'name'])->sortBy('name')->values();

            // LF-100341 — o Coordenador vê a produção da rede toda menos a
            // pessoal do CEO (ProductionScope): o CEO também sai dos filtros.
            if (\App\Support\ProductionScope::appliesTo($user)) {
                $excludedOwners = \App\Support\ProductionScope::excludedOwnerIds();
                $users = $users->reject(fn ($u) => in_array((int) $u->id, $excludedOwners, true))->values();
                $policyUsers = $policyUsers->reject(fn ($u) => in_array((int) $u->id, $excludedOwners, true))->values();
            }

        } else if ($user_role == 'AdministrativeCoordinator') {
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();
            $users = \App\Models\User::role('Consultant')->get(['id', 'name']);

        } else if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager'])) {
            // DE and DDJ see their own + team's proposals
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();
            // Get team members for dropdown - include themselves
            $teamMembers = $user->getTeamViewScope();
            $teamMemberIds = $teamMembers->pluck('id')->toArray();
            $teamMemberIds[] = $user->id; // Include themselves
            $users = \App\Models\User::whereIn('id', $teamMemberIds)->get(['id', 'name']);

        } else if ($user_role == 'Consultant') {
            // Consultants only see their own proposals/policies
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();

        } else if ($user_role == 'Trainee') {
            // Trainee users are always in mock mode - can see their mock proposals
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();

            // For Trainee users, skip database queries - they only see mock data
            $proposals = collect();
            $policies = collect();
            // Default to current calendar month (1st day to last day)
            $startDate = $request->start_date ?? now()->startOfMonth()->format('Y-m-d');
            $endDate = $request->end_date ?? now()->endOfMonth()->format('Y-m-d');
            $users = collect(); // Trainee users don't need user dropdown

        } else {
            abort(404);
        }

        // LF-100272 — definida antes do `if`: o ramo Trainee salta o bloco onde
        // era atribuída e o payload (selectedUserIds, teamFilter) lê-a no fim.
        // Sem isto o Formando via o cartão «Rever Propostas» e levava um 500.
        $effectiveUserIds = null;

        // Build proposals query (skip for Trainee users - they only see mock data)
        if ($user_role != 'Trainee') {
            $proposalsQuery = Proposal::query()
                ->with([
                    'status',
                    // LF-100916 — the list shows the creator's name only.
                    'creator:id,name',
                    'businessSector',
                    'insuranceProposal:id,proposal_id',
                    // LF-1374 — deliberately narrow: `name` is the only client
                    // column here, and it is the only one withoutClientIdentity()
                    // has to remove for a coordinator. That method is a
                    // DENYLIST — read its docblock before adding a column to
                    // this line, or the new field reaches a coordinator's
                    // browser unstripped.
                    'insuranceProposal.policyHolder:id,insurance_proposal_id,name',
                ])
                ->byBusinessSectorSlug($businessSector->slug);

            // LF-100341 — para um coordenador, a rede sem as propostas pessoais
            // do CEO (as que ele criou). Para os outros papéis não muda nada.
            \App\Support\ProductionScope::forViewer($user, $proposalsQuery, 'proposals.creator_id');

            // The Equipa tab reports on the viewer's DIRECT subordinates, while
            // this page's own scope is the whole structure below them. On "Todos"
            // the counter therefore promised 6 and the list opened with 22. The
            // dashboard now sends the exact ids it counted; narrowing only, so it
            // can never widen what a role is allowed to see.
            $requestedUserIds = $this->requestedUserIds($request);

            // What the query ENDED UP filtering on, which is not always what
            // the link asked for: the team branches below intersect the
            // parameter with getTeamViewScope() (LF-100264: for a TeamDirector
            // the whole structure, as on the Equipa tab; before it was direct
            // reports only). The page announces its narrowing from this,
            // never from $requestedUserIds — otherwise the chip describes a set
            // the list does not contain (LF-1391).
            $effectiveUserIds = $requestedUserIds;

            // Apply user filter
            if (in_array($user_role, ['CEO', 'Coordinator', 'NationalCoordinator', 'FinancialDirector'])) {
                // CEO, Coordinator and FinancialDirector can filter by everyone
                if ($request->has('user_id') && $request->user_id) {
                    $proposalsQuery->where('creator_id', $request->user_id);
                } elseif ($requestedUserIds !== null) {
                    $proposalsQuery->where(function ($q) use ($requestedUserIds) {
                        $q->whereIn('creator_id', $requestedUserIds)
                          ->orWhereIn('assigned_id', $requestedUserIds);
                    });
                }
            } else if ($user_role == 'AdministrativeCoordinator') {
                if ($request->has('user_id') && $request->user_id) {
                    $proposalsQuery->where('creator_id', $request->user_id);
                } elseif ($requestedUserIds !== null) {
                    $proposalsQuery->where(function ($q) use ($requestedUserIds) {
                        $q->whereIn('creator_id', $requestedUserIds)
                          ->orWhereIn('assigned_id', $requestedUserIds);
                    });
                }
            } else if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager'])) {
                // DE and DDJ see their own + team's proposals
                $teamMembers = $user->getTeamViewScope();
                $teamMemberIds = $teamMembers->pluck('id')->toArray();
                $teamMemberIds[] = $user->id; // Include themselves

                if ($request->has('user_id') && $request->user_id) {
                    // Verify the selected user is in their team
                    if (in_array($request->user_id, $teamMemberIds)) {
                        $proposalsQuery->where(function ($q) use ($request) {
                            $q->where('creator_id', $request->user_id)
                              ->orWhere('assigned_id', $request->user_id);
                        });
                    } else {
                        // If invalid user selected, show all team members' proposals
                        $proposalsQuery->where(function ($q) use ($teamMemberIds) {
                            $q->whereIn('creator_id', $teamMemberIds)
                              ->orWhereIn('assigned_id', $teamMemberIds);
                        });
                    }
                } elseif ($requestedUserIds !== null) {
                    // Intersected with the team, so the parameter can only ever
                    // narrow. An id from outside simply drops out.
                    $scoped = array_values(array_intersect($requestedUserIds, $teamMemberIds));
                    $effectiveUserIds = $scoped;
                    $proposalsQuery->where(function ($q) use ($scoped) {
                        $q->whereIn('creator_id', $scoped)
                          ->orWhereIn('assigned_id', $scoped);
                    });
                } else {
                    // Show all team members' proposals by default
                    $proposalsQuery->where(function ($q) use ($teamMemberIds) {
                        $q->whereIn('creator_id', $teamMemberIds)
                          ->orWhereIn('assigned_id', $teamMemberIds);
                    });
                }
            } else if ($user_role == 'Consultant') {
                // LF-100290 — the query ignores user_ids here, so the chip must
                // too: left as requested, TeamFilterLabel named whoever the URL
                // asked for. A consultant only ever resolves themselves.
                if ($requestedUserIds !== null) {
                    $effectiveUserIds = array_values(array_intersect($requestedUserIds, [(int) $user->id]));
                }

                // Consultants see proposals they created or are assigned to
                $proposalsQuery->where(function ($q) use ($user) {
                    $q->where('creator_id', $user->id)
                      ->orWhere('assigned_id', $user->id);
                });
            }

            // Filter by status. "pending" is a group, not an id: the dashboard's
            // "Pendentes" counter spans six statuses and had no single id to
            // link with, so it sent none at all and this list opened on every
            // status — approved and refused included. The sentinel keeps the
            // filter expressible, and the dropdown shows it as its selection.
            if ($request->has('status_id') && $request->status_id) {
                if ($request->status_id === ProposalStatus::PENDING_FILTER_VALUE) {
                    $proposalsQuery->whereIn('proposal_status_id', ProposalStatus::insurancePendingIds());
                } else {
                    $proposalsQuery->where('proposal_status_id', $request->status_id);
                }
            }

            // Filter by date range - default to current calendar month (1st day to last day)
            $startDate = $request->start_date ?? now()->startOfMonth()->format('Y-m-d');
            $endDate = $request->end_date ?? now()->endOfMonth()->format('Y-m-d');
            $isDefaultDateRange = !$request->has('start_date') && !$request->has('end_date');

            // Whether the range on screen IS the current month, however it got
            // there. Deliberately NOT the same question as the flag above, which
            // also decides whether older still-pending proposals are pulled in:
            // a dashboard counter links here with the month spelled out, and its
            // list must stay strictly the month it counted. This one only drives
            // the "Repor mês atual" affordance, which offered on a list already
            // showing the current month reads as if something were narrowed.
            $isCurrentMonthRange = $startDate === now()->startOfMonth()->format('Y-m-d')
                && $endDate === now()->endOfMonth()->format('Y-m-d');

            if ($hasSearch) {
                $proposalsQuery->where(function ($q) use ($search, $anonymise) {
                    $q->where('id', 'like', "%{$search}%")
                      ->orWhereHas('creator', fn ($cq) => $cq->where('name', 'like', "%{$search}%"))
                      ->orWhereHas('status', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));

                    // LF-1374 — NOT by the client's name for a coordinator.
                    //
                    // Every row they see reads "Cliente (Anónimo)", so a filter
                    // on the real name turns the search box into an oracle:
                    // type a name, and the result count says whether that
                    // person is a client of the company and which row is
                    // theirs — letter by letter, without the name ever being
                    // displayed. The anonymisation would look intact while the
                    // query gave away exactly what it exists to hide. Same
                    // mistake as the payload: guarding the output, not the
                    // question. Number, consultant and status stay: those are
                    // staff and metadata, and they are what a coordinator has
                    // any business searching.
                    if (! $anonymise) {
                        $q->orWhereHas('insuranceProposal.policyHolder', fn ($pq) => $pq->where('name', 'like', "%{$search}%"));
                    }
                });
            } else if ($isDefaultDateRange) {
                // Default: current month proposals + open/pending proposals from previous months
                $proposalsQuery->where(function ($q) use ($startDate, $endDate) {
                    $q->where(function ($dateQ) use ($startDate, $endDate) {
                        $dateQ->whereDate('created_at', '>=', $startDate)
                              ->whereDate('created_at', '<=', $endDate);
                    })->orWhere(function ($oldQ) use ($startDate) {
                        $oldQ->whereDate('created_at', '<', $startDate)
                             ->whereHas('status', function ($statusQ) {
                                 $statusQ->where('slug', 'like', 'insurance-pending%');
                             });
                    });
                });
            } else {
                $proposalsQuery->whereDate('created_at', '>=', $startDate);
                $proposalsQuery->whereDate('created_at', '<=', $endDate);
            }

            $proposals = $proposalsQuery->orderBy('created_at', 'desc')->get();

            // Get proposal IDs to fetch related policies
            $proposalIds = $proposals->pluck('id')->toArray();

            // Build policies query (consolidated view)
            $policiesQuery = Policy::query()
                ->with([
                    'policyStatus',
                    // LF-100916 — the list shows the owner's name only.
                    'user:id,name',
                    'proposal',
                    'insuranceType',
                    'proposal.insuranceProposal:id,proposal_id',
                    // Same warning as the proposals query above: narrow on
                    // purpose, and withoutClientIdentity() is a denylist.
                    'proposal.insuranceProposal.policyHolder:id,insurance_proposal_id,name',
                ])
                ->whereHas('insuranceType', function($q) use ($businessSector) {
                    // Only insurance policies (not funding policies)
                    $q->where('business_sector_id', $businessSector->id);
                });

            // LF-100341 — as apólices do CEO ficam fora da carteira do coordenador.
            \App\Support\ProductionScope::forViewer($user, $policiesQuery, 'policies.user_id');

            // Apply user filter for policies. See the note on $requestedUserIds
            // above: same narrowing, so a team counter and this list agree.
            if (in_array($user_role, ['CEO', 'Coordinator', 'NationalCoordinator', 'FinancialDirector'])) {
                // CEO, Coordinator and FinancialDirector can filter by everyone
                if ($request->has('user_id') && $request->user_id) {
                    $policiesQuery->where('user_id', $request->user_id);
                } elseif ($requestedUserIds !== null) {
                    $policiesQuery->whereIn('user_id', $requestedUserIds);
                }
            } else if ($user_role == 'AdministrativeCoordinator') {
                if ($request->has('user_id') && $request->user_id) {
                    $policiesQuery->where('user_id', $request->user_id);
                } elseif ($requestedUserIds !== null) {
                    $policiesQuery->whereIn('user_id', $requestedUserIds);
                }
            } else if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager'])) {
                // DE and DDJ see their own + team's policies
                $teamMembers = $user->getTeamViewScope();
                $teamMemberIds = $teamMembers->pluck('id')->toArray();
                $teamMemberIds[] = $user->id; // Include themselves

                if ($request->has('user_id') && $request->user_id) {
                    // Verify the selected user is in their team
                    if (in_array($request->user_id, $teamMemberIds)) {
                        $policiesQuery->where(function ($q) use ($request) {
                            $q->where('user_id', $request->user_id)
                              ->orWhereHas('proposal', function ($pq) use ($request) {
                                  $pq->where('assigned_id', $request->user_id);
                              });
                        });
                    } else {
                        // If invalid user selected, show all team members' policies
                        $policiesQuery->where(function ($q) use ($teamMemberIds) {
                            $q->whereIn('user_id', $teamMemberIds)
                              ->orWhereHas('proposal', function ($pq) use ($teamMemberIds) {
                                  $pq->whereIn('assigned_id', $teamMemberIds);
                              });
                        });
                    }
                } elseif ($requestedUserIds !== null) {
                    // Intersected with the team, so the parameter can only ever
                    // narrow. An id from outside simply drops out.
                    $scoped = array_values(array_intersect($requestedUserIds, $teamMemberIds));
                    $effectiveUserIds = $scoped;
                    $policiesQuery->whereIn('user_id', $scoped);
                } else {
                    // Show all team members' policies by default
                    $policiesQuery->where(function ($q) use ($teamMemberIds) {
                        $q->whereIn('user_id', $teamMemberIds)
                          ->orWhereHas('proposal', function ($pq) use ($teamMemberIds) {
                              $pq->whereIn('assigned_id', $teamMemberIds);
                          });
                    });
                }
            } else if ($user_role == 'Consultant') {
                // Consultants see policies they own or where the proposal is assigned to them
                $policiesQuery->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereHas('proposal', function ($pq) use ($user) {
                          $pq->where('assigned_id', $user->id);
                      });
                });
            }

            // Filter policies by status.
            //
            // Cancellation is decided by cancel_date, not by policy_status_id.
            // Only the manual cancellation screen writes that status; the monthly
            // Real Vida import writes cancel_date alone, so most cancelled
            // policies still read "ativa". cancel_date is what the commission
            // engine and the dashboard counters use, so the list follows it too —
            // otherwise "Canceladas: 18" opened a list of 5.
            // Which date the period applies to. A policy carries two: when it
            // started and when it was cancelled. "Canceladas: 3" on the dashboard
            // means three were CANCELLED this month, so a list measuring the same
            // number has to read the same column — those three started in January
            // and October, and filtering by start_date returned none of them.
            $policyDateColumn = 'start_date';

            if ($request->has('policy_status_id') && $request->policy_status_id) {
                $requestedStatus = PolicyStatus::find($request->policy_status_id);

                if ($requestedStatus?->slug === 'cancelled') {
                    $policiesQuery->whereNotNull('cancel_date');
                    $policyDateColumn = 'cancel_date';
                } elseif ($requestedStatus?->slug === 'active') {
                    $policiesQuery->where('policy_status_id', $requestedStatus->id)
                        ->whereNull('cancel_date');
                } else {
                    $policiesQuery->where('policy_status_id', $request->policy_status_id);
                }
            }

            if ($hasSearch) {
                // Search bar: match across all months by policy number, consultant,
                // status or client/policyholder name. No date filter, no hidden count.
                $policiesQuery->where(function ($q) use ($search, $anonymise, $user) {
                    $q->where('number', 'like', "%{$search}%")
                      ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%"))
                      ->orWhereHas('policyStatus', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));

                    // See the proposals search above: for a coordinator the
                    // client's name is not a filter, or the box becomes an
                    // oracle for the very names the rows hide.
                    if (! $anonymise) {
                        $q->orWhereHas('proposal.insuranceProposal.policyHolder', fn ($pq) => $pq->where('name', 'like', "%{$search}%"));
                    } else {
                        // LF-100353 — except in their own book: those rows
                        // carry the name, so it may also find them.
                        $q->orWhere(fn ($own) => $own
                            ->where('user_id', $user->id)
                            ->whereHas('proposal.insuranceProposal.policyHolder', fn ($pq) => $pq->where('name', 'like', "%{$search}%")));
                    }
                });

                $policies = $policiesQuery->orderBy('start_date', 'desc')->get();
                $hiddenPoliciesCount = 0;
            } else {
                // Clone before date filters to count hidden policies
                $policiesWithoutDateQuery = clone $policiesQuery;

                // Apply date range filter, on whichever column the period means.
                $policiesQuery->whereDate($policyDateColumn, '>=', $startDate);
                $policiesQuery->whereDate($policyDateColumn, '<=', $endDate);

                // Sorted by the same column, otherwise the list is ordered by one
                // date and filtered by another.
                $policies = $policiesQuery->orderBy($policyDateColumn, 'desc')->get();

                // Detect policies hidden by the date filter
                $totalPoliciesWithoutDate = $policiesWithoutDateQuery->count();
                $hiddenPoliciesCount = max(0, $totalPoliciesWithoutDate - $policies->count());
            }

            // Flatten the client/policyholder name (via the linked proposal) so the
            // frontend can show and search it without digging through nested relations.
            $policies->each(function ($policy) {
                $policy->client_name = $policy->proposal?->insuranceProposal?->policyHolder?->name;
            });

            // Get proposal IDs that have policies - these proposals should not be shown
            $proposalIdsWithPolicies = $policies->pluck('proposal_id')->filter()->toArray();

            // Filter out proposals that already have a policy - only show the policy, not the proposal
            $filteredProposals = $proposals->reject(function ($proposal) use ($proposalIdsWithPolicies) {
                return in_array($proposal->id, $proposalIdsWithPolicies);
            })->values();

            // LF-1415 — com pesquisa, as apólices também são procuradas em todos
            // os meses e por consultor/cliente, por isso a regra acima retira
            // TODAS as propostas da pesquisa que já são apólice. A regra fica (uma
            // proposta convertida vive no separador Apólices), mas a página diz
            // quantas foram para lá: sem isto, pesquisar um consultor cujas
            // propostas já são todas apólices dava zero linhas sem explicação.
            // Conta só propostas que a pesquisa encontrou, pelas cláusulas que
            // este papel pode usar — não abre nenhum oráculo novo (LF-1374).
            $searchProposalsInPoliciesCount = $hasSearch
                ? $proposals->count() - $filteredProposals->count()
                : 0;

            // Build old pending proposal groups for the alert banner — only on the
            // default date range and never while a search is active (search spans
            // all months, so the "previous months" grouping would be misleading).
            $oldPendingProposalsGroups = [];
            if ($isDefaultDateRange && !$hasSearch) {
                $monthNames = [
                    1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
                    5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
                    9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
                ];
                $startDateCarbon = \Carbon\Carbon::parse($startDate);
                $oldPendingProposalsGroups = $filteredProposals
                    ->filter(fn ($p) => $p->created_at->lt($startDateCarbon))
                    ->groupBy(fn ($p) => $p->created_at->format('Y-m'))
                    ->map(function ($group, $ym) use ($monthNames) {
                        [$year, $month] = explode('-', $ym);
                        return [
                            'month' => $monthNames[(int) $month],
                            'year'  => (int) $year,
                            'count' => $group->count(),
                        ];
                    })
                    ->sortKeys()
                    ->values()
                    ->toArray();
            }

            // Flatten the client/policyholder name so the frontend can show and
            // search it without digging through nested relations.
            $filteredProposals->each(function ($proposal) {
                $proposal->client_name = $proposal->insuranceProposal?->policyHolder?->name;
            });

            $proposals = $filteredProposals->toArray();
        }

        // Add mock proposals for Trainee users in mock mode
        $mockProposals = [];
        $mockPolicies = [];
        if (MockModeService::isMockModeEnabled() && $user_role == 'Trainee') {
            $allMockProposals = MockModeService::getMockProposals();
            $allMockPolicies = MockModeService::getMockPolicies();

            // Proposal IDs that already have a mock policy (same behaviour as real: show only the policy, not the proposal)
            $mockProposalIdsWithPolicies = array_values(array_unique(array_filter(array_column($allMockPolicies, 'proposal_id'))));

            // Filter mock proposals by date range and convert to array format; exclude proposals that already have a policy
            foreach ($allMockProposals as $mockProposal) {
                if (in_array($mockProposal['id'] ?? null, $mockProposalIdsWithPolicies, true)) {
                    continue;
                }
                $createdAt = isset($mockProposal['created_at']) ? \Carbon\Carbon::parse($mockProposal['created_at']) : now();
                if ($createdAt->format('Y-m-d') >= $startDate && $createdAt->format('Y-m-d') <= $endDate) {
                    // Convert to format similar to real proposals
                    $mockProposals[] = [
                        'id' => $mockProposal['id'],
                        'business_sector_id' => $mockProposal['business_sector_id'] ?? 1,
                        'proposal_status_id' => $mockProposal['proposal_status_id'] ?? 1,
                        'creator_id' => $mockProposal['creator_id'] ?? $user->id,
                        'created_at' => $mockProposal['created_at'] ?? now()->toDateTimeString(),
                        'is_mock' => true,
                        'status' => ['name' => 'Pendente de Validação'],
                        'creator' => ['name' => $user->name, 'id' => $user->id],
                        'business_sector' => ['name' => 'Seguros'],
                    ];
                }
            }

            // Filter mock policies by date range
            foreach ($allMockPolicies as $mockPolicy) {
                $startDatePolicy = isset($mockPolicy['start_date']) ? \Carbon\Carbon::parse($mockPolicy['start_date']) : now();
                if ($startDatePolicy->format('Y-m-d') >= $startDate && $startDatePolicy->format('Y-m-d') <= $endDate) {
                    $mockPolicies[] = [
                        'id' => $mockPolicy['id'],
                        'number' => $mockPolicy['number'] ?? 'MOCK/001',
                        'start_date' => $mockPolicy['start_date'] ?? now()->toDateString(),
                        'base_api' => $mockPolicy['base_api'] ?? 0,
                        'complementary_api' => $mockPolicy['complementary_api'] ?? 0,
                        'proposal_id' => $mockPolicy['proposal_id'] ?? null,
                        'user_id' => $mockPolicy['user_id'] ?? $user->id,
                        'is_mock' => true,
                        'policy_status' => ['name' => 'Ativo'],
                        'user' => ['name' => $user->name, 'id' => $user->id],
                        'insurance_type' => ['name' => 'Seguro'],
                    ];
                }
            }
        }

        // Merge mock proposals and policies with real ones
        $proposalsArray = is_array($proposals) ? $proposals : $proposals->toArray();
        $allProposals = array_merge($proposalsArray, $mockProposals);
        $policiesArray = is_array($policies) ? $policies : $policies->toArray();
        $allPolicies = array_merge($policiesArray, $mockPolicies);

        // LF-1374 ($anonymise is decided at the top: it governs the search
        // query too) — a coordinator reads this list for the whole network, so
        // the rows must carry no client identity at all. Done on the payload,
        // not in the JSX: `policies[]` ships whole Policy models ($guarded = [],
        // no $hidden), which means holder_name and taxpayer_number were in the
        // props of every row.
        if ($anonymise) {
            // The label the list shows in place of a name is written back AFTER
            // the strip, from a constant — never from the value that was just
            // removed. `client_name` is a flattened copy of the holder's name
            // that the rows carry for the search box; it survived the first
            // version of this fix because that one listed field names.
            $anonymiseRow = function (array $row) {
                // Whether there was a client here AT ALL, asked before the
                // strip. Afterwards the two cases look identical — a hidden
                // name and no name are both null — and a policy imported
                // without a proposal has no policyholder behind it, so
                // labelling it "Cliente (Anónimo)" told the coordinator
                // something was being withheld when there was nothing there.
                $hadClient = ($row['client_name'] ?? null) !== null;

                $row = self::withoutClientIdentity($row);

                // Label a field that the strip ALREADY emptied — never an
                // overwrite. Written the other way round, this line hid the
                // strip: `client_name` could have stayed in the row with the
                // real name in it and the label would have covered for it, so
                // the entry in CLIENT_IDENTITY_KEYS was dead weight that no
                // test could reach. Now the two guards are independent: remove
                // the key and the real name survives the relabel, which the
                // payload sweep sees immediately.
                if ($hadClient && $row['client_name'] === null) {
                    $row['client_name'] = self::ANONYMOUS_CLIENT;
                }

                return $row;
            };

            $allProposals = array_map($anonymiseRow, $allProposals);
            // LF-100353 — a coordinator's OWN policies (policies.user_id, the
            // same owner the at-risk list and its bell decide by) keep the
            // client: André, 20/10 — a coordinator may have a book and sees
            // their own clients. Proposal rows are not touched: who "owns" a
            // proposal (creator or assignee) is not decided yet.
            $allPolicies = array_map(
                fn (array $row) => ClientContactVisibility::ownsClient($user, $row['user_id'] ?? null) ? $row : $anonymiseRow($row),
                $allPolicies,
            );
        }

        return Inertia::render('Proposal/ReviewProposals', [
            'proposals' => $allProposals,
            'policies' => $allPolicies,
            'businessSector' => $businessSector,
            'statuses' => $statuses,
            'users' => $users,
            'policyUsers' => $policyUsers ?? $users,
            'policyStatuses' => PolicyStatus::all(),
            'selectedStatusId' => $request->status_id,
            'selectedUserId' => $request->user_id,
            // Sent back parsed, not raw, so what the page announces is what the
            // query actually matched — a hand-typed URL cannot make the two differ.
            'selectedUserIds' => $effectiveUserIds ? implode(',', $effectiveUserIds) : null,
            // Named by what those people are ("3 diretores de equipa"), because the
            // consultant dropdown shows this as its own selection: one control,
            // one truth. The roots also decide whether the note says their teams
            // came along.
            // From the EFFECTIVE ids, not the requested ones. The label decides
            // "Inclui as respetivas equipas" by comparing the set against its
            // roots, so fed the requested ids it announced teams that the team
            // branches had just intersected away: a Diretor de Equipa read
            // "3 consultores · Inclui as respetivas equipas" over a list that
            // demonstrably excluded them. The right sentence was already in the
            // class — it just needed to be asked the right question (LF-1391).
            //
            // In network scope the roots ARE the people counted (no teams were
            // folded in), so the label reads "377 consultores" and the note
            // says their teams are not included — without the URL having to
            // carry every id a second time (LF-1374). Só as ramificações de
            // equipa (DE/DDJ) estreitam os ids; o scope=network do Coordenador
            // Nacional passa pela ramificação de topo, onde o conjunto efetivo
            // e o pedido são o mesmo — por isso as duas correções somam-se em
            // vez de se anularem.
            //
            // Belt and braces, deliberately: TeamFilterLabel converges today
            // ($roots ?: $userIds, and $includesTeams false either way), so
            // passing the ids as roots gives the same label as passing none,
            // and no test through this page can tell the two apart. The
            // assumption is pinned where it lives instead —
            // NationalCoordinatorDashboardNumbersTest::
            // test_the_network_roots_fallback_is_inert_while_the_label_service_converges
            // goes red if that service ever starts distinguishing them, which
            // is the moment this line starts doing work.
            'teamFilter' => \App\Services\TeamFilterLabel::for(
                $effectiveUserIds,
                self::idList($request->input('team_roots'))
                    ?? ($request->input('scope') === 'network' ? $effectiveUserIds : null)
            ),
            'selectedTeamRoots' => $request->filled('team_roots') ? implode(',', self::idList($request->input('team_roots')) ?? []) : null,
            'selectedPolicyStatusId' => $request->policy_status_id,
            // So the page can say the names are withheld rather than look broken
            // with empty "Tomador" cells.
            'isCoordinator' => $anonymise,
            'search' => $search,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'userRole' => $user_role,
            'mockModeEnabled' => MockModeService::isMockModeEnabled(),
            'view' => $request->view,
            'hiddenPoliciesCount' => $hiddenPoliciesCount ?? 0,
            'searchProposalsInPoliciesCount' => $searchProposalsInPoliciesCount ?? 0,
            'oldPendingProposalsGroups' => $oldPendingProposalsGroups ?? [],
            'isDefaultDateRange' => $isDefaultDateRange ?? true,
            'isCurrentMonthRange' => $isCurrentMonthRange ?? true,
            'policyDateColumn' => $policyDateColumn ?? 'start_date',
        ]);
    }

    public function reviewInsuranceProposal($id): Response|RedirectResponse
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Check if this is a mock proposal
        if (str_starts_with($id, 'mock_proposal_')) {
            if (!MockModeService::isMockModeEnabled() || $user_role != 'Trainee') {
                abort(404);
            }

            $mockProposal = MockModeService::getMockProposal($id);
            if (!$mockProposal || $mockProposal['creator_id'] != $user->id) {
                abort(404);
            }

            // Get insurance type for mock proposal
            $insuranceTypeId = $mockProposal['insurance_type_id'] ?? $mockProposal['proposal_details']['insurance_type_id'] ?? null;
            $insuranceType = null;
            if ($insuranceTypeId) {
                $insuranceTypeModel = \App\Models\InsuranceType::find($insuranceTypeId);
                if ($insuranceTypeModel) {
                    $insuranceType = [
                        'id' => $insuranceTypeModel->id,
                        'name' => $insuranceTypeModel->name,
                        'slug' => $insuranceTypeModel->slug,
                        'rv_code' => $insuranceTypeModel->rv_code,
                        'acronym' => $insuranceTypeModel->acronym ?? substr($insuranceTypeModel->rv_code ?? $insuranceTypeModel->name, 0, 2),
                    ];
                }
            }

            // Build proposal_details with insurance_type
            $proposalDetails = $mockProposal['proposal_details'] ?? [];

            if ($insuranceType) {
                $proposalDetails['insurance_type'] = $insuranceType;
                $proposalDetails['insurance_type_id'] = $insuranceTypeId;
            }

            // Transform policyholder key from 'policyholder' to 'policy_holder' to match frontend expectations
            if (isset($proposalDetails['policyholder'])) {
                $proposalDetails['policy_holder'] = $proposalDetails['policyholder'];
                unset($proposalDetails['policyholder']);
            } elseif (($proposalDetails['policyholder_first_insured'] ?? false) && isset($proposalDetails['insured_people'][0])) {
                // When policyholder is first insured, use first insured person as policy_holder
                $proposalDetails['policy_holder'] = $proposalDetails['insured_people'][0];
            }

            // Ensure insured_people array exists and is properly formatted
            if (!isset($proposalDetails['insured_people'])) {
                $proposalDetails['insured_people'] = [];
            }

            // Enrich mock proposal_details with payment_splitting, iban, start_date, notes, insurance_details, insurance_coverages for review page
            $proposalDetails = $this->enrichMockProposalDetailsForReview($proposalDetails);

            // Build status history for "Ver atualizações de estado" (format expected by StatusHistoryModal)
            $statusHistory = [];
            foreach ($mockProposal['status_history'] ?? [] as $entry) {
                $statusHistory[] = [
                    'created_at' => $entry['created_at'] ?? now()->toDateTimeString(),
                    'description' => $entry['description'] ?? null,
                    'user' => [
                        'name' => $entry['user_name'] ?? $user->name,
                        'roles' => [['display_name' => 'Formando']],
                    ],
                ];
            }

            // Convert mock proposal to format expected by frontend (include saved review form data)
            $proposalData = [
                'id' => $mockProposal['id'],
                'business_sector_id' => $mockProposal['business_sector_id'] ?? 1,
                'proposal_status_id' => $mockProposal['proposal_status_id'] ?? 1,
                'creator_id' => $mockProposal['creator_id'],
                'created_at' => $mockProposal['created_at'] ?? now()->toDateTimeString(),
                'is_mock' => true,
                'status' => ['name' => 'Pendente de Validação', 'id' => $mockProposal['proposal_status_id'] ?? 1],
                'creator' => ['name' => $user->name, 'id' => $user->id],
                'business_sector' => ['name' => 'Seguros'],
                'proposal_details' => $proposalDetails,
                'review_notes' => $mockProposal['notes'] ?? null,
                'review_base_api' => $mockProposal['base_api'] ?? null,
                'review_complementary_api' => $mockProposal['complementary_api'] ?? null,
                'review_number' => $mockProposal['number'] ?? null,
            ];

            // Resolve status name for display
            $currentStatusId = $mockProposal['proposal_status_id'] ?? 1;
            $statusObj = ProposalStatus::find($currentStatusId);
            $proposalData['status']['name'] = $statusObj ? $statusObj->name : 'Pendente de Validação';

            // Generate placeholder CC documents for all people in the mock proposal
            $ccDocuments = $this->generateMockCCDocuments($mockProposal, $proposalData['id']);

            return Inertia::render('Proposal/ReviewInsuranceProposal', [
                'proposal' => $proposalData,
                'statuses' => ProposalStatus::insuranceStatuses(),
                'statusHistory' => $statusHistory,
                'policy' => null,
                'numberHistory' => [],
                'userRole' => 'Formando',
                'canEdit' => true,
                'canEditCC' => false,
                'ccDocuments' => $ccDocuments,
                'titularsForCC' => [],
                // LF-249 — mock proposals têm sempre zero (nunca passam pela
                // emissão real, logo nunca têm Document(type=important)).
                'importantDocuments' => [],
                'isCoordinator' => false,
                'isMock' => true,
            ]);
        }

        // Allow CEO, Coordinator, AdministrativeCoordinator, FinancialDirector, Consultant (for their own proposals), and DE/DDJ (for their team's proposals)
        //
        // LF-1374 — the Coordenador Nacional too, read-only and with the same
        // privacy as the Coordinator ($isCoordinator below: policyholder
        // anonymised, CC / important documents hidden). The list page already
        // let both coordinators in; the detail page 404'd the national one.
        if (! \App\Support\InsuranceProposalViewAccess::roleAllows($user)) {
            abort(404);
        }

        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
            'assignee',
        ])->findOrFail($id);

        // Validate that the proposal is actually an insurance proposal
        if ($proposal->business_sector_id != 1) {
            // If it's a funding proposal, redirect to the correct route
            if ($proposal->business_sector_id == 2) {
                return redirect()->route('proposal.review-funding-specific', ['id' => $id]);
            }
            abort(404);
        }

        // LF-100341 (produção pessoal do CEO), Consultor (as suas), DE/DDJ (a
        // equipa): a regra vive em InsuranceProposalViewAccess, que a Mida
        // também usa para o contexto da página (LF-1559).
        if ($refusal = \App\Support\InsuranceProposalViewAccess::refusal($user, $proposal)) {
            $refusal[1] === '' ? abort($refusal[0]) : abort($refusal[0], $refusal[1]);
        }

        // Allow viewing proposals in any status - removed restriction to enable viewing all proposals
        // Security is maintained through role-based access control above

        $proposal->loadProposalDetails();

        // Ensure proposal details exist
        if (!$proposal->proposalDetails) {
            abort(404, 'Insurance proposal details not found');
        }

        // Load policy if it exists
        $policy = Policy::with(['policyStatus', 'insuranceType', 'priceHistory' => function ($q) {
            $q->orderBy('effective_date', 'asc');
        }])
            ->where('proposal_id', $proposal->id)
            ->first();

        $statuses =  ProposalStatus::insuranceStatuses();
        $proposal->proposalDetails->loadInsuranceDetails();

        // Reload insuredPeople relationship after loadInsuranceDetails() to ensure it's preserved for serialization
        // This fixes the issue where "Dados da 1ª pessoa segura" is missing in the modal on the server
        if ($proposal->proposalDetails) {
            $proposal->proposalDetails->load(['insuredPeople.gender', 'insuredPeople.familyRelationship']);
        }

        // LF-100916 — only what the review card shows (name + role), never the whole User.
        $proposal['supervisor'] = self::supervisorForProps($proposal->creator?->supervisor);

        // Anonymize data for Coordinator - only policyholder (tomador)
        //
        // This used to be the whole of it: an anonymized_name ADDED for the JSX,
        // with the real `name` left beside it — and the rest of the record
        // untouched. The page showed "Cliente (Anónimo)" while the props carried
        // the holder's citizen card, birth date, address, phone, email and
        // health issues, plus every insured person's name and NIF. The payload
        // is scrubbed further down (see $proposalPayload); this only decides the
        // label, which is now a constant and not the client's first name.
        $isCoordinator = self::anonymisesClientData($user_role);

        $proposalStatusHistories = $proposal->proposalStatusHistory()
            ->with([
                'status',
                'user.roles',
            ])
            ->orderBy('created_at', 'desc')
            ->get();

        // LF-249 — "Documento Importante" anexado na emissão (funding tem o
        // equivalente em ProcessManagementController::showDetail; esta página é
        // o único sítio de gestão que uma proposta de Seguros alcança, por isso
        // é aqui que tem de aparecer, ou fica persistido mas nunca mais visível).
        $importantDocuments = \App\Models\Document::where('proposal_id', $proposal->id)
            ->where('document_type', 'important')
            ->orderByDesc('created_at')
            ->get(['id', 'name', 'size', 'purged_at'])
            // LF-1773 (W2): purged by the RGPD erasure — removed, no links.
            ->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'size' => $d->size, 'purged' => self::purgedOn($d->purged_at)])
            ->all();

        // Load CC documents
        $ccDocuments = [];
        $insuranceProposal = $proposal->proposalDetails;

        // Ensure policyholder relationship is loaded
        if ($insuranceProposal) {
            $insuranceProposal->load('policyHolder');
        }

        // Policyholder CC documents — skip when policyholder is a company
        // (companies have no identity document; the section must not be rendered).
        if ($insuranceProposal && $insuranceProposal->policyHolder && $insuranceProposal->policyHolder->entity_type !== 'company') {
            $policyholderId = $insuranceProposal->policyHolder->id;

            $policyholderCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                ->where('policyholder_id', $policyholderId)
                ->where(function($q) {
                    $q->where('document_type', 'cc')
                      ->orWhere(function($subQ) {
                          $subQ->whereNotNull('identity_document_type')
                               ->whereIn('identity_document_type', ['cc', 'passport', 'titulo_residencia', 'other']);
                      });
                })
                ->where('is_sensitive', true)
                ->get()
                        ->sortBy(fn ($doc) => $doc->purged_at !== null ? 1 : 0)->values();

            $policyholderCCs = $policyholderCCs->map(function ($doc) {
                    return [
                        'id' => $doc->id,
                        'name' => $doc->name,
                        'size' => $doc->size,
                        // LF-1773 (W2): a purged file shows as removed, with no size or links.
                        'purged' => self::purgedOn($doc->purged_at),
                        'cc_side' => $doc->document_side ?? $doc->cc_side,
                        'document_side' => $doc->document_side ?? $doc->cc_side,
                        'identity_document_type' => $doc->identity_document_type ?? 'cc',
                        'view_url' => route('documents.cc.view', $doc->id),
                        'download_url' => route('documents.cc.download', $doc->id),
                    ];
                });

            if ($policyholderCCs->isNotEmpty()) {
                $ccDocuments[] = [
                    'titular_name' => $insuranceProposal->policyHolder->name,
                    'titular_type' => 'policyholder',
                    'documents' => $policyholderCCs,
                ];
            }
        }

        // Insured people CC documents
        if ($insuranceProposal) {
            $insuranceProposal->load(['insuredPeople.gender', 'insuredPeople.familyRelationship']);
            $isPolicyholderFirstInsured = $insuranceProposal->policyholder_first_insured ?? false;
            $policyholderId = $insuranceProposal->policyHolder?->id;

            if ($insuranceProposal->insuredPeople) {
                foreach ($insuranceProposal->insuredPeople as $index => $insuredPerson) {
                    // Skip first insured person if they are the policyholder (already covered above)
                    if ($isPolicyholderFirstInsured && $index === 0 && $policyholderId) {
                        continue;
                    }

                    $insuredCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                        ->where('insured_person_id', $insuredPerson->id)
                        ->where(function($q) {
                            $q->where('document_type', 'cc')
                              ->orWhere(function($subQ) {
                                  $subQ->whereNotNull('identity_document_type')
                                       ->whereIn('identity_document_type', ['cc', 'passport', 'titulo_residencia', 'other']);
                              });
                        })
                        ->where('is_sensitive', true)
                        ->get()
                        ->sortBy(fn ($doc) => $doc->purged_at !== null ? 1 : 0)->values();

                    $insuredCCs = $insuredCCs->map(function ($doc) {
                            return [
                                'id' => $doc->id,
                                'name' => $doc->name,
                                'size' => $doc->size,
                        // LF-1773 (W2): a purged file shows as removed, with no size or links.
                        'purged' => self::purgedOn($doc->purged_at),
                                'cc_side' => $doc->document_side ?? $doc->cc_side,
                                'document_side' => $doc->document_side ?? $doc->cc_side,
                                'identity_document_type' => $doc->identity_document_type ?? 'cc',
                                'view_url' => route('documents.cc.view', $doc->id),
                                'download_url' => route('documents.cc.download', $doc->id),
                            ];
                        });

                    // Always add insured person to ccDocuments, even if they have no documents
                    // This ensures all boxes appear on the review page, showing which documents are missing
                    $ccDocuments[] = [
                        'titular_id' => $insuredPerson->id,
                        'titular_name' => $insuredPerson->name,
                        'titular_type' => 'insured_person',
                        'documents' => $insuredCCs, // Will be empty array if no documents
                    ];
                }
            }
        }

        // Prepare titulars data for CC upload
        // Always populate titularsForCC so frontend can decide whether to show upload or display interface
        // Allow CEO, CreditManager, AdministrativeCoordinator, and proposal creator to upload CC documents
        $canEditCC = (in_array($user_role, ['CEO', 'CreditManager', 'AdministrativeCoordinator']) || $proposal->creator_id == $user->id) && !$policy
            // LF-1773 (U4): no uploads while the RGPD erasure is pending or once done (the server refuses them).
            && ! \App\Services\Insurance\InsuranceRgpdErasure::pending($proposal) && ! \App\Services\Insurance\InsuranceRgpdErasure::erased($proposal);
        $titularsForCC = [];

        if ($insuranceProposal) {
            // Use the policyholder_first_insured field from the database instead of inferring it
            // This field is set when the proposal is created and stores the user's actual answer
            $isPolicyholderFirstInsured = $insuranceProposal->policyholder_first_insured ?? false;

            // Policyholder — skip when company (no CC required).
            if ($insuranceProposal->policyHolder && $insuranceProposal->policyHolder->entity_type !== 'company') {
                    $policyholderCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                        ->where('policyholder_id', $insuranceProposal->policyHolder->id)
                        ->where(function($q) {
                            $q->where('document_type', 'cc')
                              ->orWhere(function($subQ) {
                                  $subQ->whereNotNull('identity_document_type')
                                       ->whereIn('identity_document_type', ['cc', 'passport', 'titulo_residencia', 'other']);
                              });
                        })
                        ->where('is_sensitive', true)
                        ->get()
                        ->sortBy(fn ($doc) => $doc->purged_at !== null ? 1 : 0)->values();

                $titularsForCC[] = [
                    'id' => $insuranceProposal->policyHolder->id,
                    'name' => $insuranceProposal->policyHolder->name,
                    'type' => 'policyholder',
                ] + self::insuranceTitularDocuments($policyholderCCs);
            }

            // Insured people - always include all insured people for upload interface
            // This ensures users can add documents for all insured people on the review page
            if ($insuranceProposal->insuredPeople) {
                $insuredPeople = $insuranceProposal->insuredPeople;

                foreach ($insuredPeople as $idx => $insuredPerson) {
                    // Skip first insured person if they are the policyholder (already covered above)
                    if ($isPolicyholderFirstInsured && $idx === 0 && $insuranceProposal->policyHolder) {
                        continue;
                    }
                    $insuredCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                        ->where('insured_person_id', $insuredPerson->id)
                        ->where(function($q) {
                            $q->where('document_type', 'cc')
                              ->orWhere(function($subQ) {
                                  $subQ->whereNotNull('identity_document_type')
                                       ->whereIn('identity_document_type', ['cc', 'passport', 'titulo_residencia', 'other']);
                              });
                        })
                        ->where('is_sensitive', true)
                        ->get()
                        ->sortBy(fn ($doc) => $doc->purged_at !== null ? 1 : 0)->values();

                    $titularsForCC[] = [
                        'id' => $insuredPerson->id,
                        'name' => $insuredPerson->name,
                        'type' => 'insured_person',
                    ] + self::insuranceTitularDocuments($insuredCCs);
                }
            }
        }

        // Ensure insuredPeople relationship with gender is loaded right before serialization
        // This fixes the issue where "Dados da 1ª pessoa segura" is missing in the modal on the server
        if ($proposal->proposalDetails && $proposal->proposalDetails->relationLoaded('insuredPeople')) {
            $proposal->proposalDetails->load(['insuredPeople.gender', 'insuredPeople.familyRelationship']);
        }

        // Check if user can reassign proposals.
        //
        // LF-1374 — NOT the coordinators. Their access to this page is
        // read-only ("só a leitura é alargada", LF-100236), and the card came
        // with a company-wide list of every eligible user's id, name and EMAIL
        // in the props. The rule is enforced in ProcessAssignmentService (the
        // POST goes through it too); this line only mirrors it.
        // LF-100264 — and only on a proposal inside his EDIT team: a DE now
        // opens second-level proposals (VIEW) but does not move them.
        $canReassign = ProcessAssignmentService::canReassignProposal($user, $proposal);

        // Get list of assignable users (only if user can reassign)
        $assignableUsers = [];
        if ($canReassign) {
            if (in_array($user_role, ['CreditManager', 'CEO', 'AdministrativeCoordinator'])) {
                // Top roles can assign to all eligible roles
                $assignableUsers = \App\Models\User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])
                    ->where('id', '!=', $user->id)
                    ->orderBy('name')
                    ->get(['id', 'name', 'email'])
                    ->toArray();
            } elseif ($user_role === 'JuniorDistrictDirector') {
                // JuniorDistrictDirector can assign to their subordinates
                $subordinateIds = $user->getAllSubordinates()->pluck('id')->toArray();
                if (!empty($subordinateIds)) {
                    $assignableUsers = \App\Models\User::whereIn('id', $subordinateIds)
                        ->orderBy('name')
                        ->get(['id', 'name', 'email'])
                        ->toArray();
                }
            } elseif ($user_role === 'TeamDirector') {
                // TeamDirector can assign to their direct subordinates (Consultants)
                $subordinateIds = $user->getDirectSubordinates()->pluck('id')->toArray();
                if (!empty($subordinateIds)) {
                    $assignableUsers = \App\Models\User::whereIn('id', $subordinateIds)
                        ->orderBy('name')
                        ->get(['id', 'name', 'email'])
                        ->toArray();
                }
            }
        }

        // History of policy-number changes (same source the dedicated policy
        // page uses), so the editor on this page can show it too.
        $numberHistory = $policy
            ? \Illuminate\Support\Facades\DB::table('policy_number_changes as pnc')
                ->leftJoin('users as u', 'u.id', '=', 'pnc.changed_by_user_id')
                ->where('pnc.policy_id', $policy->id)
                ->orderByDesc('pnc.id')
                ->get(['pnc.old_number', 'pnc.new_number', 'pnc.reason', 'pnc.created_at', 'u.name as changed_by'])
            : [];

        // Serialised here rather than by Inertia, so the coordinator's copy can
        // be scrubbed before it leaves (same treatment as reviewPolicy). The
        // label the page prints where the name was is put back afterwards.
        $proposalPayload = $proposal->toArray();
        $proposalPayload['creator'] = self::userForProps($proposal->creator);
        $proposalPayload['assignee'] = self::userForProps($proposal->assignee); // t3z review of #1259
        $policyPayload = $policy?->toArray();

        if ($isCoordinator) {
            $proposalPayload = self::withoutClientIdentity($proposalPayload);
            $policyPayload = $policyPayload === null ? null : self::withoutClientIdentity($policyPayload);

            foreach (['proposal_details', 'proposalDetails'] as $detailsKey) {
                foreach (['policy_holder', 'policyHolder'] as $holderKey) {
                    $holder = $proposalPayload[$detailsKey][$holderKey] ?? null;

                    // Same shape as the list's label (see $anonymiseRow): it
                    // labels a field the strip ALREADY emptied, and only then.
                    // Written unconditionally it covers for the strip — pull
                    // `name` out of CLIENT_SCOPED_KEYS and the SCREEN goes on
                    // saying "Cliente (Anónimo)" while the payload carries the
                    // real name, which is exactly the papering-over this PR
                    // spent three rounds removing. If the name is still there,
                    // no label: the page shows it, and the payload sweep sees
                    // it.
                    if (is_array($holder) && ($holder['name'] ?? null) === null) {
                        $proposalPayload[$detailsKey][$holderKey]['anonymized_name'] = self::ANONYMOUS_CLIENT;
                    }
                }
            }
        }

        return Inertia::render("Proposal/ReviewInsuranceProposal", [
            'proposal' => $proposalPayload,
            'statuses' => $statuses,
            'statusHistory' => self::historyForProps($proposalStatusHistories),
            'policy' => $policyPayload,
            'numberHistory' => $numberHistory,
            'userRole' => $user_role,
            'canEdit' => in_array($user_role, ['AdministrativeCoordinator', 'CEO']) && !$policy,
            'canEditCC' => $canEditCC,
            'ccDocuments' => $isCoordinator ? [] : $ccDocuments, // Hide CC documents for Coordinator
            // LF-1773 (W2): cancelled, or its RGPD erasure pending/done — no file actions on a purged document.
            'ccPurgedLocked' => ProposalStatus::whereKey($proposal->proposal_status_id)->value('slug') === 'insurance-cancelled'
                || \App\Services\Insurance\InsuranceRgpdErasure::pending($proposal) || \App\Services\Insurance\InsuranceRgpdErasure::erased($proposal),
            'titularsForCC' => $isCoordinator ? [] : $titularsForCC, // Hide CC upload for Coordinator
            'isCoordinator' => $isCoordinator, // Pass flag to frontend
            'isMock' => false, // Real proposal
            'canReassign' => $canReassign,
            'assignableUsers' => $assignableUsers,
            // LF-249 — mesma regra de privacidade que os cartões de cidadão:
            // escondido do Coordenador.
            'importantDocuments' => $isCoordinator ? [] : $importantDocuments,
            // LF-1773 — the client's contact authorisation (null for who does
            // not see the client).
            'contactConsent' => \App\Models\ClientContactConsent::insuranceEnabled() && $insuranceProposal?->policyHolder && \App\Http\Controllers\ContactConsentController::proposalShowsConsentTo($user, $proposal)
                ? array_merge(\App\Support\ContactConsentSummary::for(
                    $insuranceProposal->policyHolder,
                    // a1 MED-2: no «Alterar» while the erasure waits either (the server refuses it).
                    \App\Http\Controllers\ContactConsentController::proposalWritableBy($user, $proposal)
                        && ! \App\Services\Insurance\InsuranceRgpdErasure::pending($proposal),
                    route('proposal.insurance-contact-consent', ['id' => $proposal->id]),
                // LF-1773 (W4): the RGPD erasure deleted the answers.
                ), \App\Services\Insurance\InsuranceRgpdErasure::erased($proposal) ? ['erased' => true, 'can_edit' => false] : [])
                : null,
            // LF-1113 fase 1b — consentimento RGPD por pessoa + correção de nome / data (null com as flags desligadas).
            'insuranceRgpd' => \App\Http\Controllers\InsuranceRgpdController::detailPayload($proposal, $user, $isCoordinator, (bool) $policy),
            // LF-100389 phase 2 — the proposal's WhatsApp conversation (the one
            // its policy shows whole after issue). null with the flag off or for
            // who does not see the contact authorisation on this page.
            'teamWhatsApp' => \App\Services\TeamWhatsApp\TeamWhatsApp::panelForProposal($user, $proposal),
            // LF-100389 (UX U18): «Ver apólice», only to whom may open the policy page.
            'policyUrl' => $policy instanceof Policy && self::policyViewDenial($user, $policy) === null
                ? route('proposal.review-policy', ['id' => $policy->id]) : null,
        ]);
    }

    /**
     * LF-100157 — the rule is IMPLICIT: Laravel skips a plain closure rule when
     * the key is absent from the request, so an approval that omitted `number`
     * (or `deed_date`, …) reached the controller unvalidated and died with a 500
     * on `Undefined array key`. An implicit rule also runs for an absent key
     * (value null), which the closure already refuses on an approval and lets
     * through on any other status.
     */
    private function validateApprovedStatus($statusId, $type = null): \Illuminate\Contracts\Validation\ValidationRule
    {
        $check = $this->approvedStatusCheck($statusId, $type);

        return new class($check) implements \Illuminate\Contracts\Validation\ValidationRule
        {
            public bool $implicit = true;

            public function __construct(private \Closure $check) {}

            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                ($this->check)($attribute, $value, $fail);
            }
        };
    }

    private function approvedStatusCheck($statusId, $type = null): \Closure
    {
        return function ($attribute, $value, $fail) use ($statusId, $type) {
            $status = ProposalStatus::find($statusId);

            $isApproved = $status && (
                str_contains($status->slug, 'approved') ||
                str_contains($status->slug, 'deeded')
            );

            // For complementary_api, allow zero or empty string
            if ($attribute === 'complementary_api' && ($value === '0' || $value === 0 || $value === '')) {
                return; // Allow zero for complementary_api
            }

            if ($isApproved && empty($value)) {
                return $fail("The $attribute field is required when the status is approved.");
            }

            if (!$isApproved && is_null($value)) {
                return;
            }

            if ($type === 'string' && !is_string($value)) {
                return $fail("The $attribute must be a string.");
            }

            if ($type === 'numeric' && !is_numeric($value)) {
                return $fail("The $attribute must be a number.");
            }

            if ($type === 'date') {
                try {
                    Carbon::parse($value);
                } catch (\Exception $e) {
                    return $fail("The $attribute must be a valid date.");
                }
            }
        };
    }

    /** LF-100389 — the tabs of the insurance proposal page (resources/js/lib/insuranceDetailTabs.js). */
    public const INSURANCE_DETAIL_TABS = ['resumo', 'pessoas', 'documentos', 'comunicacoes'];

    /** The tab a request came from, as route parameters (`?tab=`); none for Resumo or an unknown one. */
    private static function insuranceDetailTab(Request $request): array
    {
        $tab = (string) $request->query('tab', '');

        return in_array($tab, self::INSURANCE_DETAIL_TABS, true) && $tab !== 'resumo' ? ['tab' => $tab] : [];
    }

    public function reviewInsuranceProposalPost(Request $request, $id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Check if this is a mock proposal
        if (str_starts_with($id, 'mock_proposal_')) {
            if (!MockModeService::isMockModeEnabled() || $user_role != 'Trainee') {
                abort(404);
            }

            return $this->handleMockInsuranceProposalUpdate($request, $id);
        }

        // Only allow AdministrativeCoordinator and CEO to edit proposals
        if (!in_array($user_role, ['AdministrativeCoordinator', 'CEO'])) {
            abort(403, 'Apenas os Coordenadores Administrativos e o CEO podem editar propostas.');
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        $proposal = Proposal::with('status')->where('id', $id)->firstOrFail();

        // Check if proposal already has a policy
        $existingPolicy = Policy::where('proposal_id', $proposal->id)->first();

        // Allow status changes to certain statuses even if policy exists
        $allowedStatusesWithPolicy = ['insurance-pending-payment'];
        $newStatusObj = ProposalStatus::find($request->input('new_status'));

        if ($existingPolicy && !in_array($newStatusObj->slug, $allowedStatusesWithPolicy)) {
            abort(403, 'Não é possível editar uma proposta que já tem apólice.');
        }

        // Validate that the proposal is actually an insurance proposal
        if ($proposal->business_sector_id != 1) {
            abort(404);
        }

        // LF-1773 (a2 F1, 20/11): cancelled by an RGPD refusal, erased or about to be —
        // no status change (approving would create the policy and the erasure
        // could then never run).
        if ($refusal = $this->rgpdRefusalBlocks($proposal, 'Não é possível alterar o estado')) {
            return $refusal;
        }

        // Allow status changes from any status - removed restriction to enable workflow flexibility
        // Security is maintained through role-based access control above

        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'base_api' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'complementary_api' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'number' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
            'notes' => 'nullable|string'
        ]);

        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();

        $oldStatus = $proposal->status;
        $policy = $existingPolicy; // Use existing policy if it exists

        // LF-100155 — everything that writes goes inside one transaction.
        // (LF-100157: validateApprovedStatus is now implicit, so the absent-key
        // case below is refused by validation; the transaction stays as the
        // safety net for anything else failing mid-write.)
        //
        // `number`, `base_api` and `complementary_api` below are read straight
        // out of $validatedData, and the rules that are meant to require them
        // are closures. A closure rule is NOT implicit, so Laravel's
        // presentOrRuleIsImplicit() skips it entirely when the key is absent
        // from the request — an absent key reaches this code unvalidated. The
        // policy is created here but the proposal's own status is only saved
        // further down, so anything failing in between used to leave an
        // ORPHANED Policy: the proposal never advanced, and every retry then
        // hit `abort(403, 'Não é possível editar uma proposta que já tem apólice.')`,
        // stranding the process for good.
        //
        // Guarding each read with `?? null` instead would be worse, not better:
        // `null` on `number` is exactly how a malformed "RV01/" policy number
        // would get minted. The right shape is to keep failing loudly and leave
        // nothing behind.
        $policyWasCreated = false;
        $policyNumber = null;
        $pdeadsConsultant = null;
        $pdeadsPoliciesCount = 0;

        DB::transaction(function () use (
            $proposal,
            $newStatus,
            $existingPolicy,
            $validatedData,
            &$policy,
            &$policyWasCreated,
            &$policyNumber,
            &$pdeadsConsultant,
            &$pdeadsPoliciesCount
        ) {
            if ($newStatus->slug == 'insurance-approved' && !$existingPolicy) {
                $policyNumber = $proposal->proposalDetails->insuranceType->rv_code . '/' . $validatedData['number'];

                $policy = Policy::create([
                    'number' => $policyNumber,
                    'start_date' => Carbon::now(),
                    'base_api' => $validatedData['base_api'],
                    'complementary_api' => $validatedData['complementary_api'],
                    'insurance_type_id' => $proposal->proposalDetails->insurance_type_id,
                    'policy_status_id' => PolicyStatus::where('slug', 'active')->first()->id,
                    'payment_splitting_id' => $proposal->proposalDetails->payment_splitting_id,
                    'user_id' => $proposal->creator_id,
                    'proposal_id'  => $proposal->id,
                    'taxpayer_number' => $proposal->proposalDetails->policyHolder->taxpayer_number
                ]);
                $policyWasCreated = true;

                // Check if consultant reached 5 active policies (PDEADS eligibility - LF-030)
                // Only the write happens here; the email is sent after commit.
                try {
                    $consultant = \App\Models\User::find($policy->user_id);
                    if ($consultant && $consultant->hasRole('Consultant') && is_null($consultant->pdeads_eligible_at)) {
                        $activePoliciesCount = \App\Models\Policy::where('user_id', $consultant->id)
                            ->whereNull('cancel_date')
                            ->count();

                        if ($activePoliciesCount >= 5) {
                            // Atomic update: only proceeds if pdeads_eligible_at is still null (race condition prevention)
                            $updated = \App\Models\User::where('id', $consultant->id)
                                ->whereNull('pdeads_eligible_at')
                                ->update(['pdeads_eligible_at' => now()]);

                            if ($updated) {
                                $pdeadsConsultant = $consultant;
                                $pdeadsPoliciesCount = $activePoliciesCount;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to process PDEADS eligibility check: ' . $e->getMessage());
                }
            }

            $proposal->proposal_status_id = $newStatus->id;
            $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                'proposal_status_id' => $newStatus->id,
                'user_id' => auth()->user()->id,
                'description' => \App\Services\WhatsAppConsentHistory::neutralise($validatedData['notes'] ?? null)
            ]));

            $proposal->save();
        });

        // Notifications are dispatched only once the transaction has committed.
        // EmailNotificationService::send() swallows every exception internally,
        // so it can never be the cause of a rollback — but sending from inside
        // the transaction would announce a policy that could still be undone.
        if ($policyWasCreated) {
            // Send policy created notification
            try {
                \App\Services\EmailNotificationService::send('policy_created', [
                    'policy_number' => $policyNumber,
                    'base_api' => $validatedData['base_api'],
                    'complementary_api' => $validatedData['complementary_api'],
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                ], $policy);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send policy created notification: ' . $e->getMessage());
            }

            // Pedido de feedback ao cliente (LF-100078). O equivalente nos
            // créditos é o funding_deeded_client, enviado na escritura; nos
            // seguros o "negócio fechado" é a emissão da apólice, que é este
            // ramo. O guard !$existingPolicy acima garante um envio por apólice.
            try {
                $policyholder = $proposal->proposalDetails?->policyHolder;
                $clientEmail = $policyholder?->email;

                if ($clientEmail && filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
                    // LF-1773: unless the client said «Não» to email (held
                    // back by EmailNotificationService), the email carries the
                    // link to confirm or change the answers — also to clients
                    // who never answered (19/11: a second chance). Off with
                    // the flag.
                    $emailAuthorised = \App\Models\ClientContactConsent::insuranceEnabled()
                        && \App\Models\ClientContactConsent::currentFor($policyholder)[\App\Models\ClientContactConsent::CHANNEL_EMAIL] !== false;
                    \App\Services\EmailNotificationService::send('policy_created_client', array_filter([
                        'policy_number' => $policyNumber,
                        'client_name' => $policyholder->name ?? null,
                        'proposal_id' => $proposal->id,
                        'contact_preferences_url' => $emailAuthorised
                            ? route('public.contact-preferences.show', ['token' => $policyholder->contactPreferencesToken()])
                            : null,
                    ], fn ($v) => $v !== null), $policy, $clientEmail);
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send policy created client notification: ' . $e->getMessage());
            }

            if ($pdeadsConsultant) {
                try {
                    \App\Services\EmailNotificationService::send('pdeads_eligible', [
                        'consultant_name' => $pdeadsConsultant->name,
                        'active_policies_count' => $pdeadsPoliciesCount,
                        'eligible_since' => now()->format('d/m/Y'),
                    ], $policy);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to send PDEADS eligibility notification: ' . $e->getMessage());
                }
            }
        }

        // Send email notification
        try {
            $agentName = $proposal->creator?->name;

            \App\Services\EmailNotificationService::send('proposal_status_changed', [
                'old_status' => $oldStatus ? $oldStatus->name : null,
                'new_status' => $newStatus->name,
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'notes' => $validatedData['notes'] ?? null,
                'agent_name' => $agentName,
            ], $proposal);

            // Send approved/rejected specific notifications
            if (str_contains($newStatus->slug, 'approved')) {
                \App\Services\EmailNotificationService::send('proposal_approved', [
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'status' => $newStatus->name,
                    'notes' => $validatedData['notes'] ?? null,
                    'agent_name' => $agentName,
                    // LF-101130: the policy is issued in this same click, so
                    // the email names it instead of announcing the issue.
                    'policy_number' => $policy?->number,
                ], $proposal);
            } elseif (str_contains($newStatus->slug, 'rejected')) {
                \App\Services\EmailNotificationService::send('proposal_rejected', [
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'status' => $newStatus->name,
                    'notes' => $validatedData['notes'] ?? null,
                    'agent_name' => $agentName,
                ], $proposal);
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send proposal status changed notification: ' . $e->getMessage());
        }

        // LF-100389: the page is in tabs; the form is on Resumo (D1, 23/11)
        // and the user stays on the tab they were on (sent as ?tab= on the post).
        $back = ['id' => $proposal->id] + self::insuranceDetailTab($request);

        // For approval, redirect back to the proposal page with success data
        if ($newStatus->slug == 'insurance-approved' && $policy) {
            return redirect()->route('proposal.review-insurance-specific', $back)
                ->with('approval_success', true)
                ->with('policy', $policy);
        }

        // Stay on the proposal page so the user keeps context (updated status + history)
        return redirect()->route('proposal.review-insurance-specific', $back);
    }

    /**
     * Handle mock insurance proposal update (session-based, no database)
     * Persists notes, base_api, complementary_api, number and status history for "Ver atualizações de estado".
     */
    private function handleMockInsuranceProposalUpdate(Request $request, string $id)
    {
        $user = Auth::user();
        $mockProposal = MockModeService::getMockProposal($id);

        if (!$mockProposal || $mockProposal['creator_id'] != $user->id) {
            abort(404);
        }

        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'base_api' => 'nullable|numeric',
            'complementary_api' => 'nullable|numeric',
            'number' => 'nullable|string',
            'notes' => 'nullable|string'
        ]);

        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();

        // Persist form fields and status history on the mock proposal
        $updateData = [
            'proposal_status_id' => $newStatus->id,
            'notes' => $validatedData['notes'] ?? null,
            'base_api' => $validatedData['base_api'] ?? null,
            'complementary_api' => $validatedData['complementary_api'] ?? null,
            'number' => $validatedData['number'] ?? null,
        ];

        // Append to status history for "Ver atualizações de estado"
        $statusHistory = $mockProposal['status_history'] ?? [];
        $statusHistory[] = [
            'proposal_status_id' => $newStatus->id,
            'status_name' => $newStatus->name,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'description' => $validatedData['notes'] ?? null,
            'created_at' => now()->toDateTimeString(),
        ];
        $updateData['status_history'] = $statusHistory;

        // If approved, create mock policy
        if ($newStatus->slug == 'insurance-approved') {
            $insuranceTypeId = $mockProposal['proposal_details']['insurance_type_id'] ?? 1;
            $insuranceType = \App\Models\InsuranceType::find($insuranceTypeId);
            $rvCode = $insuranceType ? $insuranceType->rv_code : 'MOCK';
            $policyNumber = $rvCode . '/' . ($validatedData['number'] ?? '001');

            $policyholder = $mockProposal['proposal_details']['policy_holder'] ?? $mockProposal['proposal_details']['policyholder'] ?? null;
            $taxpayerNumber = is_array($policyholder) ? ($policyholder['taxpayer_number'] ?? '') : '';

            $mockPolicy = [
                'proposal_id' => $id,
                'number' => $policyNumber,
                'start_date' => now()->toDateString(),
                'base_api' => $validatedData['base_api'] ?? 0,
                'complementary_api' => $validatedData['complementary_api'] ?? 0,
                'insurance_type_id' => $insuranceTypeId,
                'policy_status_id' => PolicyStatus::where('slug', 'active')->first()?->id ?? 1,
                'user_id' => $user->id,
                'taxpayer_number' => $taxpayerNumber,
            ];

            MockModeService::storeMockPolicy($mockPolicy);
        }

        MockModeService::updateMockProposal($id, $updateData);

        // If approved, redirect back to review page with policy so success modal can show
        if ($newStatus->slug == 'insurance-approved' && isset($mockPolicy)) {
            return redirect()->route('proposal.review-insurance-specific', ['id' => $id])
                ->with('approval_success', true)
                ->with('policy', $mockPolicy)
                ->with('success', 'Proposta (Modo de Treino) aprovada com sucesso!');
        }

        return redirect()->intended(route('proposal.review'))->with('success', 'Proposta (Modo de Treino) atualizada com sucesso!');
    }

    public function reviewFundingProposal($id): Response|RedirectResponse
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Check if this is a mock proposal
        if (str_starts_with($id, 'mock_proposal_')) {
            if (!MockModeService::isMockModeEnabled() || $user_role != 'Trainee') {
                abort(404);
            }

            $mockProposal = MockModeService::getMockProposal($id);
            if (!$mockProposal || $mockProposal['creator_id'] != $user->id) {
                abort(404);
            }

            // Validate that it's a funding proposal
            if (($mockProposal['business_sector_id'] ?? 1) != 2) {
                abort(404);
            }

            // Convert mock proposal to format expected by frontend
            $proposalData = [
                'id' => $mockProposal['id'],
                'business_sector_id' => $mockProposal['business_sector_id'] ?? 2,
                'proposal_status_id' => $mockProposal['proposal_status_id'] ?? 1,
                'creator_id' => $mockProposal['creator_id'],
                'created_at' => $mockProposal['created_at'] ?? now()->toDateTimeString(),
                'is_mock' => true,
                'status' => ['name' => 'Pendente de Validação', 'id' => $mockProposal['proposal_status_id'] ?? 1],
                'creator' => ['name' => $user->name, 'id' => $user->id],
                'business_sector' => ['name' => 'Financiamento'],
                'proposal_details' => $mockProposal['proposal_details'] ?? [],
            ];

            // Get account holders for CC documents
            $accountHolders = $mockProposal['proposal_details']['account_holders'] ?? [];
            $titularsForCC = [];
            foreach ($accountHolders as $index => $holder) {
                $titularsForCC[] = [
                    'name' => $holder['name'] ?? 'Titular ' . ($index + 1),
                    'type' => 'account_holder',
                    'index' => $index,
                    'identity_document_type' => $holder['identity_document_type'] ?? 'cc',
                ];
            }

            // Create mock CC documents for each account holder (grouped by titular)
            $ccDocuments = [];
            foreach ($accountHolders as $index => $holder) {
                $holderName = $holder['name'] ?? 'Titular ' . ($index + 1);
                $holderDocs = [
                    [
                        'id' => 'mock_cc_' . $id . '_' . $index . '_front',
                        'name' => 'CC - ' . $holderName . ' - Frente',
                        'size' => 102400, // Mock size
                        'cc_side' => 'front',
                        'is_mock' => true,
                    ],
                    [
                        'id' => 'mock_cc_' . $id . '_' . $index . '_back',
                        'name' => 'CC - ' . $holderName . ' - Verso',
                        'size' => 102400, // Mock size
                        'cc_side' => 'back',
                        'is_mock' => true,
                    ],
                ];

                $ccDocuments[] = [
                    'titular_name' => $holderName,
                    'titular_type' => 'account_holder',
                    'documents' => $holderDocs,
                ];
            }

            return Inertia::render('Proposal/ReviewFundingProposal', [
                'proposal' => $proposalData,
                'statuses' => ProposalStatus::fundingStatuses(),
                'statusHistory' => [],
                'funding' => null,
                'banks' => \App\Models\Bank::all(),
                'userRole' => 'Trainee',
                'canEdit' => false, // Trainees can't edit mock proposals (readonly)
                'canEditCC' => false,
                'ccDocuments' => $ccDocuments,
                'titularsForCC' => $titularsForCC,
                'isMock' => true,
            ]);
        }

        // LF-100640 — o Formando só vê dados fictícios: um processo real é 404.
        if (!in_array($user_role, ['CreditManager', 'AdministrativeCoordinator', 'FinancialDirector'])
            || MockModeService::isMockModeEnabled()) {
            abort(404);
        }

        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
        ])->findOrFail($id);

        // Validate that the proposal is actually a funding proposal
        if ($proposal->business_sector_id != 2) {
            // If it's an insurance proposal, redirect to the correct route
            if ($proposal->business_sector_id == 1) {
                return redirect()->route('proposal.review-insurance-specific', ['id' => $id]);
            }
            abort(404);
        }

        // LF-100640 — o mesmo âmbito da lista de processos: a Coordenação
        // Administrativa só abre os seus; um processo fora dele é 404.
        if (! \App\Support\ProcessManagementAccess::proposalsQuery($user)->whereKey($proposal->id)->exists()) {
            abort(404);
        }

        // Allow viewing proposals in any status - removed restriction to enable viewing all proposals
        // Security is maintained through role-based access control above

        $proposal->loadProposalDetails();

        // Ensure proposal details exist
        if (!$proposal->proposalDetails) {
            abort(404, 'Funding proposal details not found');
        }

        $statuses =  ProposalStatus::fundingStatuses();

        // LF-100916 — only what the review card shows (name + role), never the whole User.
        $proposal['supervisor'] = self::supervisorForProps($proposal->creator?->supervisor);

        $proposalStatusHistories = $proposal->proposalStatusHistory()
            ->with([
                'status',
                'user.roles',
            ])
            ->orderBy('created_at', 'desc')
            ->get();

        // Check if proposal already has a funding (equivalent to policy)
        $funding = Funding::where('proposal_id', $proposal->id)->first();

        // Both CreditManager and AdministrativeCoordinator can edit funding proposals (if no funding exists)
        $canEdit = in_array($user_role, ['CreditManager', 'AdministrativeCoordinator']) && !$funding;

        // Load CC documents for funding proposal
        $ccDocuments = [];
        if ($proposal->proposalDetails && $proposal->proposalDetails->accountHolders) {
            foreach ($proposal->proposalDetails->accountHolders as $holder) {
                $holderCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                    ->where('account_holder_id', $holder->id)
                    // LF-1104: os uploads do cliente no pedido do CC (um passaporte
                    // leva identity_document_type) não são a identificação da
                    // criação, e podem estar ainda por submeter.
                    ->whereNull('funding_required_document_id')
                    ->where(function($q) {
                        $q->where('document_type', 'cc')
                          ->orWhere(function($subQ) {
                              $subQ->whereNotNull('identity_document_type')
                                   ->whereIn('identity_document_type', ['cc', 'passport', 'titulo_residencia', 'other']);
                          });
                    })
                    ->where('is_sensitive', true)
                    ->get()
                    // Same shape as the insurance review: CCDocumentDisplay lays the
                    // section out from identity_document_type and document_side, so
                    // without them a passport rendered as an empty CC (LF-1495).
                    ->map(function ($doc) {
                        return [
                            'id' => $doc->id,
                            'name' => $doc->name,
                            'size' => $doc->size,
                            'cc_side' => $doc->document_side ?? $doc->cc_side,
                            'document_side' => $doc->document_side ?? $doc->cc_side,
                            'identity_document_type' => $doc->identity_document_type ?? 'cc',
                            'view_url' => route('documents.cc.view', $doc->id),
                            'download_url' => route('documents.cc.download', $doc->id),
                        ];
                    });

                // Every holder is listed, even without documents: after the last
                // one is deleted the section must still offer the upload slot,
                // typed by what was chosen for the holder (LF-1495).
                $ccDocuments[] = [
                    'titular_id' => $holder->id,
                    'titular_name' => $holder->name,
                    'titular_type' => 'account_holder',
                    'identity_document_type' => $holder->identity_document_type ?? 'cc',
                    'documents' => $holderCCs,
                ];
            }
        }

        return Inertia::render("Proposal/ReviewFundingProposal", [
            'proposal' => array_merge($proposal->toArray(), ['creator' => self::userForProps($proposal->creator)]),
            'statuses' => $statuses,
            'statusHistory' => self::historyForProps($proposalStatusHistories),
            'banks' => Bank::all(),
            'userRole' => $user_role,
            'canEdit' => $canEdit,
            'ccDocuments' => $ccDocuments,
        ]);
    }


    public function reviewFundingProposalPost(Request $request, $id)
    {
        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['CreditManager', 'AdministrativeCoordinator'])) {
            abort(404);
        }

        $proposal = Proposal::with('status')->where('id', $id)->firstOrFail();

        // LF-100640 — o mesmo âmbito da página de revisão (GET): fora dele, 404.
        if (! \App\Support\ProcessManagementAccess::proposalsQuery(Auth::user())->whereKey($proposal->id)->exists()) {
            abort(404);
        }

        // Check if proposal already has a funding - if so, prevent any edits
        $funding = Funding::where('proposal_id', $proposal->id)->first();
        if ($funding) {
            abort(403, 'Não é possível editar uma proposta que já tem financiamento.');
        }

        // Validate that the proposal is actually a funding proposal
        if ($proposal->business_sector_id != 2) {
            abort(404);
        }

        // Allow status changes from any status - removed restriction to enable workflow flexibility
        // Security is maintained through role-based access control above

        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'notes' => 'nullable|string',
            'number' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
            'deed_amount' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'deed_date' => [$this->validateApprovedStatus($request->input('new_status'), 'date')],
            'bank' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
        ]);

        $oldStatus = $proposal->status;
        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();

        // LF-100155 — everything that writes goes inside one transaction.
        // (LF-100157: validateApprovedStatus is now implicit, so the absent-key
        // case below is refused by validation; the transaction stays as the
        // safety net for anything else failing mid-write.)
        //
        // `deed_date` and `deed_amount` below are read straight out of
        // $validatedData, and the rules that are meant to require them are
        // closures. A closure rule is NOT implicit, so Laravel's
        // presentOrRuleIsImplicit() skips it entirely when the key is absent
        // from the request — an absent key reaches this code unvalidated. That
        // read sits AFTER $proposal->save(), so without a transaction a request
        // that dies there left the process on "Escriturado", with a history row
        // and no funding at all — and that status is what feeds the commission
        // engine and fundings:audit-producers.
        //
        // Guarding each read with `?? null` instead would be worse, not better:
        // it would turn a loud failure into a deed silently dated today
        // (Carbon::parse(null) === now()) for a null amount. The right shape is
        // to keep failing loudly and leave nothing behind.
        $funding = null;

        DB::transaction(function () use ($proposal, $newStatus, $validatedData, &$funding) {
            // LF-349: the number is assigned once and never changes. The form posts
            // it back on every submit (the field is read-only and pre-filled), and a
            // process that already carries a number has had it quoted to the client,
            // to the bank and on its documents — so an already-numbered process keeps
            // what it has, whatever the request says. Only a process that somehow
            // reached this screen without one is numbered here.
            if (!$proposal->number) {
                $proposal->number = !empty($validatedData['number'])
                    ? $validatedData['number']
                    : Proposal::generateNumber();
            }
            $proposal->proposal_status_id = $newStatus->id;
            $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                'proposal_status_id' => $newStatus->id,
                'user_id' => auth()->user()->id,
                'description' => \App\Services\WhatsAppConsentHistory::neutralise($validatedData['notes'] ?? null)
            ]));
            $proposal->save();

            if ($newStatus->slug == 'funding-deeded') {
                $funding = Funding::create([
                    // The process's own number, not the posted one: the financiamento
                    // and the processo must answer to the same reference (LF-349).
                    'number' => $proposal->number,
                    // Responsável → Criador, both gated on being able to earn. No
                    // confirmation dialog on this path (it is a single status change,
                    // not the financeira's bulk screen), so an unattributable process
                    // lands here silently and is picked up by fundings:audit-producers.
                    'user_id' => \App\Services\ProcessAssignmentService::fundingProducerId($proposal),
                    'deed_date' => Carbon::parse($validatedData['deed_date']),
                    'deed_amount' => $validatedData['deed_amount'],
                    'proposal_id'  => $proposal->id,
                ]);
            }
        });

        // Notifications are dispatched only once the transaction has committed.
        // EmailNotificationService::send() swallows every exception internally,
        // so it can never be the cause of a rollback — but sending from inside
        // the transaction would announce work that could still be undone.
        if ($funding) {
            // Send funding created notification
            try {
                \App\Services\EmailNotificationService::send('funding_created', [
                    'funding_number' => $validatedData['number'],
                    'deed_date' => $validatedData['deed_date'],
                    'deed_amount' => $validatedData['deed_amount'],
                    'proposal_id' => $proposal->id,
                ], $funding);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send funding created notification: ' . $e->getMessage());
            }
        }

        // Send proposal status changed notification
        try {
            $proposal->loadProposalDetails();
            $holders = $proposal->proposalDetails?->accountHolders;
            $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();
            $clientName = $firstHolder?->name;

            \App\Services\EmailNotificationService::send('proposal_status_changed', [
                'old_status' => $oldStatus ? $oldStatus->name : null,
                'new_status' => $newStatus->name,
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'notes' => $validatedData['notes'] ?? null,
                'client_name' => $clientName,
            ], $proposal);

            // Send approved/rejected specific notifications
            if (str_contains($newStatus->slug, 'approved')) {
                \App\Services\EmailNotificationService::send('proposal_approved', [
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'status' => $newStatus->name,
                    'notes' => $validatedData['notes'] ?? null,
                    'client_name' => $clientName,
                ], $proposal);
            } elseif (str_contains($newStatus->slug, 'rejected')) {
                \App\Services\EmailNotificationService::send('proposal_rejected', [
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'status' => $newStatus->name,
                    'notes' => $validatedData['notes'] ?? null,
                    'client_name' => $clientName,
                ], $proposal);
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send proposal status changed notification: ' . $e->getMessage());
        }

        return redirect()->intended(route('proposal.review'));
    }


    /**
     * Delete insurance proposal (CEO only)
     */
    public function deleteInsuranceProposal($id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Only CEO can delete
        if ($user_role !== 'CEO') {
            abort(403, 'Apenas o CEO pode eliminar propostas.');
        }

        try {
            DB::beginTransaction();

            $proposal = Proposal::findOrFail($id);

            // Validate that the proposal is actually an insurance proposal
            // (LF-100389: the one Proposal::isInsurance rule).
            if (! $proposal->isInsurance()) {
                abort(404, 'This is not an insurance proposal');
            }

            // Load proposal details (don't use with() as proposalDetails() can return null)
            $proposal->loadProposalDetails();
            $insuranceProposal = $proposal->proposalDetails;

            // Delete associated policy if exists (cascade)
            $policy = Policy::where('proposal_id', $proposal->id)->first();
            if ($policy) {
                // Delete policy payments
                try {
                    $paymentsRelation = $policy->payments();
                    if ($paymentsRelation !== null) {
                        $paymentsRelation->delete();
                    } else {
                        \App\Models\PolicyPayment::where('policy_id', $policy->id)->delete();
                    }
                } catch (\Exception $e) {
                    \App\Models\PolicyPayment::where('policy_id', $policy->id)->delete();
                }
                // Delete commission policies if they exist — excepto as de
                // meses pagos, que são o histórico do que foi pago (LF-100434).
                CommissionMonthLock::deleteOpenCommissionPolicies((string) $policy->number, ['entry' => 'ProposalsController::deleteInsuranceProposal', 'user_id' => $user->id]);
                $policy->delete();
            }

            // Delete all documents related to the proposal
            // LF-100657 (#66): mesma seleção do crédito (num seguro é só o proposal_id).
            // LF-100657: um ficheiro que o disco recusa apagar desfaz tudo.
            DocumentStorageService::deleteDocumentsOrFail(\App\Models\Document::ofProcess($proposal)->get());

            // Delete insurance proposal details and related data
            if ($insuranceProposal) {
                // Delete policyholder using relationship method
                try {
                    $policyHolderRelation = $insuranceProposal->policyHolder();
                    if ($policyHolderRelation !== null) {
                        $policyHolder = $policyHolderRelation->first();
                        if ($policyHolder) {
                            $policyHolder->delete();
                        }
                    }
                } catch (\Exception $e) {
                    // Ignore if relationship doesn't exist
                }

                // Delete insured people using relationship method
                try {
                    $insuredPeopleRelation = $insuranceProposal->insuredPeople();
                    if ($insuredPeopleRelation !== null) {
                        $insuredPeople = $insuredPeopleRelation->get();
                        if ($insuredPeople && $insuredPeople->count() > 0) {
                            foreach ($insuredPeople as $insuredPerson) {
                                $insuredPerson->delete();
                            }
                        }
                    }
                } catch (\Exception $e) {
                    // Ignore if relationship doesn't exist
                }

                // Delete insurance coverages (pivot table)
                try {
                    $insuranceProposal->insuranceCoverages()->detach();
                } catch (\Exception $e) {
                    // Ignore if relationship doesn't exist
                }

                // Delete insurance details (HealthHolpitalizationProposal, etc.)
                // insuranceDetails() can return null, so check first
                try {
                    $insuranceDetailsMethod = $insuranceProposal->insuranceDetails();
                    if ($insuranceDetailsMethod !== null) {
                        $insuranceDetails = $insuranceDetailsMethod->first();
                        if ($insuranceDetails) {
                            $insuranceDetails->delete();
                        }
                    }
                } catch (\Exception $e) {
                    // Ignore if relationship doesn't exist
                }

                // Delete insurance proposal
                $insuranceProposal->delete();
            }

            // LF-1113 fase 1b — consentimentos por pessoa e auditoria das correções.
            // Explícito: a dev tem tabelas MyISAM, onde o cascade é um no-op.
            DB::table('insurance_rgpd_consents')->where('proposal_id', $proposal->id)->delete();
            DB::table('insurance_person_edits')->where('proposal_id', $proposal->id)->delete();

            // Delete proposal status history
            ProposalStatusHistory::where('proposal_id', $proposal->id)->delete();

            // Delete the proposal
            $proposal->delete();

            DB::commit();

            Log::info('Insurance proposal deleted by CEO', [
                'proposal_id' => $id,
                'deleted_by' => $user->id,
            ]);

            if (request()->header('X-Inertia')) {
                return redirect()->route('proposal.review')->with('success', 'Proposta eliminada com sucesso.');
            }

            return response()->json([
                'success' => true,
                'message' => 'Insurance proposal deleted successfully',
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            // LF-100206: um id que não existe (ou que não é de seguros) é 404 para quem
            // pede JSON — o catch genérico abaixo transformava-o em HTTP 500.
            DB::rollBack();

            // Revisão E2: o ecrã de revisão apaga por Inertia, e um 404 é renderizado
            // como PÁGINA (Errors/Private404), o que trocava o ecrã todo e não corria
            // nem o onSuccess nem o onError. Para o Inertia vai-se para a lista com
            // a mensagem em pt-PT (o porquê de não ser back() está logo abaixo).
            if (request()->header('X-Inertia')) {
                // Revisão: back() NÃO serve aqui. O único chamador é a própria página
                // do registo, por isso voltar atrás é voltar ao detalhe do que acabou
                // de se tentar apagar — que faz findOrFail e devolve o Private404,
                // renderizado fora do middleware do Inertia e sem props (ver o
                // comentário no bootstrap/app.php): o aviso era consumido sem nunca
                // aparecer e o utilizador ficava num 404 mudo. Vai para a lista, como
                // o caminho de sucesso já fazia, e leva a mensagem no flash.
                return redirect()->route('proposal.review')
                    ->with('error', 'Esta proposta já não existe.')
                    ->withErrors(['message' => 'Esta proposta já não existe.', 'error' => 'Esta proposta já não existe.']);
            }

            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error deleting insurance proposal: ' . $e->getMessage(), [
                'proposal_id' => $id,
                'user_id' => $user->id,
            ]);

            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Erro ao eliminar proposta: ' . $e->getMessage()]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete insurance proposal: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete funding proposal (CEO only)
     */
    public function deleteFundingProposal($id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Only CEO can delete
        if ($user_role !== 'CEO') {
            abort(403, 'Apenas o CEO pode eliminar propostas.');
        }

        return \App\Models\EmailAiSummary::withProcessLocks([(int) $id], function () use ($id, $user) {
            $started = false;
            try {
                $proposal = Proposal::findOrFail($id);

                // Validate that the proposal is actually a funding proposal
                if (! $proposal->isCredit()) {
                    abort(404, 'This is not a funding proposal');
                }

                // Withdrawal callbacks must commit before opening a new erasure lifecycle.
                \App\Services\RgpdConsentWithdrawalService::reconcileWithdrawal((int) $proposal->id);
                \App\Models\EmailAiSummary::purgeProposal((int) $proposal->id);
                DB::beginTransaction();
                $started = true;
                $erasure = \App\Services\ProcessErasureService::collectFor((int) $proposal->id);

                // Load proposal details (don't use with() as proposalDetails() can return null)
                $proposal->loadProposalDetails();
                $fundingProposal = $proposal->proposalDetails;

                // Delete associated funding if exists (cascade)
                $funding = Funding::where('proposal_id', $proposal->id)->first();
                if ($funding) {
                    $funding->delete();
                }

                // Delete all documents related to the proposal
                // LF-100657 (#66): também os ligados só a um titular deste processo.
                // LF-100657: um ficheiro que o disco recusa apagar desfaz tudo.
                DocumentStorageService::deleteDocumentsOrFail(\App\Models\Document::ofProcess($proposal)->get());

                // Delete funding proposal details and related data
                if ($fundingProposal) {
                    // Delete account holders
                    if ($fundingProposal->accountHolders) {
                        foreach ($fundingProposal->accountHolders as $accountHolder) {
                            $accountHolder->delete();
                        }
                    }

                    // Delete funding proposal
                    $fundingProposal->delete();
                }

                // Delete process notes
                \App\Models\ProcessNote::where('proposal_id', $proposal->id)->delete();

                // Delete simulation maps
                \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)->delete();

                // Delete proposal status history
                ProposalStatusHistory::where('proposal_id', $proposal->id)->delete();

                // A conversa WhatsApp (linhas e, depois do commit, os ficheiros)
                // sai com o processo: Proposal::deleting → WhatsAppLedgerCleanup.

                // The process emails (LF-100372): no foreign key either.
                \App\Services\ProcessEmail\AttachmentStore::deleteRowsFor((int) $proposal->id);
                // Os emails ao cliente (LF-1459): também sem chave estrangeira.
                \App\Services\ProcessClientEmailService::deleteRowsFor((int) $proposal->id);

                // Log de emails, consentimentos RGPD, FINEs, relatórios, bancos (LF-100163,
                // LF-100405): sem FK que apague em MyISAM. Ids e caminhos das FINEs lidos
                // ANTES do delete do processo (com FKs ligadas ele anula/apaga as ligações);
                // as linhas saem DEPOIS dele, para que um erro nele não deixe o processo
                // reposto mas sem os seus dados.
                // Delete the proposal
                $proposal->delete();

                \App\Services\ProcessErasureService::deleteRowsFor($erasure);

                DB::commit();

                // Os ficheiros da conversa (LF-100371) saem depois do commit pelo
                // Proposal::deleting (WhatsAppLedgerCleanup).
                \App\Services\ProcessEmail\AttachmentStore::purgeFilesFor((int) $proposal->id);
                \App\Services\ProcessClientEmailService::deleteFilesFor((int) $proposal->id);
                \App\Services\ProcessErasureService::deleteFolderFor((int) $proposal->id, $erasure);

                Log::info('Funding proposal deleted by CEO', [
                    'proposal_id' => $id,
                    'deleted_by' => $user->id,
                ]);

                if (request()->header('X-Inertia')) {
                    return redirect()->route('proposal.review')->with('success', 'Proposta eliminada com sucesso.');
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Funding proposal deleted successfully',
                ]);

            } catch (\Exception $e) {
                if ($started) {
                    DB::rollBack();
                }
                Log::error('Error deleting funding proposal', [
                    'exception' => $e::class,
                    'proposal_id' => $id,
                    'user_id' => $user->id,
                ]);

                $fileRefused = $e instanceof \App\Exceptions\DocumentFileNotDeletedException;

                if (request()->header('X-Inertia')) {
                    return redirect()->back()->withErrors(['error' => $fileRefused ? $e->getMessage() : 'Erro ao eliminar proposta. Tenta novamente.']);
                }

                return response()->json([
                    'success' => false,
                    'message' => $fileRefused ? $e->getMessage() : 'Failed to delete funding proposal. Please retry.',
                ], 500);
            }
        });
    }

    /**
     * Generate placeholder CC documents for all people in a mock proposal
     */
    private function generateMockCCDocuments(array $mockProposal, string $proposalId): array
    {
        $ccDocuments = [];
        $proposalDetails = $mockProposal['proposal_details'] ?? [];
        $isPolicyholderFirstInsured = $proposalDetails['policyholder_first_insured'] ?? false;

        // Get policyholder if exists and is not the first insured person
        if (!$isPolicyholderFirstInsured) {
            $policyholder = $proposalDetails['policyholder'] ?? null;
            if ($policyholder && isset($policyholder['name'])) {
                $ccDocuments[] = [
                    'titular_name' => $policyholder['name'],
                    'titular_type' => 'policyholder',
                    'documents' => [
                        [
                            'id' => 'mock_cc_' . $proposalId . '_policyholder_front',
                            'name' => 'Cartão de Cidadão - Frente (Modo de Treino).pdf',
                            'size' => 1024,
                            'cc_side' => 'front',
                            'document_side' => 'front',
                            'identity_document_type' => 'cc',
                            'view_url' => route('documents.cc.view', ['id' => 'mock_cc_' . $proposalId . '_policyholder_front']),
                            'download_url' => route('documents.cc.download', ['id' => 'mock_cc_' . $proposalId . '_policyholder_front']),
                            'is_mock' => true,
                        ],
                        [
                            'id' => 'mock_cc_' . $proposalId . '_policyholder_back',
                            'name' => 'Cartão de Cidadão - Verso (Modo de Treino).pdf',
                            'size' => 1024,
                            'cc_side' => 'back',
                            'document_side' => 'back',
                            'identity_document_type' => 'cc',
                            'view_url' => route('documents.cc.view', ['id' => 'mock_cc_' . $proposalId . '_policyholder_back']),
                            'download_url' => route('documents.cc.download', ['id' => 'mock_cc_' . $proposalId . '_policyholder_back']),
                            'is_mock' => true,
                        ],
                    ],
                ];
            }
        }

        // Get insured people
        $insuredPeople = $proposalDetails['insured_people'] ?? [];
        foreach ($insuredPeople as $index => $insuredPerson) {
            if (isset($insuredPerson['name'])) {
                // If policyholder is first insured, treat first insured person as policyholder
                $titularType = ($isPolicyholderFirstInsured && $index === 0) ? 'policyholder' : 'insured_person';

                $ccDocuments[] = [
                    'titular_name' => $insuredPerson['name'],
                    'titular_type' => $titularType,
                    'documents' => [
                        [
                            'id' => 'mock_cc_' . $proposalId . '_insured_' . $index . '_front',
                            'name' => 'Cartão de Cidadão - Frente (Modo de Treino).pdf',
                            'size' => 1024,
                            'cc_side' => 'front',
                            'document_side' => 'front',
                            'identity_document_type' => 'cc',
                            'view_url' => route('documents.cc.view', ['id' => 'mock_cc_' . $proposalId . '_insured_' . $index . '_front']),
                            'download_url' => route('documents.cc.download', ['id' => 'mock_cc_' . $proposalId . '_insured_' . $index . '_front']),
                            'is_mock' => true,
                        ],
                        [
                            'id' => 'mock_cc_' . $proposalId . '_insured_' . $index . '_back',
                            'name' => 'Cartão de Cidadão - Verso (Modo de Treino).pdf',
                            'size' => 1024,
                            'cc_side' => 'back',
                            'document_side' => 'back',
                            'identity_document_type' => 'cc',
                            'view_url' => route('documents.cc.view', ['id' => 'mock_cc_' . $proposalId . '_insured_' . $index . '_back']),
                            'download_url' => route('documents.cc.download', ['id' => 'mock_cc_' . $proposalId . '_insured_' . $index . '_back']),
                            'is_mock' => true,
                        ],
                    ],
                ];
            }
        }

        return $ccDocuments;
    }

    /**
     * Update insurance proposal assignment (reassign to another user)
     * Only coordinators/directors can reassign proposals
     */
    public function updateAssignment(Request $request, $id)
    {
        $user = Auth::user();

        // Check permission using service
        if (!ProcessAssignmentService::canReassign($user)) {
            abort(403, 'Não tem permissão para reatribuir propostas.');
        }

        $validated = $request->validate([
            'assigned_id' => 'required|exists:users,id',
        ]);

        // Only insurance proposals (business_sector_id = 1)
        $proposal = Proposal::where('business_sector_id', 1)->findOrFail($id);

        // LF-100264 — reassigning is an EDIT: the proposal itself has to be in
        // the editor's team (getTeamMembers), not just the new assignee.
        if (!ProcessAssignmentService::canReassignProposal($user, $proposal)) {
            abort(403, 'Não pode reatribuir esta proposta.');
        }

        // Check if already assigned to the same user (only if already assigned)
        $currentAssignedId = $proposal->assigned_id;
        if ($currentAssignedId && ProcessAssignmentService::isSameAssignment($currentAssignedId, (int) $validated['assigned_id'])) {
            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('info', 'A proposta já está atribuída a este utilizador');
            }
            return response()->json([
                'success' => true,
                'message' => 'Proposal is already assigned to this user',
            ]);
        }

        // Re-validate assignee is still valid (fixes race condition)
        if (!ProcessAssignmentService::isValidAssignee($user, (int) $validated['assigned_id'])) {
            abort(403, 'Não pode atribuir a este utilizador.');
        }

        // Update the assigned_id and track assignment timestamp (creator_id stays as original submitter)
        $proposal->assigned_id = $validated['assigned_id'];
        $proposal->assigned_at = now();
        $proposal->save();

        // Log reassignment in status history
        $previousName = $currentAssignedId
            ? User::find($currentAssignedId)?->name
            : $proposal->creator?->name;
        $newName = User::find($validated['assigned_id'])?->name;

        $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
            'proposal_status_id' => $proposal->proposal_status_id,
            'user_id' => $user->id,
            'description' => "Proposta reatribuída de {$previousName} para {$newName}",
        ]));

        // Notify the new responsible + CEO + their direct supervisor (best-effort,
        // excludes whoever performed the assignment).
        try {
            $detailUrl = null;
            try {
                $detailUrl = route('proposal.review-insurance-specific', ['id' => $proposal->id]);
            } catch (\Throwable $e) {
            }

            \App\Services\EmailNotificationService::send('proposal_assigned', [
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'client_name' => $proposal->proposalDetails?->policyholder?->name,
                'assigned_to_name' => $newName,
                'assigned_by_name' => $user->name,
                'detail_url' => $detailUrl,
            ], $proposal, null, $user->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send proposal assigned notification: ' . $e->getMessage());
        }

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back()->with('success', 'Proposta reatribuída com sucesso');
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'message' => 'Proposal reassigned successfully',
        ]);
    }

    /**
     * Enrich mock proposal_details with payment_splitting, iban, start_date, notes,
     * insurance_details and insurance_coverages so the review page shows all submitted data.
     */
    private function enrichMockProposalDetailsForReview(array $proposalDetails): array
    {
        $insuranceTypeId = (int) ($proposalDetails['insurance_type_id'] ?? 0);
        $step = null;
        if ($insuranceTypeId === 1 && isset($proposalDetails['health_data'])) {
            $step = $proposalDetails['health_data'];
        } elseif ($insuranceTypeId === 2 && isset($proposalDetails['home_life_data'])) {
            $step = $proposalDetails['home_life_data'];
        } elseif ($insuranceTypeId === 3 && isset($proposalDetails['personal_accidents_data'])) {
            $step = $proposalDetails['personal_accidents_data'];
        } elseif ($insuranceTypeId === 4 && isset($proposalDetails['full_life_data'])) {
            $step = $proposalDetails['full_life_data'];
        }

        if ($step) {
            // payment_splitting
            $paymentSplittingId = $step['payment_splitting'] ?? null;
            if ($paymentSplittingId) {
                $ps = PaymentSplitting::find($paymentSplittingId);
                $proposalDetails['payment_splitting'] = $ps ? ['id' => $ps->id, 'name' => $ps->name] : null;
            }
            // iban, start_date, notes
            $proposalDetails['iban'] = $step['iban'] ?? null;
            $proposalDetails['start_date'] = $step['start_date'] ?? null;
            $proposalDetails['notes'] = $step['notes'] ?? null;

            // insurance_coverages
            $selectedCoverageIds = $step['selected_coverages'] ?? [];
            if (!empty($selectedCoverageIds)) {
                $coverages = InsuranceCoverage::whereIn('id', $selectedCoverageIds)->get();
                $proposalDetails['insurance_coverages'] = $coverages->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()->all();
            } else {
                $proposalDetails['insurance_coverages'] = [];
            }

            // insurance_details (type-specific for modal "Ver mais")
            $insuranceDetails = [];
            if ($insuranceTypeId === 2) {
                // Home Life: type, loan_deadline, credit_amount, creditor_bank, credits_number, policies_number
                $typeId = $step['type'] ?? null;
                if ($typeId) {
                    $type = HomeLifeInsuranceType::find($typeId);
                    $insuranceDetails['type'] = $type ? ['id' => $type->id, 'name' => $type->name] : null;
                }
                $insuranceDetails['loan_deadline'] = $step['loan_deadline'] ?? null;
                $insuranceDetails['credit_amount'] = $step['credit_amount'] ?? null;
                $insuranceDetails['creditor_bank'] = $step['creditor_bank'] ?? null;
                $insuranceDetails['credits_number'] = $step['credits_number'] ?? null;
                $insuranceDetails['policies_number'] = $step['policies_number'] ?? null;
            } elseif ($insuranceTypeId === 1) {
                // Health: plan
                $planId = $step['coverages_plan'] ?? null;
                if ($planId) {
                    $plan = InsurancePlan::find($planId);
                    $insuranceDetails['plan'] = $plan ? ['id' => $plan->id, 'name' => $plan->name] : null;
                }
            } elseif ($insuranceTypeId === 3) {
                // Personal Accidents: plan, risk
                $planId = $step['coverages_plan'] ?? null;
                if ($planId) {
                    $plan = InsurancePlan::find($planId);
                    $insuranceDetails['plan'] = $plan ? ['id' => $plan->id, 'name' => $plan->name] : null;
                }
                $riskId = $step['risk'] ?? null;
                if ($riskId) {
                    $risk = InsuranceRisk::find($riskId);
                    $insuranceDetails['risk'] = $risk ? ['id' => $risk->id, 'name' => $risk->name] : null;
                }
            } elseif ($insuranceTypeId === 4) {
                // Full Life (Vida Pleno): capital seguro (insured_amount)
                $insuranceDetails['insured_amount'] = $step['insured_amount'] ?? null;
            }
            $proposalDetails['insurance_details'] = $insuranceDetails;
        }

        return $proposalDetails;
    }

    /**
     * Read-only detail page for imported policies (no proposal).
     */
    /** Roles that may open a policy's detail page (LF-1374 added NationalCoordinator). */
    public const POLICY_VIEW_ROLES = ['CEO', 'Coordinator', 'NationalCoordinator', 'AdministrativeCoordinator', 'FinancialDirector', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector'];

    /**
     * Why $user may not open $policy's detail page: [status, message], or null
     * when they may. One rule for the page and for whatever hangs off it (the
     * team WhatsApp conversation, LF-100389), so the two can never diverge.
     * Same order and codes as reviewPolicy always had.
     */
    public static function policyViewDenial(User $user, Policy $policy): ?array
    {
        $user_role = $user->getRoleNames()->first();

        if (! in_array($user_role, self::POLICY_VIEW_ROLES, true)) {
            return [404, ''];
        }

        // Consultant can only view their own policies
        if ($user_role == 'Consultant' && $policy->user_id != $user->id) {
            return [403, 'Só pode ver as suas próprias apólices.'];
        }

        // LF-100341 — um coordenador não abre uma apólice da produção pessoal
        // do CEO (ProductionScope), nem digitando o id.
        if (! \App\Support\ProductionScope::viewerMaySee($user, $policy->user_id !== null ? (int) $policy->user_id : null)) {
            return [404, ''];
        }

        // DE and DDJ can view their own and team's policies
        if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector'])) {
            $teamMemberIds = $user->getTeamViewScope()->pluck('id')->toArray();
            $teamMemberIds[] = $user->id;

            if (! in_array($policy->user_id, $teamMemberIds)) {
                return [403, 'Só pode ver apólices da sua equipa.'];
            }
        }

        return null;
    }

    /**
     * Whether $user sees the CLIENT of $policy (name, NIF) on its page: a
     * coordinator does not, unless they own the policy (LF-1374 / LF-100353).
     */
    public static function policyShowsClientTo(User $user, Policy $policy): bool
    {
        return ! self::anonymisesClientData($user->getRoleNames()->first())
            || ClientContactVisibility::ownsClient($user, $policy->user_id);
    }

    public function reviewPolicy($id): Response
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // LF-1374 — NationalCoordinator alongside Coordinator: the C's tab of
        // the national dashboard links here for every policy in the network.
        if (!in_array($user_role, self::POLICY_VIEW_ROLES, true)) {
            abort(404);
        }

        $policy = Policy::with(['policyStatus', 'insuranceType', 'user.roles', 'paymentSplitting', 'priceHistory'])->findOrFail($id);

        if ($denial = self::policyViewDenial($user, $policy)) {
            abort($denial[0], $denial[1]);
        }

        $numberHistory = \Illuminate\Support\Facades\DB::table('policy_number_changes as pnc')
            ->leftJoin('users as u', 'u.id', '=', 'pnc.changed_by_user_id')
            ->where('pnc.policy_id', $id)
            ->orderByDesc('pnc.id')
            ->get(['pnc.old_number', 'pnc.new_number', 'pnc.reason', 'pnc.created_at', 'u.name as changed_by']);

        // LF-1374 — same privacy as the insurance-proposal detail: a coordinator
        // sees the policy's state, never the client. The page never printed
        // holder_name, but the model is serialised whole ($guarded = [], no
        // $hidden), so the name and the NIF were in the payload of every policy
        // in the network. Strip them from the array that is sent.
        $isCoordinator = self::anonymisesClientData($user_role);
        $policyPayload = $policy->toArray();
        // LF-100916 — the page shows the agent's name, work email and agent code.
        $policyPayload['user'] = self::userForProps($policy->user, ['email', 'agent_code']);
        // LF-100353 — the coordinator who OWNS the policy keeps their client
        // (the same owner rule as the at-risk list and its bell); the contact
        // below still follows ClientContactVisibility::allows(), unchanged.
        if ($isCoordinator && ! ClientContactVisibility::ownsClient($user, $policy->user_id)) {
            $policyPayload = self::withoutClientIdentity($policyPayload);
        }

        // LF-100239 / LF-100307 — o contacto do cliente aparece nos Detalhes da
        // Apólice só quando há razão para ligar: atraso de pagamento, em
        // anulação, recibo anulado (fica para sempre) ou apólice anulada. Em
        // cobrança ou em dia não aparece — para não servir de atalho a
        // transferências de mediação/carteira. A regra é a mesma das listas
        // (ClientContactVisibility): CEO/DF/Coordenadora Administrativa veem
        // sempre, um Coordenador nunca. Sem ficha in-app com telefone, mostra
        // «Sem contacto registado».
        $clientContact = null;
        $showsContact = \App\Services\Reminders\ClientContactVisibility::for([$policy->id], [$policy->number])
            ->allows($user, $policy->id, $policy->number);
        if ($showsContact && ! $isCoordinator) {
            // A coluna é taxpayer_number: `$policy->nif` não existe e vinha
            // sempre null, pelo que o NIF nunca era usado na procura.
            $phone = \App\Services\Reminders\ClientContactResolver::for([$policy->taxpayer_number], [$policy->id])
                ->contact($policy->taxpayer_number, $policy->id, null)['phone'];
            $clientContact = $phone ?: 'Sem contacto registado';
        }

        return Inertia::render('Proposal/ReviewPolicy', [
            // LF-1140 — the receipts Real Vida still has open on this policy,
            // each with its Multibanco reference (null = «sem referência MB»).
            // Behind the same guards as the page itself: whoever may open the
            // policy sees its receipts; nobody else reaches this line.
            'mbReceipts' => \App\Support\PolicyMbReceipts::for($policy->id),
            'policy' => $policyPayload,
            'userRole' => $user_role,
            'isCoordinator' => $isCoordinator,
            'numberHistory' => $numberHistory,
            // null quando não há razão para ligar (ou para Coordenadores):
            // o campo nem aparece na página.
            'clientContact' => $clientContact,
            // LF-100389 — conversa WhatsApp da equipa de Seguros (null com a
            // flag desligada ou para quem não vê o cliente desta apólice).
            'teamWhatsApp' => \App\Services\TeamWhatsApp\TeamWhatsApp::panelForPolicy($user, $policy),
            // LF-1773 — the client's contact authorisation (null for who does
            // not see the client, or a policy with no in-app policyholder).
            'contactConsent' => self::policyContactConsent($user, $policy),
            // LF-100389 (UX U18): «Ver proposta Nº …», only to whom may open it.
            'proposalLink' => self::policyProposalLink($user, $policy),
        ]);
    }

    /** The policy's insurance proposal, when this user may open its page. */
    private static function policyProposalLink(User $user, Policy $policy): ?array
    {
        $proposal = $policy->proposal_id ? Proposal::query()->whereKey($policy->proposal_id)->insurance()->first() : null;
        if ($proposal === null || \App\Support\InsuranceProposalViewAccess::refusal($user, $proposal) !== null) {
            return null;
        }

        return [
            'url' => route('proposal.review-insurance-specific', ['id' => $proposal->id]),
            'label' => 'Ver proposta ' . ($proposal->number ?: 'Nº ' . $proposal->id),
        ];
    }

    private static function policyContactConsent(User $user, Policy $policy): ?array
    {
        if (! \App\Models\ClientContactConsent::insuranceEnabled()
            || ! \App\Services\TeamWhatsApp\TeamWhatsApp::policyVisibleTo($user, $policy)) {
            return null;
        }
        $holder = \App\Models\Policyholder::forPolicy($policy);
        if ($holder === null) {
            return null;
        }

        return \App\Support\ContactConsentSummary::for(
            $holder,
            \App\Services\TeamWhatsApp\TeamWhatsApp::policyWritableBy($user, $policy),
            route('proposal.policy-contact-consent', ['id' => $policy->id]),
        );
    }

    /**
     * Cancel an insurance proposal (before it becomes a policy).
     * Only AdministrativeCoordinator and CEO can cancel.
     */
    public function cancelInsuranceProposal(Request $request, $id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        if (!in_array($user_role, ['AdministrativeCoordinator', 'CEO'])) {
            abort(403, 'Apenas os Coordenadores Administrativos e o CEO podem cancelar propostas.');
        }

        $proposal = Proposal::findOrFail($id);

        if ($proposal->business_sector_id != 1) {
            abort(404, 'This is not an insurance proposal');
        }

        // Cannot cancel if a policy already exists — use policy cancel instead
        if (\App\Models\Policy::where('proposal_id', $proposal->id)->exists()) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Esta proposta já tem uma apólice associada. Cancele a apólice em vez da proposta.']);
            }
            return response()->json(['success' => false, 'message' => 'Proposal already has a policy. Cancel the policy instead.'], 400);
        }

        $cancelledStatus = ProposalStatus::where('slug', 'insurance-cancelled')->first();
        if (!$cancelledStatus) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Estado "Cancelada" não encontrado. Por favor contacte o administrador.']);
            }
            return response()->json(['success' => false, 'message' => 'Cancelled status not found.'], 500);
        }

        // Guard: already cancelled
        if ($proposal->proposal_status_id === $cancelledStatus->id) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Esta proposta já se encontra cancelada.']);
            }
            return response()->json(['success' => false, 'message' => 'Proposal is already cancelled.'], 400);
        }

        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        // Capture old status name before the FK is changed — lazy-loading after save returns the new status
        $oldStatusName = $proposal->status?->name ?? 'N/A';

        try {
            DB::beginTransaction();

            $proposal->proposal_status_id = $cancelledStatus->id;
            $proposal->save();

            $description = !empty($validated['notes']) ? $validated['notes'] : 'Proposta cancelada.';

            $proposal->proposalStatusHistory()->save(
                \App\Models\ProposalStatusHistory::make([
                    'proposal_status_id' => $cancelledStatus->id,
                    'user_id'            => $user->id,
                    'description'        => $description,
                ])
            );

            DB::commit();

            Log::info('Insurance proposal cancelled', [
                'proposal_id' => $id,
                'cancelled_by' => $user->id,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error cancelling insurance proposal: ' . $e->getMessage(), [
                'proposal_id' => $id,
                'user_id'     => $user->id,
            ]);
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Erro ao cancelar proposta. Por favor tente novamente.']);
            }
            return response()->json(['success' => false, 'message' => 'Error cancelling proposal.'], 500);
        }

        // Best-effort email
        try {
            \App\Services\EmailNotificationService::send(
                'proposal_status_changed',
                [
                    'old_status' => $oldStatusName,
                    'new_status' => $cancelledStatus->name,
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                ],
                $proposal,
                null,
                $user->id
            );
        } catch (\Exception $e) {
            Log::warning('Failed to send proposal cancelled email: ' . $e->getMessage());
        }

        if (request()->header('X-Inertia')) {
            return redirect()->back()->with('success', 'Proposta cancelada com sucesso.');
        }

        return response()->json(['success' => true, 'message' => 'Proposal cancelled successfully.']);
    }

    /**
     * Reactivate a previously cancelled insurance proposal.
     * Only AdministrativeCoordinator and CEO can reactivate.
     */
    /**
     * One identity document of the insurance review page. LF-1773 (W2): a
     * document purged by the RGPD erasure or a contested CC reading has no
     * file left — it travels as removed (date only), never with its size or
     * view/download links.
     *
     * @return array<string, mixed>
     */
    /** dd/mm/aaaa of a purge (documents.purged_at has no cast), or null. */
    private static function purgedOn($purgedAt): ?string
    {
        return $purgedAt === null ? null : \Carbon\Carbon::parse($purgedAt)->timezone('Europe/Lisbon')->format('d/m/Y');
    }

    /**
     * LF-101110: one insurance person's identity documents for the review page's edit view.
     * The main slot (front/back) holds the person's non-CC document (passport, título de
     * residência, other) when there is one, else the CC as before. A CC uploaded next to a
     * non-CC document comes in `cc` (front/back), so both stay visible as what they are
     * instead of the CC taking the passport's slot or the passport sitting in «Frente do CC».
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\Document>  $docs  live rows first
     * @return array{identity_document_type: string, front: ?array, back: ?array, cc: ?array}
     */
    private static function insuranceTitularDocuments(\Illuminate\Support\Collection $docs): array
    {
        $isCc = fn ($doc) => ($doc->identity_document_type ?? 'cc') === 'cc';
        $onSide = fn (string $side) => fn ($doc) => $doc->cc_side === $side || $doc->document_side === $side;
        $payload = fn ($doc) => $doc ? self::insuranceCcDocPayload($doc) : null;

        $other = $docs->first(fn ($doc) => ! $isCc($doc));
        $ccDocs = $docs->filter($isCc);
        $ccFront = $ccDocs->first($onSide('front'));
        $ccBack = $ccDocs->first($onSide('back'));

        if ($other) {
            return [
                'identity_document_type' => $other->identity_document_type,
                'front' => $payload($other),
                'back' => null,
                'cc' => ($ccFront || $ccBack) ? ['front' => $payload($ccFront), 'back' => $payload($ccBack)] : null,
            ];
        }

        return [
            'identity_document_type' => 'cc',
            // A legacy CC stored as a single file still shows in the front slot.
            'front' => $payload($ccFront ?? $ccDocs->first($onSide('single'))),
            'back' => $payload($ccBack),
            'cc' => null,
        ];
    }

    private static function insuranceCcDocPayload(\App\Models\Document $doc): array
    {
        if ($doc->purged_at !== null) {
            return ['id' => $doc->id, 'purged' => self::purgedOn($doc->purged_at)];
        }

        return [
            'id' => $doc->id,
            'name' => $doc->name,
            'size' => $doc->size,
            'view_url' => route('documents.cc.view', $doc->id),
            'download_url' => route('documents.cc.download', $doc->id),
            // U1: the team's new copy after the person contested the emission reading.
            'tag' => self::uploadedAfterContest($doc) ? 'Carregado depois da contestação' : null,
        ];
    }

    private static function uploadedAfterContest(\App\Models\Document $doc): bool
    {
        $consent = \App\Models\InsuranceRgpdConsent::where('proposal_id', $doc->proposal_id)->whereNotNull('emission_cc_read_contested_at')
            ->where(fn ($q) => $doc->policyholder_id ? $q->where('policyholder_id', $doc->policyholder_id) : $q->where('insured_person_id', $doc->insured_person_id))
            ->first();
        if ($consent === null) {
            return false;
        }
        // A contested copy a disk has not let go of yet is not a new upload.
        foreach ($consent->contested_cc_copies['pending'] ?? [] as $copy) {
            if ((int) $copy['id'] === (int) $doc->id && $copy['path'] === $doc->path) {
                return false;
            }
        }

        return \Carbon\Carbon::parse($doc->updated_at ?? $doc->created_at)->gte($consent->emission_cc_read_contested_at);
    }

    /**
     * LF-1773 — the proposal was cancelled by an RGPD refusal whose erasure is
     * pending or done: the refusal answer for the review page and the
     * reactivation, or null when nothing blocks.
     */
    private function rgpdRefusalBlocks(Proposal $proposal, string $prefix)
    {
        if (! \App\Services\Insurance\InsuranceRgpdErasure::pending($proposal) && ! \App\Services\Insurance\InsuranceRgpdErasure::erased($proposal)) {
            return null;
        }
        $refused = \App\Models\InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('rejected_at')->orderBy('rejected_at')->first();
        $message = $prefix.': '.($refused ? \App\Models\InsuranceRgpdConsent::roleOf($proposal, $refused) : 'uma pessoa').' recusou o consentimento RGPD.';
        if (request()->header('X-Inertia')) {
            return redirect()->back()->withErrors(['error' => $message]);
        }

        return response()->json(['success' => false, 'message' => $message], 422);
    }

    public function reactivateInsuranceProposal(Request $request, $id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        if (!in_array($user_role, ['AdministrativeCoordinator', 'CEO'])) {
            abort(403, 'Apenas os Coordenadores Administrativos e o CEO podem reativar propostas.');
        }

        $proposal = Proposal::findOrFail($id);

        if ($proposal->business_sector_id != 1) {
            abort(404, 'This is not an insurance proposal');
        }

        if (\App\Models\Policy::where('proposal_id', $proposal->id)->exists()) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Esta proposta já tem uma apólice associada.']);
            }
            return response()->json(['success' => false, 'message' => 'Proposal already has a policy.'], 400);
        }

        // LF-1773 (review F6): cancelled by an RGPD refusal — erased or about to be.
        if ($refusal = $this->rgpdRefusalBlocks($proposal, 'Não é possível reativar')) {
            return $refusal;
        }

        $cancelledStatus = ProposalStatus::where('slug', 'insurance-cancelled')->first();
        if (!$cancelledStatus) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Estado "Cancelada" não encontrado.']);
            }
            return response()->json(['success' => false, 'message' => 'Cancelled status not found.'], 500);
        }

        // Guard: must be currently cancelled
        if ($proposal->proposal_status_id !== $cancelledStatus->id) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Esta proposta não está cancelada.']);
            }
            return response()->json(['success' => false, 'message' => 'Proposal is not cancelled.'], 400);
        }

        // Find the last status before the cancellation
        $previousHistory = $proposal->proposalStatusHistory()
            ->where('proposal_status_id', '!=', $cancelledStatus->id)
            ->orderByDesc('created_at')
            ->first();

        $fallbackStatus = ProposalStatus::where('slug', 'insurance-pending-validation')->first();
        $restoreStatusId = $previousHistory
            ? $previousHistory->proposal_status_id
            : ($fallbackStatus ? $fallbackStatus->id : null);

        if (!$restoreStatusId || $restoreStatusId === $cancelledStatus->id) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Não foi possível determinar o estado anterior da proposta. Por favor contacte o administrador.']);
            }
            return response()->json(['success' => false, 'message' => 'Could not determine previous status to restore.'], 500);
        }

        try {
            DB::beginTransaction();

            $proposal->proposal_status_id = $restoreStatusId;
            $proposal->save();

            $proposal->proposalStatusHistory()->save(
                \App\Models\ProposalStatusHistory::make([
                    'proposal_status_id' => $restoreStatusId,
                    'user_id'            => $user->id,
                    'description'        => 'Proposta reativada.',
                ])
            );

            DB::commit();

            Log::info('Insurance proposal reactivated', [
                'proposal_id'       => $id,
                'reactivated_by'    => $user->id,
                'restored_status_id' => $restoreStatusId,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error reactivating insurance proposal: ' . $e->getMessage(), [
                'proposal_id' => $id,
                'user_id'     => $user->id,
            ]);
            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Erro ao reativar proposta. Por favor tente novamente.']);
            }
            return response()->json(['success' => false, 'message' => 'Error reactivating proposal.'], 500);
        }

        // Best-effort email
        try {
            $restoredStatus = ProposalStatus::find($restoreStatusId);
            \App\Services\EmailNotificationService::send(
                'proposal_status_changed',
                [
                    'old_status' => $cancelledStatus->name,
                    'new_status' => $restoredStatus?->name ?? 'N/A',
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                ],
                $proposal,
                null,
                $user->id
            );
        } catch (\Exception $e) {
            Log::warning('Failed to send proposal reactivated email: ' . $e->getMessage());
        }

        if (request()->header('X-Inertia')) {
            return redirect()->back()->with('success', 'Proposta reativada com sucesso.');
        }

        return response()->json(['success' => true, 'message' => 'Proposal reactivated successfully.']);
    }
}



import React, { useState, useEffect, useRef } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import SearchInput from "@/Components/SearchInput";
import EntityDisplay from "@/Components/EntityDisplay";
import SimpleDropdown from "@/Components/SimpleDropdown";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import { Link } from "@inertiajs/react";
import { format } from "date-fns";
import { IoMdArrowDropdown } from "react-icons/io";

// View Mode Dropdown Component
function ViewModeDropdown({ currentMode, onModeChange }) {
    const [isOpen, setIsOpen] = useState(false);
    const dropdownRef = useRef(null);

    const options = [
        { id: "all", name: "Todos" },
        { id: "proposals", name: "Apenas Propostas" },
        { id: "policies", name: "Apenas Apólices" },
    ];

    const currentOption = options.find((opt) => opt.id === currentMode) || options[0];

    useEffect(() => {
        const handleClickOutside = (event) => {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener("mousedown", handleClickOutside);
        return () => {
            document.removeEventListener("mousedown", handleClickOutside);
        };
    }, []);

    return (
        <div className="relative" ref={dropdownRef}>
            <button
                onClick={() => setIsOpen(!isOpen)}
                className="inline-flex items-center bg-white rounded-lg px-4 py-2 uppercase text-black"
            >
                {currentOption.name}
                <IoMdArrowDropdown className="ml-2 text-primary" />
            </button>

            {isOpen && (
                <div className="absolute z-50 mt-2 rounded-md shadow-lg w-48 py-1 bg-white">
                    <div className="py-1">
                        {options.map((option) => (
                            <button
                                key={option.id}
                                onClick={() => {
                                    onModeChange(option.id);
                                    setIsOpen(false);
                                }}
                                className={`block w-full px-4 py-2 text-start text-sm leading-5 transition duration-150 ease-in-out uppercase hover:bg-gray-100 focus:outline-none focus:bg-gray-100 ${
                                    currentMode === option.id ? "text-primary" : "text-black"
                                }`}
                            >
                                {option.name}
                            </button>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}

export default function ReviewProposals({
    auth,
    proposals = [],
    policies = [],
    businessSector,
    statuses = [],
    users = [],
    policyStatuses = [],
    selectedStatusId,
    selectedUserId,
    selectedPolicyStatusId,
    startDate,
    endDate,
    userRole,
}) {
    const title = businessSector?.slug === "insurances" ? "Produção" : "Revisão de<br>Financiamentos";

    const [viewMode, setViewMode] = useState("all"); // "all", "proposals", "policies"
    const [searchQuery, setSearchQuery] = useState("");

    const isAdministrative = ["AdministrativeCoordinator", "CreditManager"].includes(userRole);
    const isConsultant = userRole === "Consultant";

    const getTargetRoute = (sector) => {
        const sectorNum = Number(sector);
        if (!sector || sectorNum === 1) {
            return "proposal.review-insurance-specific";
        }
        return "proposal.review-funding-specific";
    };

    const buildFilterParams = (newFilters) => {
        const params = { ...newFilters };
        
        // Remove empty/null values
        Object.keys(params).forEach((key) => {
            if (!params[key] || params[key] === 0 || params[key] === "0") {
                delete params[key];
            }
        });

        return params;
    };

    const handleStatusFilter = (statusId) => {
        const params = buildFilterParams({
            status_id: statusId && statusId !== 0 ? statusId : null,
            user_id: selectedUserId,
            policy_status_id: selectedPolicyStatusId,
            start_date: startDate,
            end_date: endDate,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleUserFilter = (userId) => {
        const params = buildFilterParams({
            status_id: selectedStatusId,
            user_id: userId && userId !== 0 ? userId : null,
            policy_status_id: selectedPolicyStatusId,
            start_date: startDate,
            end_date: endDate,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handlePolicyStatusFilter = (policyStatusId) => {
        const params = buildFilterParams({
            status_id: selectedStatusId,
            user_id: selectedUserId,
            policy_status_id: policyStatusId && policyStatusId !== 0 ? policyStatusId : null,
            start_date: startDate,
            end_date: endDate,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleDateRangeChange = (range) => {
        const params = buildFilterParams({
            status_id: selectedStatusId,
            user_id: selectedUserId,
            policy_status_id: selectedPolicyStatusId,
            start_date: range?.startDate ? format(range.startDate, "yyyy-MM-dd") : null,
            end_date: range?.endDate ? format(range.endDate, "yyyy-MM-dd") : null,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    // Format options for dropdowns
    const statusOptions = [
        { id: 0, name: "Todos" },
        ...statuses.map((status) => ({
            id: status.id,
            name: status.name,
        })),
    ];

    const userOptions = [
        { id: 0, name: "Todos os Consultores" },
        ...users.map((user) => ({
            id: user.id,
            name: user.name,
        })),
    ];

    const policyStatusOptions = [
        { id: 0, name: "Todos" },
        ...policyStatuses.map((status) => ({
            id: status.id,
            name: status.name,
        })),
    ];

    // Filter items based on search query
    const filteredProposals = proposals.filter((item) => {
        if (!searchQuery) return true;
        const query = searchQuery.toLowerCase();
        return (
            item.id?.toString().includes(query) ||
            item.creator?.name?.toLowerCase().includes(query) ||
            item.status?.name?.toLowerCase().includes(query)
        );
    });

    const filteredPolicies = policies.filter((item) => {
        if (!searchQuery) return true;
        const query = searchQuery.toLowerCase();
        return (
            item.number?.toLowerCase().includes(query) ||
            item.user?.name?.toLowerCase().includes(query) ||
            item.policyStatus?.name?.toLowerCase().includes(query)
        );
    });

    // Get color based on status
    const getStatusColor = (item, isPolicy = false) => {
        if (isPolicy) {
            // For policies: green for active, red for cancelled, yellow/orange for others
            const statusSlug = item.policyStatus?.slug?.toLowerCase() || '';
            if (statusSlug === 'active') {
                return 'bg-success'; // Green
            } else if (statusSlug === 'cancelled') {
                return 'bg-error'; // Red
            } else {
                return 'bg-warning'; // Yellow/Orange
            }
        } else {
            // For proposals: green for approved, red for refused, yellow/orange for others
            const statusSlug = item.status?.slug?.toLowerCase() || '';
            if (statusSlug.includes('approved')) {
                return 'bg-success'; // Green
            } else if (statusSlug.includes('refused') || statusSlug.includes('cancelled')) {
                return 'bg-error'; // Red
            } else {
                return 'bg-warning'; // Yellow/Orange
            }
        }
    };

    // Determine what to display based on view mode
    const displayItems = () => {
        if (viewMode === "proposals") {
            return { proposals: filteredProposals, policies: [] };
        } else if (viewMode === "policies") {
            return { proposals: [], policies: filteredPolicies };
        } else {
            // Show all proposals (which don't have policies) + all policies
            // Proposals with policies are already filtered out on the backend
            return { proposals: filteredProposals, policies: filteredPolicies };
        }
    };

    const { proposals: displayProposals, policies: displayPolicies } = displayItems();
    const hasNoItems = displayProposals.length === 0 && displayPolicies.length === 0;

    // Combine and sort items for display (for proper chronological ordering in "all" view)
    const allItems = [
        ...displayProposals.map(item => ({ type: 'proposal', data: item, date: item.created_at || item.updated_at })),
        ...displayPolicies.map(item => ({ type: 'policy', data: item, date: item.start_date || item.created_at || item.updated_at }))
    ].sort((a, b) => {
        // Sort by date descending (newest first)
        const dateA = new Date(a.date);
        const dateB = new Date(b.date);
        return dateB - dateA;
    });

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Produção
                </h2>
            }
        >
            <Head
                title={
                    businessSector?.slug === "insurances"
                        ? "Produção"
                        : "Revisão de Financiamentos"
                }
            />

            <div className="pt-12 px-4 md:px-20 lg:px-40">
                <section className="mb-6">
                    <div className="w-full">
                        {/* Left-aligned title */}
                        <div className="mb-6">
                            <span
                                dangerouslySetInnerHTML={{ __html: title }}
                                className="uppercase font-black text-3xl md:text-4xl lg:text-5xl text-primary"
                            ></span>
                        </div>
                        {/* Filters row - responsive with flex-wrap */}
                        <div className="flex flex-wrap gap-4 items-center">
                            {/* Date Range Picker first (only for administrative) */}
                            {isAdministrative && (
                                <DateRangePicker
                                    onRangeSelect={handleDateRangeChange}
                                    initialStartDate={startDate}
                                    initialEndDate={endDate}
                                />
                            )}
                            {/* View Mode Dropdown */}
                            <ViewModeDropdown
                                currentMode={viewMode}
                                onModeChange={setViewMode}
                            />
                            {isAdministrative && (
                                <SimpleDropdown
                                    text="Consultor"
                                    options={userOptions}
                                    optionSelectCallback={handleUserFilter}
                                    selectedValue={selectedUserId || 0}
                                />
                            )}
                            {/* Only show proposal status filter when viewing proposals only (not "Todos") */}
                            {viewMode === "proposals" && (
                                <SimpleDropdown
                                    text="Estado Proposta"
                                    options={statusOptions}
                                    optionSelectCallback={handleStatusFilter}
                                    selectedValue={selectedStatusId || 0}
                                />
                            )}
                            {/* Only show policy status filter when viewing policies only (not "Todos") */}
                            {viewMode === "policies" && (
                                <SimpleDropdown
                                    text="Estado Apólice"
                                    options={policyStatusOptions}
                                    optionSelectCallback={handlePolicyStatusFilter}
                                    selectedValue={selectedPolicyStatusId || 0}
                                />
                            )}
                            {/* Search box commented out for now */}
                            {/* <SearchInput onSearch={setSearchQuery} placeholder="Procura aqui um tópico..." /> */}
                        </div>
                    </div>
                </section>

                <section className="mt-10 p-4 md:p-6 lg:p-10 bg-white rounded-3xl">
                    {hasNoItems && (
                        <span className="text-gray-500">
                            {viewMode === "proposals"
                                ? "Não existem propostas com os filtros selecionados."
                                : viewMode === "policies"
                                ? "Não existem apólices com os filtros selecionados."
                                : "Não existem itens com os filtros selecionados."}
                        </span>
                    )}

                    {!hasNoItems && (
                        <div className="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8 gap-4 md:gap-6">
                            {allItems.map((item) => {
                                if (item.type === 'proposal') {
                                    const proposal = item.data;
                                    return (
                                        <Link
                                            key={`proposal-${proposal.id}`}
                                            href={route(getTargetRoute(proposal.business_sector_id), {
                                                id: proposal.id,
                                            })}
                                        >
                                            <EntityDisplay
                                                id={proposal.id}
                                                statusColor={getStatusColor(proposal, false)}
                                                defaultColor={
                                                    Number(proposal.business_sector_id) === 1
                                                        ? "#00A4DF"
                                                        : "#FE690A"
                                                }
                                            />
                                        </Link>
                                    );
                                } else {
                                    const policy = item.data;
                                    return (
                                        <Link
                                            key={`policy-${policy.id}`}
                                            href={
                                                policy.proposal_id
                                                    ? route("proposal.review-insurance-specific", {
                                                          id: policy.proposal_id,
                                                      })
                                                    : route("proposal.review")
                                            }
                                        >
                                            <EntityDisplay
                                                id={policy.number}
                                                statusColor={getStatusColor(policy, true)}
                                                defaultColor="#00A4DF"
                                            />
                                        </Link>
                                    );
                                }
                            })}
                        </div>
                    )}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}

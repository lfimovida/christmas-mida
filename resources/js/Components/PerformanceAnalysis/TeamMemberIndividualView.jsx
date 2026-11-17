import MemberAnalysisForm from "./MemberAnalysisForm";
import TopPerformersList from "./TopPerformersList";
import TotalObjectivesCircular from "./TotalObjectivesCircular";
import MonthSelector from "./MonthSelector";
import MemberDropdown from "./MemberDropdown";
import SubmissionCards from "./SubmissionCards";
import { ArrowLeft } from "lucide-react";
import { router } from "@inertiajs/react";

export default function TeamMemberIndividualView({
    selectedMember,
    performance,
    topPerformers = [],
    teamObjectives = { credits: 0, recruitment: 0, api: 0 },
    currentYear,
    currentMonth,
    readonly = true,
    teamMembers = [],
    onBackToList,
    userRole,
    auth = null,
    reference = null
}) {
    // Get subordinates for dropdown based on hierarchical context
    const getSubordinates = () => {
        // If we're viewing a member's analysis, show other members at the same level
        // who report to the same supervisor
        const selectedMemberSupervisorId = selectedMember?.supervisor_id;

        if (!selectedMemberSupervisorId) return [];

        // Note: Convert both to numbers for comparison since supervisor_id may be a string
        const targetSupervisorId = Number(selectedMemberSupervisorId);
        return teamMembers.filter(member => {
            const memberSupervisorId = member.supervisor_id != null ? Number(member.supervisor_id) : null;
            return memberSupervisorId === targetSupervisorId &&
                member.role_name === selectedMember.role_name;
        });
    };

    // Handle member change in dropdown
    const handleMemberChange = (memberId) => {
        const member = teamMembers.find(m => m.id === parseInt(memberId));
        if (member) {
            // Update URL with new member
            const path = window.location.pathname || '/';
            router.visit(`${path}?member=${memberId}&year=${currentYear}&month=${currentMonth}`, {
                method: 'get',
                preserveScroll: true,
                preserveState: true,
                replace: true
            });
        }
    };

    // Handle date change
    const handleDateChange = (year, month) => {
        const path = window.location.pathname || '/';
        router.visit(`${path}?member=${selectedMember.id}&year=${year}&month=${month}`, {
            method: 'get',
            preserveScroll: true,
            preserveState: true,
            replace: true
        });
    };

    const subordinates = getSubordinates();

    // Get dynamic title based on selected member's role
    const getTopPerformersTitle = () => {
        const roleName = selectedMember?.role_name;
        switch (roleName) {
            case 'JuniorDistrictDirector':
                return 'TOP 3 DIRETORES DE DISTRITO';
            case 'TeamDirector':
                return 'TOP 3 DIRETORES DE EQUIPA';
            case 'Consultant':
                return 'TOP 3 CONSULTORES';
            case 'Coordinator':
                return 'TOP 3 COORDENADORES';
            case 'OperationsDirector':
                return 'TOP 3 DIRETORES DE OPERAÇÕES';
            default:
                return 'TOP 3 MELHORES PERFORMANCES';
        }
    };

    return (
        <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-2xl rounded-tr-none flex flex-col">
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-12">
                {/* Left Side - Individual Performance */}
                <div className="space-y-6 lg:col-span-6">

                    {/* Back Button, Member Dropdown and Date Picker */}
                    <div className="space-y-4 mb-6">
                        {/* Mobile: Stacked layout */}
                        <div className="flex flex-col space-y-4 sm:hidden">
                            {/* Back Button */}
                            <div className="flex justify-start">
                                <button
                                    onClick={onBackToList}
                                    className="flex items-center justify-center w-10 h-10 bg-secondary rounded-full text-primary hover:bg-primary-light transition-colors"
                                >
                                    <ArrowLeft className="w-5 h-5" />
                                </button>
                            </div>

                            {/* Month Selector and Member Dropdown */}
                            <div className="flex flex-col gap-3">
                                {/* Month Selector */}
                                <div className="w-full">
                                    <MonthSelector
                                        currentYear={currentYear}
                                        currentMonth={currentMonth}
                                        onMonthChange={handleDateChange}
                                        fullWidth={true}
                                    />
                                </div>

                                {/* Member Dropdown */}
                                {subordinates.length > 0 && (
                                    <div className="w-full">
                                        <MemberDropdown
                                            members={subordinates}
                                            selectedMember={selectedMember}
                                            onMemberChange={handleMemberChange}
                                            placeholder="Selecionar membro"
                                            fullWidth={true}
                                        />
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Tablet/Desktop: Horizontal layout */}
                        <div className="hidden sm:flex items-center justify-between gap-4">
                            {/* Back Button */}
                            <button
                                onClick={onBackToList}
                                className="flex items-center justify-center w-10 h-10 bg-secondary rounded-full text-primary hover:bg-primary-light transition-colors"
                            >
                                <ArrowLeft className="w-5 h-5" />
                            </button>

                            {/* Month Selector and Member Dropdown */}
                            <div className="flex gap-3">
                                {/* Month Selector */}
                                <div className="min-w-0">
                                    <MonthSelector
                                        currentYear={currentYear}
                                        currentMonth={currentMonth}
                                        onMonthChange={handleDateChange}
                                    />
                                </div>

                                {/* Member Dropdown */}
                                {subordinates.length > 0 && (
                                    <div className="min-w-0">
                                        <MemberDropdown
                                            members={subordinates}
                                            selectedMember={selectedMember}
                                            onMemberChange={handleMemberChange}
                                            placeholder="Selecionar membro"
                                        />
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Submission Cards - Visible only on screens smaller than lg */}
                    <div className="lg:hidden">
                        <SubmissionCards
                            selectedMember={selectedMember}
                            teamMembers={teamMembers}
                            auth={auth}
                            userRole={userRole}
                            currentAnalysis={performance}
                            currentMonth={currentMonth}
                            currentYear={currentYear}
                        />
                    </div>

                    {/* Performance Analysis Form */}
                    <MemberAnalysisForm
                        currentAnalysis={performance}
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                        readonly={readonly}
                        selectedMember={selectedMember}
                        teamMembers={teamMembers}
                        auth={auth}
                        userRole={userRole}
                    />
                </div>

                {/* Right Side - Team Stats */}
                <div className="lg:space-y-10 lg:col-span-6">
                    {/* Submission Cards - Hidden on screens smaller than lg */}
                    <div className="hidden lg:block">
                        <SubmissionCards
                            selectedMember={selectedMember}
                            teamMembers={teamMembers}
                            auth={auth}
                            userRole={userRole}
                            currentAnalysis={performance}
                            currentMonth={currentMonth}
                            currentYear={currentYear}
                        />
                    </div>

                    {/* Top Performers */}
                    <TopPerformersList
                        topPerformers={topPerformers}
                        title={getTopPerformersTitle()}
                        subtitle="COM O RESPETIVO API"
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                        reference={reference}
                    />

                    {/* Total Objectives Circular */}
                    <TotalObjectivesCircular
                        teamObjectives={teamObjectives}
                        context="team"
                        reference={reference}
                    />
                </div>
            </div>
        </div>
    );
}

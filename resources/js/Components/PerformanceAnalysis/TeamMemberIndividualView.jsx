import MemberAnalysisForm from "./MemberAnalysisForm";
import TopPerformersList from "./TopPerformersList";
import TotalObjectivesCircular from "./TotalObjectivesCircular";
import PerformanceDatePicker from "./DatePicker";
import { router } from "@inertiajs/react";

export default function TeamMemberIndividualView({
    selectedMember,
    performance,
    topPerformers = [],
    teamObjectives = { api: 0, rgpds: 0 },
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

        return teamMembers.filter(member =>
            member.supervisor_id === selectedMemberSupervisorId &&
            member.role_name === selectedMember.role_name &&
            member.id !== selectedMember.id
        );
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
        <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-12">
                {/* Left Side - Individual Performance */}
                <div className="space-y-6 lg:col-span-7">
                    {/* Back Button, Member Dropdown and Date Picker */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
                        {/* Back Button */}
                        <div className="lg:col-span-1">
                            <button
                                onClick={onBackToList}
                                className="w-full lg:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500"
                            >
                                <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                                </svg>
                                Voltar à lista
                            </button>
                        </div>

                        {/* Member Dropdown and Date Picker */}
                        <div className="lg:col-span-1 space-y-4">
                            {/* Member Dropdown */}
                            {subordinates.length > 0 && (
                                <div>
                                    <select
                                        value={selectedMember.id}
                                        onChange={(e) => handleMemberChange(e.target.value)}
                                        className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-lf-blue bg-white text-gray-700"
                                    >
                                        <option value={selectedMember.id}>
                                            👤 {selectedMember.name} (Atual)
                                        </option>
                                        {subordinates.filter(member => member.id !== selectedMember.id).map((member) => (
                                            <option key={member.id} value={member.id}>
                                                👤 {member.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {/* Date Picker */}
                            <div>
                                <PerformanceDatePicker
                                    currentYear={currentYear}
                                    currentMonth={currentMonth}
                                    onDateChange={handleDateChange}
                                />
                            </div>
                        </div>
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
                <div className="space-y-10 lg:col-span-5">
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
                        showRecruitment={false}
                        context="team"
                        reference={reference}
                    />
                </div>
            </div>
        </div>
    );
}

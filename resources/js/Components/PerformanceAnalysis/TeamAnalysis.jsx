// Focus on the team analysis
import React from "react";
import { router } from "@inertiajs/react";
import TeamCard from "./TeamCard";
import TeamMemberIndividualView from "./TeamMemberIndividualView";
import BossTeamView from "./BossTeamView";
import SearchInput from "../SearchInput";
import { ArrowLeft, ChevronLeft, ChevronRight } from "lucide-react";
import Carousel from 'react-multi-carousel';
import 'react-multi-carousel/lib/styles.css';

// Independent arrow components
const LeftArrow = ({ onClick, disabled = false }) => (
    <button
        onClick={onClick}
        disabled={disabled}
        className={`absolute left-0 top-1/2 -translate-y-1/2 z-10 p-2 transition-colors rounded-full shadow-lg ${
            disabled
                ? 'text-lf-white bg-lf-blue/50 cursor-not-allowed'
                : 'text-lf-white bg-lf-blue cursor-pointer'
        }`}
        aria-label="Página anterior"
    >
        <ChevronLeft className="w-6 h-6" />
    </button>
);

const RightArrow = ({ onClick, disabled = false }) => (
    <button
        onClick={onClick}
        disabled={disabled}
        className={`absolute right-0 top-1/2 -translate-y-1/2 z-10 p-2 transition-colors rounded-full shadow-lg ${
            disabled
                ? 'text-lf-white bg-lf-blue/50 cursor-not-allowed'
                : 'text-lf-white bg-lf-blue cursor-pointer'
        }`}
        aria-label="Próxima página"
    >
        <ChevronRight className="w-6 h-6" />
    </button>
);

export default function TeamAnalysis({
    // Team data
    teamMembers = [],
    selectedMember = null,
    userRole,
    globalTopPerformers = null,
    // Role-specific data
    districtDirectors = [],
    directors = [],
    consultants = [],
    coordinators = [],
    operationsDirector = [],
    currentYear,
    currentMonth,
    auth,
    reference
}) {
    // State for hierarchical navigation
    const [currentPhase, setCurrentPhase] = React.useState(1);
    const [selectedSupervisor, setSelectedSupervisor] = React.useState(null);
    const [navigationHistory, setNavigationHistory] = React.useState([]);

    // State for individual member view
    const [viewingMember, setViewingMember] = React.useState(null);

    // State for carousel control
    const [carouselRef, setCarouselRef] = React.useState(null);
    const [currentSlide, setCurrentSlide] = React.useState(0);
    const [deviceType, setDeviceType] = React.useState('xl');

    // State for search functionality
    const [searchQuery, setSearchQuery] = React.useState("");

    // Handle search functionality
    const handleSearch = (query) => {
        setSearchQuery(query);
    };

    // Function to get items per screen based on device type
    const getItemsPerScreen = (device) => {
        switch (device) {
            case 'xs': return 1;
            case 'sm': return 2;
            case 'md': return 2;
            case 'lg': return 3;
            case 'xl': return 4;
            default: return 4;
        }
    };

    // Function to check if arrows should be disabled
    const shouldDisableArrows = () => {
        const totalItems = filteredTeamMembers.length;
        const itemsPerScreen = getItemsPerScreen(deviceType);

        // If total items is less than or equal to items per screen, disable both arrows
        return totalItems <= itemsPerScreen;
    };

    // Function to check if left arrow should be disabled
    const shouldDisableLeftArrow = () => {
        if (shouldDisableArrows()) return true;
        // For circular navigation, only disable if we're at the beginning AND there's only one page
        const totalItems = filteredTeamMembers.length;
        const itemsPerScreen = getItemsPerScreen(deviceType);
        const maxSlide = totalItems - itemsPerScreen;
        return currentSlide <= 0 && maxSlide <= 0;
    };

    // Function to check if right arrow should be disabled
    const shouldDisableRightArrow = () => {
        if (shouldDisableArrows()) return true;
        // For circular navigation, only disable if we're at the end AND there's only one page
        const totalItems = filteredTeamMembers.length;
        const itemsPerScreen = getItemsPerScreen(deviceType);
        const maxSlide = totalItems - itemsPerScreen;
        return currentSlide >= maxSlide && maxSlide <= 0;
    };

    // Get subordinate title for search placeholder
    const getSubordinateTitle = () => {
        switch (userRole) {
            case 'CEO':
                return 'diretor de operações';
            case 'OperationsDirector':
                return 'coordenador';
            case 'Coordinator':
                return 'diretor de distrito';
            case 'JuniorDistrictDirector':
                return 'diretor de equipa';
            case 'TeamDirector':
                return 'consultor';
            default:
                return 'membro da equipa';
        }
    };

    // Check if there's a memberId in URL and set viewing member accordingly
    React.useEffect(() => {
        if (selectedMember) {
            setViewingMember(selectedMember);
        } else {
            setViewingMember(null);
        }
    }, [selectedMember]);

    // Sync carousel state with local state
    React.useEffect(() => {
        if (carouselRef) {
            const updateCarouselState = () => {
                if (carouselRef.state) {
                    setCurrentSlide(carouselRef.state.currentSlide);
                    setDeviceType(carouselRef.state.deviceType);
                }
            };

            // Update state when carousel changes
            updateCarouselState();

            // Listen for carousel changes
            const interval = setInterval(updateCarouselState, 100);

            return () => clearInterval(interval);
        }
    }, [carouselRef]);

    // Get direct subordinates based on user role
    const getDirectSubordinates = () => {
        switch (userRole) {
            case 'CEO':
                return operationsDirector;
            case 'OperationsDirector':
                return coordinators;
            case 'Coordinator':
                return districtDirectors;
            case 'JuniorDistrictDirector':
                return directors;
            case 'TeamDirector':
                return consultants;
            case 'Consultant':
                return []; // Consultants have no subordinates
            default:
                return [];
        }
    };

    // Get supervisors of the same level as the current supervisor
    const getCurrentLevelSupervisors = () => {
        if (!selectedSupervisor) {
            return getDirectSubordinates();
        }

        // Find the supervisor of the current supervisor
        const currentSupervisorParent = findSupervisorOf(selectedSupervisor.id);

        if (!currentSupervisorParent) {
            return getDirectSubordinates();
        }

        // Return all subordinates of the parent (same level as current supervisor)
        return getSubordinatesOf(currentSupervisorParent.id);
    };

    // Get subordinates of a specific member
    const getSubordinatesOf = (memberId) => {
        return teamMembers.filter(member => member.supervisor_id === memberId);
    };

    // Find the supervisor of a specific member
    const findSupervisorOf = (memberId) => {
        const member = teamMembers.find(m => m.id === memberId);
        if (!member || !member.supervisor_id) {
            return null;
        }
        return teamMembers.find(m => m.id === member.supervisor_id);
    };

    // Handle back to team list
    const handleBackToList = () => {
        // Navigate back to clean URL without any query parameters
        router.get(
            route('performance.analysis.team'),
            {},
            { preserveScroll: false, preserveState: true }
        );
    };

    // Handle viewing personal analysis
    const handleViewPersonalAnalysis = (memberId) => {
        // Navigate to URL with member parameter - use team route to maintain context
        router.get(
            route('performance.analysis.team', { member: memberId, year: currentYear, month: currentMonth }),
            {},
            { preserveScroll: false, preserveState: true }
        );
    };

    // Handle viewing team (navigate to next phase)
    const handleViewTeam = (memberId) => {
        const member = teamMembers.find(m => m.id === memberId);
        if (member) {
            // Add to navigation history
            setNavigationHistory(prev => [...prev, { phase: currentPhase, supervisor: selectedSupervisor }]);

            // Set new supervisor and increment phase
            setSelectedSupervisor(member);
            setCurrentPhase(prev => prev + 1);
        }
    };

    // Handle boss selection in BossTeamView
    const handleBossSelect = (selectedBoss) => {
        setSelectedSupervisor(selectedBoss);
    };

    // Handle back navigation
    const handleBackNavigation = () => {
        if (navigationHistory.length > 0) {
            const lastState = navigationHistory[navigationHistory.length - 1];
            setNavigationHistory(prev => prev.slice(0, -1));
            setSelectedSupervisor(lastState.supervisor);
            setCurrentPhase(lastState.phase);
        } else {
            // Go back to phase 1
            setSelectedSupervisor(null);
            setCurrentPhase(1);
        }
    };

    // Get current team members to display
    const getCurrentTeamMembers = () => {
        if (selectedSupervisor) {
            return getSubordinatesOf(selectedSupervisor.id);
        }
        return getDirectSubordinates();
    };

    // Check if member has subordinates
    const hasSubordinates = (memberId) => {
        return getSubordinatesOf(memberId).length > 0;
    };

    // Carousel control functions
    const handlePrevious = () => {
        if (carouselRef && !shouldDisableLeftArrow()) {
            const currentSlideValue = carouselRef.state.currentSlide;

            if (currentSlideValue <= 0) {
                // Go to the end
                const totalSlides = carouselRef.state.totalItems;
                const itemsToShow = getItemsPerScreen(carouselRef.state.deviceType);

                const maxSlide = totalSlides - itemsToShow;
                carouselRef.goToSlide(maxSlide);
                setCurrentSlide(maxSlide);
            } else {
                carouselRef.previous();
                setCurrentSlide(currentSlideValue - 1);
            }
        }
    };

    const handleNext = () => {
        if (carouselRef && !shouldDisableRightArrow()) {
            // Check if we're at the end
            const currentSlideValue = carouselRef.state.currentSlide;
            const totalSlides = carouselRef.state.totalItems;
            const itemsToShow = getItemsPerScreen(carouselRef.state.deviceType);

            const maxSlide = totalSlides - itemsToShow;

            if (currentSlideValue >= maxSlide) {
                // Go back to the beginning
                carouselRef.goToSlide(0);
                setCurrentSlide(0);
            } else {
                carouselRef.next();
                setCurrentSlide(currentSlideValue + 1);
            }
        }
    };

    // Get current team members
    const currentTeamMembers = getCurrentTeamMembers();

    // Filter team members based on search query
    const filteredTeamMembers = React.useMemo(() => {
        if (!searchQuery.trim()) {
            return currentTeamMembers;
        }

        return currentTeamMembers.filter(member =>
            member.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
            member.role_name.toLowerCase().includes(searchQuery.toLowerCase())
        );
    }, [currentTeamMembers, searchQuery]);

    // Carousel responsive configuration
    const responsive = {
        xl: {
            breakpoint: { max: 4000, min: 1280 },
            items: 4,
            slidesToSlide: 1,
        },
        lg: {
            breakpoint: { max: 1280, min: 1024 },
            items: 3,
            slidesToSlide: 1,
        },
        md: {
            breakpoint: { max: 1024, min: 768 },
            items: 2,
            slidesToSlide: 1,
        },
        sm: {
            breakpoint: { max: 768, min: 640 },
            items: 2,
            slidesToSlide: 1,
        },
        xs: {
            breakpoint: { max: 640, min: 0 },
            items: 1,
            slidesToSlide: 1,
        },
    };

    // Get phase title based on current phase and user role
    const getPhaseTitle = () => {
        if (selectedSupervisor) {
            const roleName = selectedSupervisor.role_name;
            switch (roleName) {
                case 'OperationsDirector':
                    return 'Coordenadores';
                case 'Coordinator':
                    return 'Diretores de Distrito';
                case 'JuniorDistrictDirector':
                    return 'Diretores de Equipa';
                case 'TeamDirector':
                    return 'Consultores';
                default:
                    return 'Equipa';
            }
        }

        // Phase 1 titles based on user role
        switch (userRole) {
            case 'CEO':
                return 'Diretores de Operações';
            case 'OperationsDirector':
                return 'Coordenadores';
            case 'Coordinator':
                return 'Diretores de Distrito';
            case 'JuniorDistrictDirector':
                return 'Diretores de Equipa';
            case 'TeamDirector':
                return 'Consultores';
            default:
                return 'Equipa';
        }
    };

    // Get phase description
    const getPhaseDescription = () => {
        if (selectedSupervisor) {
            return `Equipa sob responsabilidade de ${selectedSupervisor.name}`;
        }
        return 'Seleciona um membro da equipa para ver a análise pessoal ou explorar a equipa';
    };

    return (
        <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
            {viewingMember ? (
                <TeamMemberIndividualView
                    selectedMember={viewingMember}
                    performance={viewingMember.current_performance}
                    topPerformers={globalTopPerformers || []}
                    teamObjectives={{
                        credits: parseFloat(viewingMember.credits_goal) || 0,
                        api: parseFloat(viewingMember.api_goal) || 0,
                        recruitment: parseInt(viewingMember.recruitment_goal) || 0
                    }}
                    currentYear={currentYear}
                    currentMonth={currentMonth}
                    readonly={true}
                    teamMembers={teamMembers}
                    onBackToList={handleBackToList}
                    userRole={userRole}
                    auth={auth}
                    reference={reference}
                />
            ) : selectedSupervisor ? (
                <BossTeamView
                    boss={selectedSupervisor}
                    subordinates={currentTeamMembers}
                    onBack={handleBackNavigation}
                    onViewPersonalAnalysis={handleViewPersonalAnalysis}
                    onViewTeam={handleViewTeam}
                    hasSubordinates={hasSubordinates}
                    userRole={userRole}
                    allBosses={getDirectSubordinates()}
                    currentBossIndex={getDirectSubordinates().findIndex(boss => boss.id === selectedSupervisor.id)}
                    onBossChange={(index) => {
                        const newBoss = getDirectSubordinates()[index];
                        if (newBoss) {
                            setSelectedSupervisor(newBoss);
                        }
                    }}
                    // Dynamic boss navigation - navigate between supervisors of current phase
                    availableBosses={getCurrentLevelSupervisors()}
                    onBossSelect={handleBossSelect}
                />
            ) : (
                <div>
                    {/* Navigation Header */}
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6 gap-3 sm:gap-0">
                        <div>
                            <div className="flex items-center gap-3 mb-2">
                                {currentPhase > 1 && (
                                    <button
                                        onClick={handleBackNavigation}
                                        className="flex items-center gap-2 text-lf-blue hover:text-lf-blue-hover transition-colors"
                                    >
                                        <ArrowLeft className="w-5 h-5" />
                                        <span className="font-medium">Voltar</span>
                                    </button>
                                )}
                            </div>
                            <h2 className="text-2xl font-bold text-gray-900">{getPhaseTitle()}</h2>
                            <p className="text-sm text-gray-600">{getPhaseDescription()}</p>
                        </div>

                        {/* Search Input */}
                        <div className="w-full sm:w-80">
                            <SearchInput
                                placeholder={`Procura aqui um ${getSubordinateTitle()}...`}
                                onSearch={handleSearch}
                                bgColor="bg-lf-light-gray"
                            />
                        </div>
                    </div>

                    {/* Team Cards with React Multi Carousel */}
                    {filteredTeamMembers.length === 0 ? (
                        <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500 min-h-[600px] flex items-center justify-center">
                            {searchQuery.trim() ?
                                `Nenhum ${getSubordinateTitle()} encontrado para "${searchQuery}".` :
                                'Nenhum membro da equipa encontrado.'
                            }
                        </div>
                    ) : (
                        <div className="relative">
                            {/* Desktop Arrows - Only show on large screens */}
                            <div className="hidden lg:block">
                                <LeftArrow
                                    onClick={handlePrevious}
                                    disabled={shouldDisableLeftArrow()}
                                />
                            </div>

                            {/* Mobile Navigation - Show on small screens */}
                            <div className="lg:hidden mb-4">
                                {filteredTeamMembers.length > 1 && (
                                    <div className="flex items-center justify-center gap-4">
                                        <button
                                            onClick={handlePrevious}
                                            disabled={shouldDisableLeftArrow()}
                                            className={`flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-colors ${
                                                shouldDisableLeftArrow()
                                                    ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                    : 'bg-lf-blue text-white hover:bg-lf-blue-hover'
                                            }`}
                                        >
                                            <ChevronLeft className="w-4 h-4" />
                                            Anterior
                                        </button>

                                        <span className="text-sm text-gray-600">
                                            {currentSlide + 1} de {Math.ceil(filteredTeamMembers.length / getItemsPerScreen(deviceType))}
                                        </span>

                                        <button
                                            onClick={handleNext}
                                            disabled={shouldDisableRightArrow()}
                                            className={`flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-colors ${
                                                shouldDisableRightArrow()
                                                    ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                    : 'bg-lf-blue text-white hover:bg-lf-blue-hover'
                                            }`}
                                        >
                                            Seguinte
                                            <ChevronRight className="w-4 h-4" />
                                        </button>
                                    </div>
                                )}
                            </div>

                            <div className="lg:mx-16">
                                <Carousel
                                    ref={setCarouselRef}
                                    responsive={responsive}
                                    infinite={false}
                                    autoPlay={false}
                                    arrows={false}
                                    showDots={false}
                                    containerClass="carousel-container"
                                    itemClass="carousel-item"
                                    partialVisibile={false}
                                >
                                    {filteredTeamMembers.map(member => (
                                        <div key={member.id} className="px-3">
                                            <TeamCard
                                                member={member}
                                                onViewPersonalAnalysis={handleViewPersonalAnalysis}
                                                onViewTeam={handleViewTeam}
                                                hasSubordinates={hasSubordinates(member.id)}
                                                userRole={userRole}
                                            />
                                        </div>
                                    ))}
                                </Carousel>
                            </div>

                            {/* Desktop Right Arrow - Only show on large screens */}
                            <div className="hidden lg:block">
                                <RightArrow
                                    onClick={handleNext}
                                    disabled={shouldDisableRightArrow()}
                                />
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

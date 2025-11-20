import React from "react";
import { ArrowLeft, ChevronLeft, ChevronRight } from "lucide-react";
import { FaUser, FaPlus, FaHome, FaFileAlt, FaUsers } from 'react-icons/fa';
import Carousel from 'react-multi-carousel';
import 'react-multi-carousel/lib/styles.css';
import SearchInput from '../SearchInput';

// Independent arrow components
const LeftArrow = ({ onClick, disabled = false }) => (
    <button
        onClick={onClick}
        disabled={disabled}
        className={`absolute left-0 top-1/2 -translate-y-1/2 z-10 p-2 transition-colors rounded-full shadow-lg ${
            disabled
                ? 'text-white bg-secondary/50 cursor-not-allowed'
                : 'text-white bg-lf-blue cursor-pointer'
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
                ? 'text-white bg-secondary/50 cursor-not-allowed'
                : 'text-white bg-lf-blue cursor-pointer'
        }`}
        aria-label="Próxima página"
    >
        <ChevronRight className="w-6 h-6" />
    </button>
);

export default function BossTeamView({
    boss,
    subordinates = [],
    onBack,
    onViewPersonalAnalysis,
    onViewTeam,
    allBosses = [],
    currentBossIndex = 0,
    onBossChange,
    // New props for dynamic navigation
    availableBosses = [],
    onBossSelect
}) {
    // State for search functionality
    const [searchQuery, setSearchQuery] = React.useState("");

    // State for pagination
    const [currentPage, setCurrentPage] = React.useState(1);

    // Responsive items per page calculation
    const getItemsPerPage = () => {
        if (typeof window === 'undefined') return 6; // SSR fallback

        const width = window.innerWidth;
        if (width < 640) return 2; // Mobile: 1 column, 2 items
        if (width < 1024) return 4; // Tablet: 2 columns, 2 rows
        return 6; // Desktop: 3 columns, 2 rows
    };

    const [itemsPerPage, setItemsPerPage] = React.useState(getItemsPerPage);

    // Update items per page on window resize
    React.useEffect(() => {
        const handleResize = () => {
            const newItemsPerPage = getItemsPerPage();
            if (newItemsPerPage !== itemsPerPage) {
                setItemsPerPage(newItemsPerPage);
                setCurrentPage(1); // Reset to first page when changing items per page
            }
        };

        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, [itemsPerPage]);

    // Handle search functionality
    const handleSearch = (query) => {
        setSearchQuery(query);
        setCurrentPage(1); // Reset to first page when searching
    };

    // Function to check if arrows should be disabled
    const shouldDisableArrows = () => {
        // If there's only one boss or no bosses, disable both arrows
        return availableBosses.length <= 1;
    };

    // Function to check if left arrow should be disabled
    const shouldDisableLeftArrow = () => {
        if (shouldDisableArrows()) return true;
        // For circular navigation, left arrow is never disabled when there are multiple bosses
        return false;
    };

    // Function to check if right arrow should be disabled
    const shouldDisableRightArrow = () => {
        if (shouldDisableArrows()) return true;
        // For circular navigation, right arrow is never disabled when there are multiple bosses
        return false;
    };

    // Filter subordinates based on search query
    const filteredSubordinates = React.useMemo(() => {
        if (!searchQuery.trim()) {
            return subordinates;
        }

        return subordinates.filter(member =>
            member.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
            member.role_name.toLowerCase().includes(searchQuery.toLowerCase())
        );
    }, [subordinates, searchQuery]);

    // Pagination logic
    const totalPages = Math.ceil(filteredSubordinates.length / itemsPerPage);
    const startIndex = (currentPage - 1) * itemsPerPage;
    const endIndex = startIndex + itemsPerPage;
    const paginatedSubordinates = filteredSubordinates.slice(startIndex, endIndex);

    // Pagination handlers
    const handlePreviousPage = () => {
        setCurrentPage(prev => Math.max(prev - 1, 1));
    };

    const handleNextPage = () => {
        setCurrentPage(prev => Math.min(prev + 1, totalPages));
    };

    // Carousel responsive configuration
    const responsive = {
        xl: {
            breakpoint: { max: 4000, min: 1024 },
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

    // Get boss title based on role
    const getBossTitle = (roleName) => {
        switch (roleName) {
            case 'OperationsDirector':
                return 'Diretor de Operações';
            case 'Coordinator':
                return 'Coordenador';
            case 'JuniorDistrictDirector':
                return 'Diretor de Distrito';
            case 'TeamDirector':
                return 'Diretor de Equipa';
            case 'Consultant':
                return 'Consultor';
            default:
                return 'Chefe de Equipa';
        }
    };

    // Get subordinate title for search placeholder
    const getSubordinateTitle = (roleName) => {
        switch (roleName) {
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

    // Function to get role display text
    const getRoleDisplayText = (roleName) => {
        switch (roleName) {
            case 'Consultant':
                return 'Consultor(a)';
            case 'TeamDirector':
                return 'Diretor(a) de Equipa';
            case 'JuniorDistrictDirector':
                return 'Diretor(a) de Distrito Jr.';
            case 'Coordinator':
                return 'Coordenador(a)';
            case 'OperationsDirector':
                return 'Diretor(a) de Operações';
            default:
                return roleName || 'Consultor(a)';
        }
    };

    // Dynamic boss navigation functions
    const handlePrevious = () => {
        if (shouldDisableLeftArrow()) return;

        if (availableBosses.length > 1 && onBossSelect) {
            const currentIndex = availableBosses.findIndex(b => b.id === boss.id);
            const prevIndex = currentIndex <= 0 ? availableBosses.length - 1 : currentIndex - 1;
            onBossSelect(availableBosses[prevIndex]);
        } else if (allBosses.length > 1 && onBossChange) {
            // Fallback to old behavior
            const prevIndex = currentBossIndex <= 0 ? allBosses.length - 1 : currentBossIndex - 1;
            onBossChange(prevIndex);
        }
    };

    const handleNext = () => {
        if (shouldDisableRightArrow()) return;

        if (availableBosses.length > 1 && onBossSelect) {
            const currentIndex = availableBosses.findIndex(b => b.id === boss.id);
            const nextIndex = currentIndex >= availableBosses.length - 1 ? 0 : currentIndex + 1;
            onBossSelect(availableBosses[nextIndex]);
        } else if (allBosses.length > 1 && onBossChange) {
            // Fallback to old behavior
            const nextIndex = currentBossIndex >= allBosses.length - 1 ? 0 : currentBossIndex + 1;
            onBossChange(nextIndex);
        }
    };

    // Render subordinate card component (different layout from TeamCard)
    const renderSubordinateCard = (member) => {
        const individualApiValue = member.individual_api !== undefined && member.individual_api !== null
            ? parseFloat(member.individual_api)
            : (member.current_performance?.api !== undefined && member.current_performance?.api !== null
                ? parseFloat(member.current_performance.api)
                : 0);

        const teamApiValue = member.api_goal !== undefined && member.api_goal !== null
            ? parseFloat(member.api_goal)
            : 0;

        const individualCreditsValue = member.individual_credits !== undefined && member.individual_credits !== null
            ? parseFloat(member.individual_credits)
            : 0;

        const teamCreditsValue = member.credits_goal !== undefined && member.credits_goal !== null
            ? parseFloat(member.credits_goal)
            : 0;

        const hasNotSubmitted = !member.has_submitted;
        const hasZeroIndividualApi = isNaN(individualApiValue) || individualApiValue === 0;
        const submissionStatus = hasZeroIndividualApi || hasNotSubmitted ? 'bg-lf-orange' : 'bg-success';

        return (
            <div className="bg-neutral-100 rounded-2xl p-4 lg:p-6 relative w-full h-full flex flex-col">
                {/* Status Circle */}
                <div className="absolute top-3 right-3 lg:top-4 lg:right-4">
                    <div className={`w-3 h-3 rounded-full ${submissionStatus}`}></div>
                </div>

                <div className="flex-1 flex flex-col">
                    {/* Header - Name and Role */}
                    <div className="text-center mb-4 lg:mb-6">
                        <h3 className="text-base lg:text-lg font-extrabold text-neutral-900 mb-1 leading-tight">
                            {member.name}
                        </h3>
                        <p className="text-xs lg:text-sm text-lf-blue font-bold">
                            {getRoleDisplayText(member.role_name)}
                        </p>
                    </div>

                    {/* Avatar */}
                    <div className="mb-4 lg:mb-6 flex justify-center">
                        {member.photo ? (
                            <img
                                src={member.photo}
                                alt={member.name}
                                className="w-20 h-20 lg:w-28 lg:h-28 rounded-full object-cover"
                            />
                        ) : (
                            <div className="w-20 h-20 lg:w-28 lg:h-28 rounded-full bg-lf-blue flex items-center justify-center">
                                <FaUser className="w-10 h-10 lg:w-14 lg:h-14 text-white" />
                            </div>
                        )}
                    </div>

                    {/* Production Metrics */}
                    <div className="mb-4 lg:mb-6">
                        {member.role_name === 'Consultant' ? (
                            /* Only Personal Production for Consultants */
                            <div className="text-center">
                                <h4 className="text-xs lg:text-sm font-bold text-neutral-900 mb-2">Produção Pessoal:</h4>
                                <div className="space-y-1">
                                    <div className="flex items-center justify-center gap-1 lg:gap-2">
                                        <FaPlus className="w-3 h-3 text-lf-blue" />
                                        <span className="text-xs lg:text-sm text-lf-blue">
                                            {individualApiValue.toLocaleString('pt-PT')} API
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-center gap-1 lg:gap-2">
                                        <FaHome className="w-3 h-3 text-lf-blue" />
                                        <span className="text-xs lg:text-sm text-lf-blue">
                                            {individualCreditsValue.toLocaleString('pt-PT')} €
                                        </span>
                                    </div>
                                </div>
                            </div>
                        ) : (
                            /* Responsive layout for other roles */
                            <div className="flex justify-center">
                                <div className="space-y-3 lg:space-y-0 lg:flex lg:gap-8">
                                    {/* Personal Production */}
                                    <div className="flex-1">
                                        <h4 className="text-sm sm:text-base font-bold text-neutral-900 mb-2 text-center">Produção Pessoal:</h4>
                                        <div className="space-y-1">
                                            <div className="flex items-center justify-center gap-1 lg:gap-2">
                                                <FaPlus className="w-3 h-3 text-lf-blue" />
                                                <span className="text-xs lg:text-sm text-lf-blue">
                                                    {individualApiValue.toLocaleString('pt-PT')} API
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-center gap-1 lg:gap-2">
                                                <FaHome className="w-3 h-3 text-lf-blue" />
                                                <span className="text-xs lg:text-sm text-lf-blue">
                                                    {individualCreditsValue.toLocaleString('pt-PT')} €
                                                </span>
                                            </div>
                                        </div>
                                    </div>

                                    {/* Team Production */}
                                    <div className="flex-1">
                                        <h4 className="text-sm sm:text-base font-bold text-neutral-900 mb-2 text-center">Produção de Equipa:</h4>
                                        <div className="space-y-1">
                                            <div className="flex items-center justify-center gap-1 lg:gap-2">
                                                <FaPlus className="w-3 h-3 text-lf-blue" />
                                                <span className="text-xs lg:text-sm text-lf-blue">
                                                    {teamApiValue.toLocaleString('pt-PT')} API
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-center gap-1 lg:gap-2">
                                                <FaHome className="w-3 h-3 text-lf-blue" />
                                                <span className="text-xs lg:text-sm text-lf-blue">
                                                    {teamCreditsValue.toLocaleString('pt-PT')} €
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>
                </div>

                {/* Action Buttons */}
                <div className="flex flex-col lg:flex-row gap-2 mt-auto">
                    <button
                        onClick={() => onViewPersonalAnalysis(member.id)}
                        className="flex-1 bg-lf-blue text-white py-2 px-3 rounded-lg text-xs lg:text-sm font-medium hover:bg-secondary-hover transition-colors duration-200 flex items-center justify-center gap-1"
                    >
                        <FaFileAlt className="w-3 h-3" />
                        <span className="text-xs lg:text-xs text-white">Ver análise</span>
                    </button>

                    {member.role_name !== 'Consultant' && (
                        <button
                            onClick={() => onViewTeam(member.id)}
                            className="flex-1 bg-lf-blue text-white py-2 px-3 rounded-lg text-xs lg:text-sm font-medium hover:bg-secondary-hover transition-colors duration-200 flex items-center justify-center gap-1"
                        >
                            <FaUsers className="w-3 h-3" />
                            <span className="text-xs lg:text-xs text-white">Ver equipa</span>
                        </button>
                    )}
                </div>
            </div>
        );
    };

    // Render boss card component
    const renderBossCard = (boss) => {
        const individualApiValue = boss.individual_api !== undefined && boss.individual_api !== null
            ? parseFloat(boss.individual_api)
            : (boss.current_performance?.api !== undefined && boss.current_performance?.api !== null
                ? parseFloat(boss.current_performance.api)
                : 0);

        const teamApiValue = boss.api_goal !== undefined && boss.api_goal !== null
            ? parseFloat(boss.api_goal)
            : 0;

        const individualCreditsValue = boss.individual_credits !== undefined && boss.individual_credits !== null
            ? parseFloat(boss.individual_credits)
            : 0;

        const teamCreditsValue = boss.credits_goal !== undefined && boss.credits_goal !== null
            ? parseFloat(boss.credits_goal)
            : 0;

        const hasNotSubmitted = !boss.has_submitted;
        const hasZeroIndividualApi = isNaN(individualApiValue) || individualApiValue === 0;
        const submissionStatus = hasZeroIndividualApi || hasNotSubmitted ? 'bg-lf-orange' : 'bg-success';

        return (
            <div className="bg-secondary rounded-2xl flex flex-col p-6 relative w-full h-full">
                {/* Status Circle - Top Right */}
                <div className="absolute top-4 right-4">
                    <div className={`w-3 h-3 rounded-full ${submissionStatus}`}></div>
                </div>

                <div className="flex-1 flex flex-col">
                    {/* Header */}
                    <div className="text-center mb-4 h-16 flex flex-col justify-center">
                        <h3 className="text-lg font-extrabold text-lf-orange mb-1 leading-tight">Equipa do {boss.name}</h3>
                        <p className="text-white text-sm font-bold">{getRoleDisplayText(boss.role_name)}</p>
                    </div>

                    {/* Avatar */}
                    <div className="mb-6 flex justify-center">
                        {boss.photo ? (
                            <img
                                src={boss.photo}
                                alt={boss.name}
                                className="w-20 h-20 rounded-full object-cover"
                            />
                        ) : (
                            <div className="w-40 h-40 rounded-full bg-white flex items-center justify-center">
                                <FaUser className="w-20 h-20 text-secondary" />
                            </div>
                        )}
                    </div>

                    {/* Personal Production */}
                    <div className="mb-4 text-center">
                        <h3 className="text-secondary-light font-bold mb-2 text-sm sm:text-base">Produção Pessoal:</h3>
                        <div className="space-y-1">
                            <div className="flex items-center justify-center gap-2">
                                <FaPlus className="w-3 h-3 text-white" />
                                <span className="text-sm text-white">
                                    {individualApiValue.toLocaleString('pt-PT')} API
                                </span>
                            </div>
                            <div className="flex items-center justify-center gap-2">
                                <FaHome className="w-3 h-3 text-white" />
                                <span className="text-sm text-white">
                                    {individualCreditsValue.toLocaleString('pt-PT')} €
                                </span>
                            </div>
                        </div>
                    </div>

                    {/* Team Production */}
                    <div className="mb-6 text-center">
                        <h3 className="text-secondary-light font-bold mb-2 text-sm sm:text-base">Produção de Equipa:</h3>
                        <div className="space-y-1">
                            <div className="flex items-center justify-center gap-2">
                                <FaPlus className="w-3 h-3 text-white" />
                                <span className="text-white text-sm">{teamApiValue.toLocaleString('pt-PT')} API</span>
                            </div>
                            <div className="flex items-center justify-center gap-2">
                                <FaHome className="w-3 h-3 text-white" />
                                <span className="text-white text-sm">{teamCreditsValue.toLocaleString('pt-PT')} €</span>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Action Button */}
                <div className="mt-auto">
                    <button
                        onClick={() => onViewPersonalAnalysis(boss.id)}
                        className="w-full bg-accent text-white py-2 px-3 rounded-lg font-medium hover:bg-accent-hover transition-colors duration-200 flex items-center justify-center gap-2 text-sm"
                    >
                        <FaFileAlt className="w-3 h-3" />
                        <span>Ver análise</span>
                    </button>
                </div>
            </div>
        );
    };

    return (
        <div>
            {/* Navigation Header */}
            <div className="mb-6">
                {/* Mobile Layout - Stacked */}
                <div className="lg:hidden space-y-4">
                    {/* Back Button */}
                    <div className="flex items-center">
                        <button
                            onClick={onBack}
                            className="flex items-center justify-center w-10 h-10 bg-neutral-100 rounded-full text-lf-blue hover:bg-neutral-50 transition-colors"
                        >
                            <ArrowLeft className="w-5 h-5" />
                        </button>
                    </div>

                    {/* Title and Instructions */}
                    <div className="text-center">
                        <h1 className="text-lg font-bold text-neutral-900 mb-2 leading-tight">
                            SELECIONA O {getBossTitle(boss.role_name).toUpperCase()} QUE QUERES AVALIAR
                        </h1>
                        <p className="text-gray-700 font-medium text-sm">
                            CLICA NAS SETAS PARA ROLAR ENTRE EQUIPAS
                        </p>
                    </div>

                    {/* Search Input */}
                    <div className="w-full">
                        <SearchInput
                            placeholder={`Procura aqui um ${getSubordinateTitle(boss.role_name)}...`}
                            onSearch={handleSearch}
                            bgColor="bg-neutral-50"
                        />
                    </div>
                </div>

                {/* Desktop Layout - Horizontal */}
                <div className="hidden lg:flex items-center justify-between">
                    <div className="flex items-center gap-6">
                        <button
                            onClick={onBack}
                            className="flex items-center justify-center w-10 h-10 bg-neutral-100 rounded-full text-lf-blue hover:bg-neutral-50 transition-colors"
                        >
                            <ArrowLeft className="w-5 h-5" />
                        </button>

                        {/* Dynamic Instructions */}
                        <div>
                            <h1 className="text-xl font-bold text-neutral-900 mb-1">
                                SELECIONA O {getBossTitle(boss.role_name).toUpperCase()} QUE QUERES AVALIAR
                            </h1>
                            <p className="text-gray-700 font-medium text-sm">
                                CLICA NAS SETAS PARA ROLAR ENTRE EQUIPAS
                            </p>
                        </div>
                    </div>

                    {/* Search Input */}
                    <div className="w-80">
                        <SearchInput
                            placeholder={`Procura aqui um ${getSubordinateTitle(boss.role_name)}...`}
                            onSearch={handleSearch}
                            bgColor="bg-neutral-50"
                        />
                    </div>
                </div>
            </div>

            {/* Boss and Team Layout */}
            <div className="relative">
                {/* Desktop Arrows - Only show on large screens */}
                <div className="hidden lg:block">
                    <LeftArrow
                        onClick={handlePrevious}
                        disabled={shouldDisableLeftArrow()}
                    />
                </div>

                <div className="lg:mx-16">
                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 min-h-[600px]">
                        {/* Boss Card - Left Side (Centered Vertically) */}
                        <div className="lg:col-span-3 flex items-center justify-center">
                            <div className="w-full max-w-md">
                                {renderBossCard(boss)}
                            </div>
                        </div>

                        {/* Subordinates Grid - Right Side */}
                        <div className="lg:col-span-9">
                            <div className="flex flex-col h-full">
                                {/* Mobile Boss Navigation - Show on small screens */}
                                <div className="lg:hidden mb-4">
                                    {availableBosses.length > 1 && (
                                        <div className="flex items-center justify-center gap-1 sm:gap-3 md:gap-4 px-2">
                                            <button
                                                onClick={handlePrevious}
                                                disabled={shouldDisableLeftArrow()}
                                                className={`flex items-center gap-1 sm:gap-2 px-2 sm:px-3 md:px-4 py-2 rounded-lg text-xs sm:text-sm font-medium transition-colors flex-shrink-0 ${
                                                    shouldDisableLeftArrow()
                                                        ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                        : 'bg-lf-blue text-white hover:bg-secondary-hover'
                                                }`}
                                            >
                                                <ChevronLeft className="w-4 h-4 flex-shrink-0" />
                                                <span className="hidden sm:inline">Equipa Anterior</span>
                                                <span className="sm:hidden">Anterior</span>
                                            </button>

                                            <span className="text-xs sm:text-sm text-gray-600 whitespace-nowrap px-1 sm:px-2 flex-shrink-0">
                                                {availableBosses.findIndex(b => b.id === boss.id) + 1} de {availableBosses.length}
                                            </span>

                                            <button
                                                onClick={handleNext}
                                                disabled={shouldDisableRightArrow()}
                                                className={`flex items-center gap-1 sm:gap-2 px-2 sm:px-3 md:px-4 py-2 rounded-lg text-xs sm:text-sm font-medium transition-colors flex-shrink-0 ${
                                                    shouldDisableRightArrow()
                                                        ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                        : 'bg-lf-blue text-white hover:bg-secondary-hover'
                                                }`}
                                            >
                                                <span className="hidden sm:inline">Próxima Equipa</span>
                                                <span className="sm:hidden">Próxima</span>
                                                <ChevronRight className="w-4 h-4 flex-shrink-0" />
                                            </button>
                                        </div>
                                    )}
                                </div>

                                {filteredSubordinates.length === 0 ? (
                                    <div className="flex items-center justify-center p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500 flex-1">
                                        {searchQuery.trim() ?
                                            `Nenhum ${getSubordinateTitle(boss.role_name)} encontrado para "${searchQuery}".` :
                                            'Nenhum membro da equipa encontrado.'
                                        }
                                    </div>
                                ) : (
                                    <>
                                        <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 flex-1 content-start">
                                            {paginatedSubordinates.map(member => (
                                                <div key={member.id}>
                                                    {renderSubordinateCard(member)}
                                                </div>
                                            ))}
                                        </div>

                                        {/* Pagination Controls */}
                                        {totalPages > 1 && (
                                            <div className="mt-6 pt-4 border-t border-gray-200">
                                                {/* Mobile Layout - Stacked */}
                                                <div className="lg:hidden space-y-3">
                                                    {/* Page Info */}
                                                    <div className="text-center">
                                                        <div className="text-sm text-gray-600 mb-1">
                                                            Página {currentPage} de {totalPages}
                                                        </div>
                                                        <div className="text-xs text-gray-400">
                                                            ({filteredSubordinates.length} {getSubordinateTitle(boss.role_name).toLowerCase()}s)
                                                        </div>
                                                    </div>

                                                    {/* Navigation Buttons */}
                                                    <div className="flex gap-3 justify-center">
                                                        <button
                                                            onClick={handlePreviousPage}
                                                            disabled={currentPage === 1}
                                                            className={`flex items-center gap-1 px-3 py-2 rounded-lg text-sm font-medium transition-colors ${
                                                                currentPage === 1
                                                                    ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                                    : 'bg-lf-blue text-white hover:bg-secondary-hover'
                                                            }`}
                                                        >
                                                            <ChevronLeft className="w-4 h-4" />
                                                            <span className="hidden sm:inline">Anterior</span>
                                                        </button>

                                                        <button
                                                            onClick={handleNextPage}
                                                            disabled={currentPage === totalPages}
                                                            className={`flex items-center gap-1 px-3 py-2 rounded-lg text-sm font-medium transition-colors ${
                                                                currentPage === totalPages
                                                                    ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                                    : 'bg-lf-blue text-white hover:bg-secondary-hover'
                                                            }`}
                                                        >
                                                            <span className="hidden sm:inline">Seguinte</span>
                                                            <ChevronRight className="w-4 h-4" />
                                                        </button>
                                                    </div>
                                                </div>

                                                {/* Desktop Layout - Horizontal */}
                                                <div className="hidden lg:flex items-center justify-center gap-4">
                                                    <button
                                                        onClick={handlePreviousPage}
                                                        disabled={currentPage === 1}
                                                        className={`flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-colors ${
                                                            currentPage === 1
                                                                ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                                : 'bg-lf-blue text-white hover:bg-secondary-hover'
                                                        }`}
                                                    >
                                                        <ChevronLeft className="w-4 h-4" />
                                                        Anterior
                                                    </button>

                                                    <div className="flex items-center gap-2">
                                                        <span className="text-sm text-gray-600">
                                                            Página {currentPage} de {totalPages}
                                                        </span>
                                                        <span className="text-xs text-gray-400">
                                                            ({filteredSubordinates.length} {getSubordinateTitle(boss.role_name).toLowerCase()}s)
                                                        </span>
                                                    </div>

                                                    <button
                                                        onClick={handleNextPage}
                                                        disabled={currentPage === totalPages}
                                                        className={`flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-colors ${
                                                            currentPage === totalPages
                                                                ? 'bg-gray-100 text-gray-400 cursor-not-allowed'
                                                                : 'bg-lf-blue text-white hover:bg-secondary-hover'
                                                        }`}
                                                    >
                                                        Seguinte
                                                        <ChevronRight className="w-4 h-4" />
                                                    </button>
                                                </div>
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        </div>
                    </div>
                </div>

                {/* Desktop Right Arrow - Only show on large screens */}
                <div className="hidden lg:block">
                    <RightArrow
                        onClick={handleNext}
                        disabled={shouldDisableRightArrow()}
                    />
                </div>
            </div>
        </div>
    );
}

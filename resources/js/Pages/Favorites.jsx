import { Head, Link, router } from "@inertiajs/react";
import { useState, useEffect } from "react";
import { FaHeart, FaChevronLeft, FaChevronRight } from "react-icons/fa";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import { HouseIcon, BedIcon, ShowerIcon } from "@/Components/PropertyIcons";
import { areaLabel, priceLabel, roomCountLabel } from "@/lib/propertyDisplay";

export default function Favorites({ houses: initialHouses }) {
    const [loadFailed, setLoadFailed] = useState(false);
    const [reloadKey, setReloadKey] = useState(0);
    const [favorites, setFavorites] = useState(initialHouses || []);
    const [currentImageIndex, setCurrentImageIndex] = useState({});
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        // Load favorites from localStorage
        const savedFavorites = localStorage.getItem('realEstateFavorites');
        const favoriteIds = savedFavorites ? JSON.parse(savedFavorites) : [];

        if (favoriteIds.length === 0) {
            setFavorites([]);
            return;
        }

        // If we don't have houses yet, fetch them
        if (!initialHouses || initialHouses.length === 0) {
            setLoading(true);
            fetch(route('favorites') + '?ids=' + favoriteIds.join(','))
                .then(res => res.json())
                .then(data => {
                    setFavorites(data.houses || []);
                    setLoading(false);
                })
                .catch(() => {
                    // LF-100369 D8 — falhar não é «sem favoritos».
                    setLoadFailed(true);
                    setLoading(false);
                });
        }
    }, [initialHouses, reloadKey]);

    const toggleFavorite = (propertyId) => {
        const savedFavorites = localStorage.getItem('realEstateFavorites');
        const favoriteIds = savedFavorites ? JSON.parse(savedFavorites) : [];
        const newFavorites = favoriteIds.filter(id => id !== propertyId);
        localStorage.setItem('realEstateFavorites', JSON.stringify(newFavorites));
        setFavorites(favorites.filter(p => p.id !== propertyId));
    };

    const navigateImage = (propertyId, direction) => {
        const property = favorites.find(p => p.id === propertyId);
        if (!property || !property.images) return;

        const currentIndex = currentImageIndex[propertyId] || 0;
        const totalImages = property.images.length;

        let newIndex;
        if (direction === 'prev') {
            newIndex = currentIndex === 0 ? totalImages - 1 : currentIndex - 1;
        } else {
            newIndex = currentIndex === totalImages - 1 ? 0 : currentIndex + 1;
        }

        setCurrentImageIndex((prev) => ({
            ...prev,
            [propertyId]: newIndex,
        }));
    };

    const getCurrentImage = (property) => {
        if (!property.images || property.images.length === 0) {
            return property.images?.[0] || '/img/house/house-2.png';
        }
        const index = currentImageIndex[property.id] || 0;
        return property.images[index] || property.images[0];
    };

    if (loading) {
        return (
            <>
                <Head title="Favoritos" />
                <div className="min-h-screen flex items-center justify-center">
                    <p className="text-neutral-600">A carregar...</p>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Favoritos" />
            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <header className="z-20 flex justify-between items-center px-4 sm:px-6 lg:px-8 xl:px-[50px] pt-6 sm:pt-8 lg:pt-10 pb-4">
                    <Link href={route("real-estate")}>
                        <ApplicationLogo
                            src="img/logo-black.svg"
                            className="w-auto h-12 sm:h-16 lg:h-20"
                        />
                    </Link>
                    <Link href={route("login")} aria-label="Iniciar sessão para ver os favoritos" className="inline-flex p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent">
                        <FaHeart className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-accent-ink fill-accent hover:text-primary transition-colors" />
                    </Link>
                </header>

                {/* Warning Banner */}
                <div className="bg-yellow-50 border-l-4 border-yellow-400 p-4 mx-4 sm:mx-6 lg:mx-8 xl:mx-12 mb-6">
                    <div className="flex">
                        <div className="flex-shrink-0">
                            <svg className="h-5 w-5 text-yellow-400" viewBox="0 0 20 20" fill="currentColor">
                                <path fillRule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clipRule="evenodd" />
                            </svg>
                        </div>
                        <div className="ml-3">
                            <p className="text-sm text-yellow-700">
                                <strong>Aviso:</strong> Os favoritos são guardados localmente no seu navegador. Se limpar os dados do navegador ou usar outro dispositivo, os favoritos serão perdidos.
                            </p>
                        </div>
                    </div>
                </div>

                {/* Content */}
                <main className="flex-1 px-4 sm:px-6 lg:px-8 xl:px-12 pb-8 lg:pb-12">
                    <div className="max-w-7xl mx-auto">
                        <div className="mb-8">
                            <Link href={route("real-estate")}>
                                <button className="bg-primary hover:bg-neutral-700 text-white px-6 py-2.5 rounded-lg font-medium transition-colors mb-4">
                                    ← Voltar
                                </button>
                            </Link>
                            <h1 className="text-3xl sm:text-4xl lg:text-5xl font-bold text-neutral-900">
                                Favoritos
                            </h1>
                        </div>

                        {loadFailed ? (
                            <div role="alert" className="text-center py-16">
                                <p className="text-neutral-700 text-lg mb-4">
                                    Não foi possível carregar os seus favoritos.
                                </p>
                                <PrimaryButton type="button" onClick={() => { setLoadFailed(false); setReloadKey((k) => k + 1); }}>
                                    Tentar de novo
                                </PrimaryButton>
                            </div>
                        ) : favorites.length === 0 ? (
                            <div className="text-center py-16">
                                <FaHeart className="w-16 h-16 text-neutral-300 mx-auto mb-4" />
                                <p className="text-neutral-600 text-lg mb-4">
                                    Ainda não tem propriedades favoritas.
                                </p>
                                <PrimaryButton href={route("real-estate")}>
                                    Explorar Propriedades
                                </PrimaryButton>
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-3 gap-6 sm:gap-8">
                                {favorites.map((property) => (
                                    <div
                                        key={property.id}
                                        onClick={() => router.visit(route('property-details', property.id))}
                                        className="bg-white rounded-2xl overflow-hidden shadow-below flex flex-col cursor-pointer"
                                    >
                                        {/* Wrapper for Image and Details */}
                                        <div className="relative lg:overflow-visible">
                                            {/* Property Image */}
                                            <div className="h-48 sm:h-56 lg:h-64 relative">
                                                <img
                                                    src={getCurrentImage(property)}
                                                    alt={property.property_type || property.type}
                                                    className="w-full h-full object-cover transition-opacity duration-300"
                                                />
                                                {/* Heart Icon */}
                                                <button
                                                    onClick={(e) => {
                                                        e.stopPropagation();
                                                        toggleFavorite(property.id);
                                                    }}
                                                    className="absolute top-3 right-3 bg-white rounded-full p-2 hover:bg-primary-light transition-colors z-10"
                                                >
                                                    <FaHeart className="w-4 h-4 sm:w-5 sm:h-5 text-accent-ink fill-accent" />
                                                </button>
                                                {/* Navigation Arrows */}
                                                {property.images && property.images.length > 1 && (
                                                    <>
                                                        <button
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                navigateImage(property.id, 'prev');
                                                            }}
                                                            className="absolute left-3 top-1/2 -translate-y-1/2 bg-white hover:bg-primary-light rounded-full p-2 shadow-lg transition-all border border-neutral-200 flex items-center justify-center z-10"
                                                        >
                                                            <FaChevronLeft className="w-4 h-4 sm:w-5 sm:h-5 text-neutral-900" />
                                                        </button>
                                                        <button
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                navigateImage(property.id, 'next');
                                                            }}
                                                            className="absolute right-3 top-1/2 -translate-y-1/2 bg-white hover:bg-primary-light rounded-full p-2 shadow-lg transition-all border border-neutral-200 flex items-center justify-center z-10"
                                                        >
                                                            <FaChevronRight className="w-4 h-4 sm:w-5 sm:h-5 text-neutral-900" />
                                                        </button>
                                                    </>
                                                )}
                                            </div>

                                            {/* Property Details - White Section */}
                                            <div className="bg-white p-4 xl:pr-40 relative z-0 flex items-start justify-between gap-4">
                                                <div className="flex-1">
                                                    <h3 className="text-2xl sm:text-3xl font-bold text-neutral-900 mb-2">
                                                        {priceLabel(property)}
                                                    </h3>
                                                    <p className="text-neutral-900 text-sm sm:text-base">
                                                        {property.location}
                                                    </p>
                                                </div>
                                                {/* Agent Photo - Mobile/Tablet only */}
                                                {property.agent_photo && (
                                                    <div className="lg:hidden flex-shrink-0">
                                                        <img
                                                            src={property.agent_photo}
                                                            alt="Agent"
                                                            className="w-16 h-16 rounded-full border-2 border-white shadow-lg object-contain"
                                                        />
                                                    </div>
                                                )}
                                            </div>

                                            {/* Agent Photo - Desktop only */}
                                            {property.agent_photo && (
                                                <div className="hidden lg:block absolute bottom-0 right-4 z-20">
                                                    <img
                                                        src={property.agent_photo}
                                                        alt="Agent"
                                                        className="w-32 h-auto object-cover drop-shadow-2xl"
                                                    />
                                                </div>
                                            )}
                                        </div>

                                        {/* Colored Section */}
                                        <div className={`p-4 sm:p-6 flex-1 flex flex-col ${
                                            property.is_highlighted ? "justify-between" : "justify-start gap-4"
                                        } ${property.is_highlighted ? "bg-accent text-accent-foreground" : "bg-primary text-white"}`}>
                                            <div className="flex items-center justify-between">
                                                <p className="text-inherit font-bold text-base sm:text-lg">
                                                    {property.property_type || property.type}
                                                </p>

                                                {property.is_highlighted && (
                                                    <div className="flex items-center gap-4 sm:gap-6 text-inherit text-sm sm:text-base">
                                                        {/* Sem área preenchida a estatística desaparece — LF-100295. */}
                                                        {areaLabel(property) && (
                                                            <div className="flex items-center gap-1.5 sm:gap-2">
                                                                <HouseIcon className="w-4 h-4 sm:w-5 sm:h-5 text-inherit" />
                                                                <span>{areaLabel(property)}</span>
                                                            </div>
                                                        )}
                                                        {/* Sem quartos preenchidos a estatística desaparece — LF-100301. */}
                                                        {roomCountLabel(property.bedrooms) && (
                                                            <div className="flex items-center gap-1.5 sm:gap-2">
                                                                <BedIcon className="w-4 h-4 sm:w-5 sm:h-5 text-inherit" />
                                                                <span>{roomCountLabel(property.bedrooms)}</span>
                                                            </div>
                                                        )}
                                                        {roomCountLabel(property.bathrooms) && (
                                                            <div className="flex items-center gap-1.5 sm:gap-2">
                                                                <ShowerIcon className="w-4 h-4 sm:w-5 sm:h-5 text-inherit" />
                                                                <span>{roomCountLabel(property.bathrooms)}</span>
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </div>

                                            {property.is_highlighted ? (
                                                <div className="mt-3">
                                                    <span className="text-xs sm:text-sm font-bold px-2 sm:px-3 py-1 rounded bg-white text-neutral-900">
                                                        {property.highlight_message || "Destaque"}
                                                    </span>
                                                </div>
                                            ) : (
                                                <div className="flex items-center gap-4 sm:gap-6 text-white text-sm sm:text-base mt-auto">
                                                    {/* Sem área preenchida a estatística desaparece — LF-100295. */}
                                                    {areaLabel(property) && (
                                                        <div className="flex items-center gap-1.5 sm:gap-2">
                                                            <HouseIcon className="w-4 h-4 sm:w-5 sm:h-5 text-white" />
                                                            <span>{areaLabel(property)}</span>
                                                        </div>
                                                    )}
                                                    {/* Sem quartos preenchidos a estatística desaparece — LF-100301. */}
                                                    {roomCountLabel(property.bedrooms) && (
                                                        <div className="flex items-center gap-1.5 sm:gap-2">
                                                            <BedIcon className="w-4 h-4 sm:w-5 sm:h-5 text-white" />
                                                            <span>{roomCountLabel(property.bedrooms)}</span>
                                                        </div>
                                                    )}
                                                    {roomCountLabel(property.bathrooms) && (
                                                        <div className="flex items-center gap-1.5 sm:gap-2">
                                                            <ShowerIcon className="w-4 h-4 sm:w-5 sm:h-5 text-white" />
                                                            <span>{roomCountLabel(property.bathrooms)}</span>
                                                        </div>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </main>

                <GuestFooter variant="real-estate" />
            </div>
        </>
    );
}


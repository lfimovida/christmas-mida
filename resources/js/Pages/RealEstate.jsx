import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { FaUser, FaPhone, FaHeart, FaChevronLeft, FaChevronRight } from "react-icons/fa";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";

export default function RealEstate() {
    const [searchTab, setSearchTab] = useState("buy"); // "buy" or "rent"
    const [location, setLocation] = useState("Vila Real");
    const [propertyType, setPropertyType] = useState("Duplex T5");
    const [priceRange, setPriceRange] = useState("150.000€ - 250.000€");
    const [favorites, setFavorites] = useState(new Set()); // Track favorited properties
    const [displayCount, setDisplayCount] = useState(6); // Number of properties to display
    const [currentImageIndex, setCurrentImageIndex] = useState({}); // Track current image index for each property

    // TODO: Replace with API call when backend is ready
    // Example: const { data: properties } = useQuery('properties', fetchProperties);
    const getProperties = () => {
        // This function will be replaced with API call
        return [
        {
            id: 1,
            images: ["img/house/house-2.png", "img/house/house-3.png", "img/house/house-4.png"],
            price: "240.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T3",
            area: "108 m²",
            bedrooms: 3,
            bathrooms: 2,
            agent: "img/house/PAULO REIS.png",
            priceDrop: false,
        },
        {
            id: 2,
            images: ["img/house/house-3.png", "img/house/house-2.png", "img/house/house-4.png"],
            price: "280.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T3",
            area: "120 m²",
            bedrooms: 3,
            bathrooms: 2,
            agent: "img/house/Tiago todo.png",
            priceDrop: true,
        },
        {
            id: 3,
            images: ["img/house/house-4.png", "img/house/house-2.png", "img/house/house-3.png"],
            price: "195.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T2",
            area: "95 m²",
            bedrooms: 2,
            bathrooms: 1,
            agent: "img/house/BICHO.png",
            priceDrop: false,
        },
        {
            id: 4,
            images: ["img/house/house-2.png", "img/house/house-3.png", "img/house/house-4.png"],
            price: "320.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T4",
            area: "150 m²",
            bedrooms: 4,
            bathrooms: 3,
            agent: "img/house/PAULO REIS.png",
            priceDrop: true,
        },
        {
            id: 5,
            images: ["img/house/house-3.png", "img/house/house-4.png", "img/house/house-2.png"],
            price: "180.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T2",
            area: "90 m²",
            bedrooms: 2,
            bathrooms: 1,
            agent: "img/house/Tiago todo.png",
            priceDrop: false,
        },
        {
            id: 6,
            images: ["img/house/house-4.png", "img/house/house-2.png", "img/house/house-3.png"],
            price: "350.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T5",
            area: "180 m²",
            bedrooms: 5,
            bathrooms: 4,
            agent: "img/house/BICHO.png",
            priceDrop: false,
        },
        {
            id: 7,
            images: ["img/house/house-2.png", "img/house/house-3.png", "img/house/house-4.png"],
            price: "220.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T3",
            area: "110 m²",
            bedrooms: 3,
            bathrooms: 2,
            agent: "img/house/PAULO REIS.png",
            priceDrop: true,
        },
        {
            id: 8,
            images: ["img/house/house-3.png", "img/house/house-4.png", "img/house/house-2.png"],
            price: "290.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T3",
            area: "125 m²",
            bedrooms: 3,
            bathrooms: 2,
            agent: "img/house/Tiago todo.png",
            priceDrop: false,
        },
        {
            id: 9,
            images: ["img/house/house-4.png", "img/house/house-2.png", "img/house/house-3.png"],
            price: "200.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T2",
            area: "98 m²",
            bedrooms: 2,
            bathrooms: 1,
            agent: "img/house/BICHO.png",
            priceDrop: true,
        },
        {
            id: 10,
            images: ["img/house/house-2.png", "img/house/house-3.png", "img/house/house-4.png"],
            price: "380.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T4",
            area: "160 m²",
            bedrooms: 4,
            bathrooms: 3,
            agent: "img/house/PAULO REIS.png",
            priceDrop: false,
        },
        {
            id: 11,
            images: ["img/house/house-3.png", "img/house/house-4.png", "img/house/house-2.png"],
            price: "250.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T3",
            area: "115 m²",
            bedrooms: 3,
            bathrooms: 2,
            agent: "img/house/Tiago todo.png",
            priceDrop: true,
        },
        {
            id: 12,
            images: ["img/house/house-4.png", "img/house/house-2.png", "img/house/house-3.png"],
            price: "170.000€",
            location: "Pt - Vila Real, Parada de Cunhos",
            type: "Moradia T2",
            area: "88 m²",
            bedrooms: 2,
            bathrooms: 1,
            agent: "img/house/BICHO.png",
            priceDrop: false,
        },
        ];
    };

    const properties = getProperties();
    const displayedProperties = properties.slice(0, displayCount);
    const hasMoreProperties = properties.length > displayCount;

    const loadMore = () => {
        setDisplayCount((prev) => prev + 6);
    };

    const navigateImage = (propertyId, direction) => {
        const property = properties.find(p => p.id === propertyId);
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
        if (!property.images) return property.image || property.images[0];
        const index = currentImageIndex[property.id] || 0;
        return property.images[index];
    };

    const toggleFavorite = (propertyId) => {
        setFavorites((prev) => {
            const newFavorites = new Set(prev);
            if (newFavorites.has(propertyId)) {
                newFavorites.delete(propertyId);
            } else {
                newFavorites.add(propertyId);
            }
            return newFavorites;
        });
        // TODO: Add API call to save favorite when backend is ready
        // Example: await api.post(`/properties/${propertyId}/favorite`);
    };

    const handleSearch = (e) => {
        e.preventDefault();
        // Handle search logic here
        console.log("Searching:", { searchTab, location, propertyType, priceRange });
    };

    return (
        <>
            <Head title="Imobiliário" />
            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Hero Section */}
                <section className="relative min-h-[100dvh] flex flex-col">
                    {/* Background Image */}
                    <div
                        style={{
                            backgroundImage: "url(img/house/house-1.png)",
                            backgroundSize: "cover",
                            backgroundPosition: "center",
                            backgroundRepeat: "no-repeat",
                            filter: "grayscale(100%)",
                        }}
                        className="absolute inset-0"
                    ></div>
                    <div className="absolute inset-0 bg-neutral-900 opacity-50"></div>

                    {/* Header */}
                    <div className="z-20 flex justify-between items-center px-4 sm:px-6 lg:px-8 xl:px-[50px] pt-6 sm:pt-8 lg:pt-10">
                        {/* Logo no lado esquerdo */}
                        <div className="flex-shrink-0">
                            <Link href={route("welcome")}>
                                <ApplicationLogo
                                    src="img/logo.png"
                                    className="w-auto h-12 sm:h-16 lg:h-20"
                                />
                            </Link>
                        </div>
                        {/* Ícone de usuário no lado direito */}
                        <div className="flex-shrink-0">
                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white hover:text-primary transition-colors" />
                            </Link>
                        </div>
                    </div>

                    {/* Content */}
                    <div className="z-10 flex flex-col items-center lg:items-start justify-center flex-1 max-w-7xl mx-auto w-full px-4 sm:px-6 lg:px-8 xl:px-12 pb-8 lg:pb-12 xl:pb-16">
                        {/* Main Headline */}
                        <h1 className="text-white text-4xl sm:text-5xl lg:text-6xl xl:text-7xl font-extrabold text-center lg:text-left mb-4 sm:mb-6">
                            Encontra a casa
                            <br />
                            dos teus <span className="text-primary">sonhos</span> hoje!
                        </h1>
                        <p className="text-white text-base sm:text-lg lg:text-xl text-center lg:text-left mb-8 sm:mb-10 lg:mb-12">
                            O Grupo L&F tem propriedades para venda em +19 países
                        </p>

                        {/* Tabs - Desktop only */}
                        <div className="hidden lg:flex gap-2 mb-0 w-full max-w-6xl items-end">
                            <button
                                onClick={() => setSearchTab("buy")}
                                className={`flex-1 max-w-[280px] px-4 rounded-t-lg font-medium text-sm sm:text-base transition-all h-[48px] sm:h-[56px] flex items-center justify-center ${
                                    searchTab === "buy"
                                        ? "bg-neutral-100 text-neutral-900 border-b-4 border-primary"
                                        : "bg-white text-neutral-900 hover:bg-neutral-100"
                                }`}
                            >
                                Para comprar
                            </button>
                            <button
                                onClick={() => setSearchTab("rent")}
                                className={`flex-1 max-w-[280px] px-4 rounded-t-lg font-medium text-sm sm:text-base transition-all h-[48px] sm:h-[56px] flex items-center justify-center ${
                                    searchTab === "rent"
                                        ? "bg-neutral-100 text-neutral-900 border-b-4 border-primary"
                                        : "bg-white text-neutral-900 hover:bg-neutral-100"
                                }`}
                            >
                                Para arrendar
                            </button>
                        </div>

                        {/* Search Form and CTA Card Container */}
                        <div className="flex flex-col lg:flex-row items-stretch gap-4 sm:gap-6 w-full max-w-6xl">
                            {/* Search Form */}
                            <div className="bg-white rounded-b-2xl rounded-tr-2xl shadow-lg p-4 sm:p-6 flex-1 flex flex-col justify-center">
                                {/* Tabs - Mobile only */}
                                <div className="flex lg:hidden gap-2 mb-4">
                                    <button
                                        onClick={() => setSearchTab("buy")}
                                        className={`flex-1 px-4 py-2.5 rounded-lg font-medium text-sm transition-all ${
                                            searchTab === "buy"
                                                ? "bg-neutral-100 text-neutral-900 border-b-4 border-primary"
                                                : "bg-white text-neutral-900 hover:bg-neutral-100"
                                        }`}
                                    >
                                        Para comprar
                                    </button>
                                    <button
                                        onClick={() => setSearchTab("rent")}
                                        className={`flex-1 px-4 py-2.5 rounded-lg font-medium text-sm transition-all ${
                                            searchTab === "rent"
                                                ? "bg-neutral-100 text-neutral-900 border-b-4 border-primary"
                                                : "bg-white text-neutral-900 hover:bg-neutral-100"
                                        }`}
                                    >
                                        Para arrendar
                                    </button>
                                </div>
                                {/* Form Fields with Labels */}
                                <form onSubmit={handleSearch}>
                                    <div className="flex flex-col lg:flex-row gap-4 items-end">
                                        {/* Localidade */}
                                        <div className="flex flex-col flex-1 w-full lg:w-auto">
                                            <label className="text-sm font-medium text-neutral-700 mb-2">
                                                Localidade
                                            </label>
                                            <select
                                                value={location}
                                                onChange={(e) => setLocation(e.target.value)}
                                                className="w-full px-4 py-2.5 sm:py-3 border border-neutral-100 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm sm:text-base appearance-none bg-white"
                                                style={{
                                                    backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                    backgroundPosition: "right 0.5rem center",
                                                    backgroundRepeat: "no-repeat",
                                                    backgroundSize: "1.5em 1.5em",
                                                    paddingRight: "2.5rem"
                                                }}
                                            >
                                                <option>Vila Real</option>
                                                <option>Porto</option>
                                                <option>Lisboa</option>
                                                <option>Braga</option>
                                            </select>
                                        </div>

                                        {/* Tipologia do imóvel */}
                                        <div className="flex flex-col flex-1 w-full lg:w-auto">
                                            <label className="text-sm font-medium text-neutral-700 mb-2">
                                                Tipologia do imóvel
                                            </label>
                                            <select
                                                value={propertyType}
                                                onChange={(e) => setPropertyType(e.target.value)}
                                                className="w-full px-4 py-2.5 sm:py-3 border border-neutral-100 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm sm:text-base appearance-none bg-white"
                                                style={{
                                                    backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                    backgroundPosition: "right 0.5rem center",
                                                    backgroundRepeat: "no-repeat",
                                                    backgroundSize: "1.5em 1.5em",
                                                    paddingRight: "2.5rem"
                                                }}
                                            >
                                                <option>Duplex T5</option>
                                                <option>Moradia T3</option>
                                                <option>Moradia T4</option>
                                                <option>Apartamento T2</option>
                                                <option>Apartamento T3</option>
                                            </select>
                                        </div>

                                        {/* Preço com Botão */}
                                        <div className="flex flex-col flex-1 w-full lg:w-auto">
                                            <label className="text-sm font-medium text-neutral-700 mb-2">
                                                Preço
                                            </label>
                                            <div className="flex flex-col lg:flex-row gap-2">
                                                <select
                                                    value={priceRange}
                                                    onChange={(e) => setPriceRange(e.target.value)}
                                                    className="w-full lg:flex-1 px-4 py-2.5 sm:py-3 border border-neutral-100 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm sm:text-base appearance-none bg-white lg:min-w-[180px]"
                                                    style={{
                                                        backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                        backgroundPosition: "right 0.5rem center",
                                                        backgroundRepeat: "no-repeat",
                                                        backgroundSize: "1.5em 1.5em",
                                                        paddingRight: "2.5rem"
                                                    }}
                                                >
                                                    <option>150.000€ - 250.000€</option>
                                                    <option>250.000€ - 350.000€</option>
                                                    <option>350.000€ - 500.000€</option>
                                                    <option>500.000€+</option>
                                                </select>
                                                <PrimaryButton
                                                    type="submit"
                                                    disableHoverScale={true}
                                                >
                                                    Pesquisar
                                                </PrimaryButton>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            </div>

                            {/* Call to Action Card - Ao lado direito */}
                            <div className="bg-white rounded-2xl shadow-lg p-4 sm:p-6 flex items-center gap-4 sm:gap-6 w-full lg:w-auto lg:min-w-[280px] flex-shrink-0">
                                <div className="bg-primary rounded-full p-3 sm:p-4 flex-shrink-0">
                                    <FaPhone className="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                                </div>
                                <div className="flex flex-col">
                                    <p className="text-neutral-600 text-sm sm:text-base mb-1">
                                        Muita burocracia?
                                    </p>
                                    <p className="text-neutral-900 font-bold text-base sm:text-lg">
                                        Fala connosco
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* Statistics Section */}
                <section className="py-8 sm:py-12 lg:py-16 px-4 sm:px-6 lg:px-8 xl:px-12">
                    <div className="max-w-6xl mx-auto grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-6">
                        {/* Card 1 */}
                        <div
                            className="relative rounded-2xl overflow-hidden h-48 sm:h-56 lg:h-64 flex items-center justify-center"
                            style={{
                                backgroundImage: "url(img/house/house-2.png)",
                                backgroundSize: "cover",
                                backgroundPosition: "center",
                            }}
                        >
                            <div className="absolute inset-0 bg-primary opacity-80"></div>
                            <div className="relative z-10 text-center px-4">
                                <h3 className="text-white text-2xl sm:text-3xl lg:text-4xl font-bold">
                                    10.000 Clientes Satisfeitos
                                </h3>
                            </div>
                        </div>

                        {/* Card 2 */}
                        <div
                            className="relative rounded-2xl overflow-hidden h-48 sm:h-56 lg:h-64 flex items-center justify-center"
                            style={{
                                backgroundImage: "url(img/house/house-3.png)",
                                backgroundSize: "cover",
                                backgroundPosition: "center",
                                filter: "grayscale(100%)",
                            }}
                        >
                            <div className="absolute inset-0 bg-neutral-800 opacity-80"></div>
                            <div className="relative z-10 text-center px-4">
                                <h3 className="text-white text-2xl sm:text-3xl lg:text-4xl font-bold">
                                    + 5.000 Propriedades de Luxo
                                </h3>
                            </div>
                        </div>

                        {/* Card 3 */}
                        <div className="bg-neutral-100 rounded-2xl h-48 sm:h-56 lg:h-64 flex items-center justify-center">
                            <div className="text-center px-4">
                                <h3 className="text-neutral-900 text-2xl sm:text-3xl lg:text-4xl font-bold">
                                    7 anos de experiência
                                </h3>
                            </div>
                        </div>
                    </div>
                </section>

                {/* Novidades Section */}
                <section className="py-8 sm:py-12 lg:py-16 px-4 sm:px-6 lg:px-8 xl:px-12 bg-neutral-50">
                    <div className="max-w-7xl mx-auto">
                        <h2 className="text-3xl sm:text-4xl lg:text-5xl font-bold text-neutral-900 mb-8 sm:mb-10 lg:mb-12">
                            Novidades
                        </h2>

                        {/* Properties Grid */}
                        <div className="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-3 gap-6 sm:gap-8">
                            {displayedProperties.map((property) => (
                                <div
                                    key={property.id}
                                    className="bg-white rounded-2xl overflow-hidden shadow-below flex flex-col cursor-pointer"
                                >
                                    {/* Wrapper for Image and Details with relative positioning */}
                                    <div className="relative lg:overflow-visible">
                                        {/* Property Image */}
                                        <div className="h-48 sm:h-56 lg:h-64 relative">
                                            <img
                                                src={getCurrentImage(property)}
                                                alt={property.type}
                                                className="w-full h-full object-cover transition-opacity duration-300"
                                            />
                                            {/* Heart Icon */}
                                            <button
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    toggleFavorite(property.id);
                                                }}
                                                className="absolute top-3 right-3 bg-white rounded-full p-2 hover:bg-neutral-50 transition-colors z-10"
                                            >
                                                <FaHeart className={`w-4 h-4 sm:w-5 sm:h-5 transition-colors ${
                                                    favorites.has(property.id) ? "text-primary fill-primary" : "text-neutral-600"
                                                }`} />
                                            </button>
                                            {/* Navigation Arrows */}
                                            {property.images && property.images.length > 1 && (
                                                <>
                                                    {/* Left Arrow */}
                                                    <button
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            navigateImage(property.id, 'prev');
                                                        }}
                                                        className="absolute left-3 top-1/2 -translate-y-1/2 bg-white hover:bg-neutral-50 rounded-full p-2 shadow-lg transition-all border border-neutral-200 flex items-center justify-center z-10"
                                                    >
                                                        <FaChevronLeft className="w-4 h-4 sm:w-5 sm:h-5 text-neutral-900" />
                                                    </button>
                                                    {/* Right Arrow */}
                                                    <button
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            navigateImage(property.id, 'next');
                                                        }}
                                                        className="absolute right-3 top-1/2 -translate-y-1/2 bg-white hover:bg-neutral-50 rounded-full p-2 shadow-lg transition-all border border-neutral-200 flex items-center justify-center z-10"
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
                                                    {property.price}
                                                </h3>
                                                <p className="text-neutral-900 text-sm sm:text-base">
                                                    {property.location}
                                                </p>
                                            </div>
                                            {/* Agent Photo - Mobile/Tablet only */}
                                            <div className="lg:hidden flex-shrink-0">
                                                <img
                                                    src={property.agent}
                                                    alt="Agent"
                                                    className="w-16 h-16 rounded-full border-2 border-white shadow-lg object-contain"
                                                />
                                            </div>
                                        </div>

                                        {/* Agent Photo - Desktop only (>=lg) */}
                                        <div className="hidden lg:block absolute bottom-0 right-4 z-20">
                                            <img
                                                src={property.agent}
                                                alt="Agent"
                                                className="w-32 h-auto object-cover drop-shadow-2xl"
                                            />
                                        </div>
                                    </div>

                                    {/* Colored Section - Type, Badge and Icons */}
                                    <div className={`p-4 sm:p-6 flex-1 flex flex-col ${
                                        property.priceDrop ? "justify-between" : "justify-start gap-4"
                                    } ${favorites.has(property.id) ? "bg-primary" : "bg-neutral-800"}`}>
                                        {/* Top section: Type and Icons (when badge exists) */}
                                        <div className="flex items-center justify-between">
                                            <p className="text-white font-bold text-base sm:text-lg">
                                                {property.type}
                                            </p>

                                            {/* Property Features Icons - Top right when badge exists */}
                                            {property.priceDrop && (
                                            <div className="flex items-center gap-4 sm:gap-6 text-white text-sm sm:text-base">
                                                <div className="flex items-center gap-1.5 sm:gap-2">
                                                    <img src="img/house/house.svg" alt="Area" className="w-4 h-4 sm:w-5 sm:h-5" />
                                                    <span>{property.area}</span>
                                                </div>
                                                <div className="flex items-center gap-1.5 sm:gap-2">
                                                    <img src="img/house/bed.svg" alt="Bedrooms" className="w-4 h-4 sm:w-5 sm:h-5" />
                                                    <span>{property.bedrooms}</span>
                                                </div>
                                                <div className="flex items-center gap-1.5 sm:gap-2">
                                                    <img src="img/house/shower.svg" alt="Bathrooms" className="w-4 h-4 sm:w-5 sm:h-5" />
                                                    <span>{property.bathrooms}</span>
                                                </div>
                                            </div>
                                            )}
                                        </div>

                                        {/* Bottom section: Icons (when no badge) or Badge (when badge exists) */}
                                        {property.priceDrop ? (
                                            /* Badge at the bottom when present */
                                            <div className="mt-3">
                                                <span className={`text-xs sm:text-sm font-bold px-2 sm:px-3 py-1 rounded ${
                                                    favorites.has(property.id)
                                                        ? "bg-white text-primary"
                                                        : "bg-white text-neutral-900"
                                                }`}>
                                                    Descida de Preço
                                                </span>
                                            </div>
                                        ) : (
                                            /* Icons at the bottom when no badge */
                                            <div className="flex items-center gap-4 sm:gap-6 text-white text-sm sm:text-base mt-auto">
                                                <div className="flex items-center gap-1.5 sm:gap-2">
                                                    <img src="img/house/house.svg" alt="Area" className="w-4 h-4 sm:w-5 sm:h-5" />
                                                    <span>{property.area}</span>
                                                </div>
                                                <div className="flex items-center gap-1.5 sm:gap-2">
                                                    <img src="img/house/bed.svg" alt="Bedrooms" className="w-4 h-4 sm:w-5 sm:h-5" />
                                                    <span>{property.bedrooms}</span>
                                                </div>
                                                <div className="flex items-center gap-1.5 sm:gap-2">
                                                    <img src="img/house/shower.svg" alt="Bathrooms" className="w-4 h-4 sm:w-5 sm:h-5" />
                                                    <span>{property.bathrooms}</span>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>

                        {/* Load More Button */}
                        {hasMoreProperties && (
                            <div className="flex justify-center mt-8 sm:mt-10 lg:mt-12">
                                <PrimaryButton onClick={loadMore}>
                                    Carregar mais
                                </PrimaryButton>
                            </div>
                        )}
                    </div>
                </section>

                <GuestFooter />
            </div>
        </>
    );
}


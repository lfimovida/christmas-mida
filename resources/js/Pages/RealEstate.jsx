import { Link, router, usePage } from "@inertiajs/react";
import { useState, useRef, useEffect } from "react";
import { FaUser, FaPhone, FaHeart, FaChevronLeft, FaChevronRight, FaTimes } from "react-icons/fa";
import { FaWhatsapp } from "react-icons/fa";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import SeoHead from "@/Components/SeoHead";
import { HouseIcon, BedIcon, ShowerIcon } from "@/Components/PropertyIcons";
import { areaLabel, priceLabel, roomCountLabel } from "@/lib/propertyDisplay";

export default function RealEstate({ settings, statistics, houses }) {
    // «Fala connosco» goes to the real-estate team's WhatsApp, the same number
    // as this page's footer (config/real_estate_mediator.php).
    const realEstateWhatsapp = usePage().props.realEstateMediator?.whatsapp;
    const [searchTab, setSearchTab] = useState("buy"); // "buy" or "rent"
    const [location, setLocation] = useState("");
    const [propertyType, setPropertyType] = useState("");
    const [priceRange, setPriceRange] = useState("");
    // Load favorites from localStorage
    const [favorites, setFavorites] = useState(() => {
        const saved = localStorage.getItem('realEstateFavorites');
        return saved ? new Set(JSON.parse(saved)) : new Set();
    });
    const [displayCount, setDisplayCount] = useState(6); // Number of properties to display
    const [currentImageIndex, setCurrentImageIndex] = useState({}); // Track current image index for each property
    const [searchActive, setSearchActive] = useState(false); // Track if search is active
    const [searchResults, setSearchResults] = useState([]); // Search results
    const [searchResultsCount, setSearchResultsCount] = useState(4); // Number of search results to display
    const [isSearching, setIsSearching] = useState(false);
    const [sidebarFilters, setSidebarFilters] = useState({
        listingType: "buy", // "buy" = para comprar, "rent" = para arrendar (sincronizado com searchTab)
        location: "",
        propertyType: "",
        minPrice: "",
        maxPrice: "",
        minBedrooms: "",
        maxBedrooms: "",
        minBathrooms: "",
        maxBathrooms: "",
        minArea: "",
        maxArea: "",
        priceDrop: null, // null = all, true = only price drop, false = no price drop
    });
    const resultsSectionRef = useRef(null);

    // Use houses from API
    const properties = houses || [];
    const displayedProperties = properties.slice(0, displayCount);
    const hasMoreProperties = properties.length > displayCount;
    const isSimplifiedMode = settings?.is_simplified_mode ?? true;
    const heroText = settings?.hero_text || 'O Grupo L&F é o teu aliado';

    // Filter properties based on search criteria
    const filterProperties = (allProperties, searchCriteria, filters = {}) => {
        return allProperties.filter(property => {
            // Listing type filter (buy/rent) - use sidebar filter (always set, no "all" option)
            const listingTypeFilter = filters.listingType || searchCriteria.searchTab;
            if (listingTypeFilter && property.listing_type !== listingTypeFilter) {
                return false;
            }

            // Location filter (from search criteria or sidebar filters)
            // If value is empty string, don't filter by location
            const locationFilter = filters.location !== "" ? filters.location : (searchCriteria.location || "");
            if (locationFilter && locationFilter.trim() !== "" && !property.location.toLowerCase().includes(locationFilter.toLowerCase())) {
                return false;
            }

            // Property type filter (from search criteria or sidebar filters)
            // If value is empty string, don't filter by property type
            const propertyTypeFilter = filters.propertyType !== "" ? filters.propertyType : (searchCriteria.propertyType || "");
            if (propertyTypeFilter && propertyTypeFilter.trim() !== "" && property.property_type !== propertyTypeFilter) {
                return false;
            }

            // Price range filter (from sidebar filters, which are synced with search criteria)
            const minPriceFilter = filters.minPrice || "";
            const maxPriceFilter = filters.maxPrice || "";

            if (minPriceFilter || maxPriceFilter) {
                const propertyPrice = typeof property.price === 'number' ? property.price : parseInt(String(property.price).replace(/[^\d]/g, ""));

                if (minPriceFilter && propertyPrice < parseInt(minPriceFilter)) return false;
                if (maxPriceFilter && propertyPrice > parseInt(maxPriceFilter)) return false;
            }

            // Sidebar filters
            if (filters.minBedrooms && property.bedrooms < parseInt(filters.minBedrooms)) return false;
            if (filters.maxBedrooms && property.bedrooms > parseInt(filters.maxBedrooms)) return false;
            if (filters.minBathrooms && property.bathrooms < parseInt(filters.minBathrooms)) return false;
            if (filters.maxBathrooms && property.bathrooms > parseInt(filters.maxBathrooms)) return false;
            if (filters.minArea) {
                const propertyArea = typeof property.area === 'number' ? property.area : parseInt(String(property.area).replace(/[^\d]/g, ""));
                if (propertyArea < parseInt(filters.minArea)) return false;
            }
            if (filters.maxArea) {
                const propertyArea = typeof property.area === 'number' ? property.area : parseInt(String(property.area).replace(/[^\d]/g, ""));
                if (propertyArea > parseInt(filters.maxArea)) return false;
            }
            if (filters.priceDrop !== null && property.is_highlighted !== filters.priceDrop) return false;

            return true;
        });
    };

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
        if (!property.images || property.images.length === 0) {
            return property.image || '/img/house/house-2.png'; // Fallback image
        }
        const index = currentImageIndex[property.id] || 0;
        return property.images[index] || property.images[0];
    };

    const toggleFavorite = (propertyId) => {
        setFavorites((prev) => {
            const newFavorites = new Set(prev);
            if (newFavorites.has(propertyId)) {
                newFavorites.delete(propertyId);
            } else {
                newFavorites.add(propertyId);
            }
            // Save to localStorage
            localStorage.setItem('realEstateFavorites', JSON.stringify(Array.from(newFavorites)));
            return newFavorites;
        });
    };

    // Parse price range string to min and max values
    const parsePriceRange = (priceRangeStr) => {
        if (!priceRangeStr || priceRangeStr.trim() === "") return { min: "", max: "" };

        // Handle "500.000€+" case
        if (priceRangeStr.includes("+")) {
            const minValue = priceRangeStr.replace(/[^\d]/g, "");
            return { min: minValue, max: "" };
        }

        // Remove all non-digit and non-dash characters, then split by dash
        const cleaned = priceRangeStr.replace(/[^\d-]/g, "");
        const parts = cleaned.split("-").map(p => p.trim()).filter(p => p);

        if (parts.length === 2) {
            return { min: parts[0], max: parts[1] };
        } else if (parts.length === 1) {
            // If only one value, assume it's the minimum
            return { min: parts[0], max: "" };
        }
        return { min: "", max: "" };
    };

    const handleSearch = async (e) => {
        e.preventDefault();

        if (isSimplifiedMode) {
            return; // Don't allow search in simplified mode
        }

        setIsSearching(true);

        // Parse price range and update sidebar filters
        const { min, max } = parsePriceRange(priceRange);
        const updatedFilters = {
            ...sidebarFilters,
            listingType: searchTab,
            location: location || "",
            propertyType: propertyType || "",
            minPrice: min,
            maxPrice: max,
        };

        setSidebarFilters(updatedFilters);

        // Call API for search
        try {
            const response = await fetch(route('real-estate.search') + '?' + new URLSearchParams({
                listing_type: searchTab,
                city: location || '',
                property_type: propertyType || '',
                min_price: min || '',
                max_price: max || '',
                min_bedrooms: sidebarFilters.minBedrooms || '',
                max_bedrooms: sidebarFilters.maxBedrooms || '',
                min_bathrooms: sidebarFilters.minBathrooms || '',
                max_bathrooms: sidebarFilters.maxBathrooms || '',
                min_area: sidebarFilters.minArea || '',
                max_area: sidebarFilters.maxArea || '',
                price_drop: sidebarFilters.priceDrop !== null ? sidebarFilters.priceDrop : '',
            }));

            const data = await response.json();
            setSearchResults(data.data || []);
            setSearchActive(true);
            setSearchResultsCount(4);

            // Scroll to results section
            setTimeout(() => {
                resultsSectionRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }, 100);
        } catch (error) {
            console.error('Search error:', error?.message);
            // Fallback to client-side filtering
            const searchCriteria = {
                searchTab,
                location,
                propertyType,
                priceRange,
            };
            const filtered = filterProperties(properties, searchCriteria, updatedFilters);
            setSearchResults(filtered);
            setSearchActive(true);
            setSearchResultsCount(4);
        } finally {
            setIsSearching(false);
        }
    };

    // Format number with thousand separators for display
    const formatNumber = (value) => {
        if (!value) return '';
        // Remove all non-digits
        const numbers = value.replace(/\D/g, '');
        if (!numbers) return '';
        // Add thousand separators
        return numbers.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    };

    // Parse formatted number back to plain number
    const parseNumber = (formattedValue) => {
        return formattedValue.replace(/\D/g, '');
    };

    const handleSidebarFilterChange = (filterName, value) => {
        setSidebarFilters(prev => ({
            ...prev,
            [filterName]: value,
        }));

        // Se o listingType mudar na sidebar, também atualizar o searchTab
        if (filterName === 'listingType') {
            setSearchTab(value);
        }
    };

    const handlePriceInputChange = (filterName, value) => {
        // Store the raw number (without formatting) for filtering
        const rawValue = parseNumber(value);
        handleSidebarFilterChange(filterName, rawValue);
    };

    // Get formatted display value for price inputs
    const getFormattedPrice = (rawValue) => {
        if (!rawValue) return '';
        return formatNumber(rawValue);
    };

    // Sincronizar listingType com searchTab quando searchTab mudar
    useEffect(() => {
        setSidebarFilters(prev => ({
            ...prev,
            listingType: searchTab,
        }));
    }, [searchTab]);

    // Re-filter results when sidebar filters change and search is active (only in complete mode)
    // Note: Form fields (location, propertyType, priceRange) are NOT in dependencies
    // Results only update when "Pesquisar" is clicked, not when form fields change
    useEffect(() => {
        if (!isSimplifiedMode && searchActive) {
            // Re-run search with updated filters
            const { min, max } = parsePriceRange(priceRange);
            const searchParams = new URLSearchParams({
                listing_type: searchTab,
                city: location || '',
                property_type: propertyType || '',
                min_price: sidebarFilters.minPrice || min || '',
                max_price: sidebarFilters.maxPrice || max || '',
                min_bedrooms: sidebarFilters.minBedrooms || '',
                max_bedrooms: sidebarFilters.maxBedrooms || '',
                min_bathrooms: sidebarFilters.minBathrooms || '',
                max_bathrooms: sidebarFilters.maxBathrooms || '',
                min_area: sidebarFilters.minArea || '',
                max_area: sidebarFilters.maxArea || '',
                price_drop: sidebarFilters.priceDrop !== null ? sidebarFilters.priceDrop : '',
            });

            fetch(route('real-estate.search') + '?' + searchParams)
                .then(res => res.json())
                .then(data => {
                    setSearchResults(data.data || []);
                    setSearchResultsCount(4);
                })
                .catch(() => {
                    // Fallback to client-side filtering
                    const searchCriteria = {
                        searchTab,
                        location,
                        propertyType,
                        priceRange,
                    };
                    const filtered = filterProperties(properties, searchCriteria, sidebarFilters);
                    setSearchResults(filtered);
                    setSearchResultsCount(4);
                });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sidebarFilters, searchActive, isSimplifiedMode]);

    const clearFilters = () => {
        const clearedFilters = {
            listingType: searchTab, // Manter o listingType atual (não limpar)
            location: "",
            propertyType: "",
            minPrice: "",
            maxPrice: "",
            minBedrooms: "",
            maxBedrooms: "",
            minBathrooms: "",
            maxBathrooms: "",
            minArea: "",
            maxArea: "",
            priceDrop: null,
        };
        setSidebarFilters(clearedFilters);
        setLocation("");
        setPropertyType("");
        setPriceRange("");

        if (!isSimplifiedMode && searchActive) {
            // Re-run search with cleared filters
            const searchParams = new URLSearchParams({
                listing_type: searchTab,
                city: '',
                property_type: '',
                min_price: '',
                max_price: '',
                min_bedrooms: '',
                max_bedrooms: '',
                min_bathrooms: '',
                max_bathrooms: '',
                min_area: '',
                max_area: '',
                price_drop: '',
            });

            fetch(route('real-estate.search') + '?' + searchParams)
                .then(res => res.json())
                .then(data => {
                    setSearchResults(data.data || []);
                    setSearchResultsCount(4);
                })
                .catch(() => {
                    // Fallback to client-side filtering
                    const searchCriteria = {
                        searchTab,
                        location: "",
                        propertyType: "",
                        priceRange: "",
                    };
                    const filtered = filterProperties(properties, searchCriteria, clearedFilters);
                    setSearchResults(filtered);
                    setSearchResultsCount(4);
                });
        }
    };

    const displayedSearchResults = searchResults.slice(0, searchResultsCount);
    const hasMoreSearchResults = searchResults.length > searchResultsCount;

    const loadMoreSearchResults = () => {
        setSearchResultsCount((prev) => prev + 4);
    };

    const closeSearchResults = () => {
        setSearchActive(false);
        setSearchResults([]);
        setSearchResultsCount(4);
    };

    return (
        <>
            <SeoHead
                title="Imobiliário"
                description="Explore propriedades para compra e arrendamento através da LF Seguros. Encontre a casa dos seus sonhos com a ajuda dos nossos consultores imobiliários especializados."
                canonical="/imobiliario"
                ogImage="/img/logo.png"
            />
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
                        {/* Ícone de usuário e favoritos no lado direito */}
                        <div className="flex-shrink-0 flex items-center gap-4">
                            {favorites.size > 0 && (
                                <Link href={route("favorites")}>
                                    <FaHeart className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-accent-ink fill-accent hover:text-primary transition-colors" />
                                </Link>
                            )}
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
                            dos teus <span className="text-accent-ink">sonhos</span> hoje!
                        </h1>
                        <p className="text-white text-base sm:text-lg lg:text-xl text-center lg:text-left mb-8 sm:mb-10 lg:mb-12">
                            {heroText}
                        </p>

                        {/* Only show search form if not in simplified mode */}
                        {!isSimplifiedMode && (
                            <>
                                {/* Tabs - Desktop only */}
                                <div className="hidden lg:flex gap-2 mb-0 w-full max-w-6xl items-end">
                                    <button
                                        onClick={() => setSearchTab("buy")}
                                        className={`flex-1 max-w-[280px] px-4 rounded-t-lg font-medium text-sm sm:text-base transition-all h-[48px] sm:h-[56px] flex items-center justify-center ${
                                            searchTab === "buy"
                                                ? "bg-secondary text-neutral-900 border-b-4 border-accent"
                                                : "bg-white text-neutral-900 hover:bg-secondary"
                                        }`}
                                    >
                                        Para comprar
                                    </button>
                                    <button
                                        onClick={() => setSearchTab("rent")}
                                        className={`flex-1 max-w-[280px] px-4 rounded-t-lg font-medium text-sm sm:text-base transition-all h-[48px] sm:h-[56px] flex items-center justify-center ${
                                            searchTab === "rent"
                                                ? "bg-secondary text-neutral-900 border-b-4 border-accent"
                                                : "bg-white text-neutral-900 hover:bg-secondary"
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
                                                        ? "bg-secondary text-neutral-900 border-b-4 border-accent"
                                                        : "bg-white text-neutral-900 hover:bg-secondary"
                                                }`}
                                            >
                                                Para comprar
                                            </button>
                                            <button
                                                onClick={() => setSearchTab("rent")}
                                                className={`flex-1 px-4 py-2.5 rounded-lg font-medium text-sm transition-all ${
                                                    searchTab === "rent"
                                                        ? "bg-secondary text-neutral-900 border-b-4 border-accent"
                                                        : "bg-white text-neutral-900 hover:bg-secondary"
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
                                                className="w-full px-4 py-2.5 sm:py-3 border border-secondary rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm sm:text-base appearance-none bg-white"
                                                style={{
                                                    backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                    backgroundPosition: "right 0.5rem center",
                                                    backgroundRepeat: "no-repeat",
                                                    backgroundSize: "1.5em 1.5em",
                                                    paddingRight: "2.5rem"
                                                }}
                                            >
                                                <option value="">Todas</option>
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
                                                className="w-full px-4 py-2.5 sm:py-3 border border-secondary rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm sm:text-base appearance-none bg-white"
                                                style={{
                                                    backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                    backgroundPosition: "right 0.5rem center",
                                                    backgroundRepeat: "no-repeat",
                                                    backgroundSize: "1.5em 1.5em",
                                                    paddingRight: "2.5rem"
                                                }}
                                            >
                                                <option value="">Todas</option>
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
                                                    className="w-full lg:flex-1 px-4 py-2.5 sm:py-3 border border-secondary rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm sm:text-base appearance-none bg-white lg:min-w-[180px]"
                                                    style={{
                                                        backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                        backgroundPosition: "right 0.5rem center",
                                                        backgroundRepeat: "no-repeat",
                                                        backgroundSize: "1.5em 1.5em",
                                                        paddingRight: "2.5rem"
                                                    }}
                                                >
                                                    <option value="">Qualquer preço</option>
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
                                    <a
                                        href={`https://wa.me/${realEstateWhatsapp}?text=Olá, gostaria de obter mais informações sobre as propriedades disponíveis.`}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="bg-white rounded-2xl shadow-lg p-4 sm:p-6 flex items-center gap-4 sm:gap-6 w-full lg:w-auto lg:min-w-[280px] flex-shrink-0 hover:shadow-xl transition-shadow cursor-pointer"
                                    >
                                        <div className="bg-accent rounded-full p-3 sm:p-4 flex-shrink-0">
                                            <FaWhatsapp className="w-5 h-5 sm:w-6 sm:h-6 text-accent-foreground" />
                                        </div>
                                        <div className="flex flex-col">
                                            <p className="text-neutral-600 text-sm sm:text-base mb-1">
                                                Muita burocracia?
                                            </p>
                                            <p className="text-neutral-900 font-bold text-base sm:text-lg">
                                                Fala connosco
                                            </p>
                                        </div>
                                    </a>
                                </div>
                            </>
                        )}

                        {/* Simplified mode: Show only CTA card */}
                        {isSimplifiedMode && (
                            <div className="flex flex-col lg:flex-row items-stretch gap-4 sm:gap-6 w-full max-w-6xl">
                                <a
                                    href={`https://wa.me/${realEstateWhatsapp}?text=Olá, gostaria de obter mais informações sobre as propriedades disponíveis.`}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="bg-white rounded-2xl shadow-lg p-4 sm:p-6 flex items-center gap-4 sm:gap-6 w-full lg:w-auto lg:min-w-[280px] flex-shrink-0 hover:shadow-xl transition-shadow cursor-pointer"
                                >
                                    <div className="bg-accent rounded-full p-3 sm:p-4 flex-shrink-0">
                                        <FaWhatsapp className="w-5 h-5 sm:w-6 sm:h-6 text-accent-foreground" />
                                    </div>
                                    <div className="flex flex-col">
                                        <p className="text-neutral-600 text-sm sm:text-base mb-1">
                                            Muita burocracia?
                                        </p>
                                        <p className="text-neutral-900 font-bold text-base sm:text-lg">
                                            Fala connosco
                                        </p>
                                    </div>
                                </a>
                            </div>
                        )}
                    </div>
                </section>

                {/* Statistics Section */}
                {statistics && statistics.length > 0 && (
                    <section className="py-8 sm:py-12 lg:py-16 px-4 sm:px-6 lg:px-8 xl:px-12">
                        <div className="max-w-6xl mx-auto grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-6">
                            {statistics.map((stat, index) => (
                                <div
                                    key={stat.id || index}
                                    className={`relative rounded-2xl overflow-hidden h-48 sm:h-56 lg:h-64 flex items-center justify-center ${
                                        !stat.image_path ? 'bg-secondary' : ''
                                    }`}
                                    style={stat.image_path ? {
                                        backgroundImage: `url(${stat.image_path})`,
                                        backgroundSize: "cover",
                                        backgroundPosition: "center",
                                        filter: index === 1 ? "grayscale(100%)" : "none",
                                    } : {}}
                                >
                                    {stat.image_path && (
                                        <div className={`absolute inset-0 ${
                                            index === 0 ? 'bg-accent' : 'bg-primary'
                                        } opacity-80`}></div>
                                    )}
                                    <div className={`relative z-10 text-center px-4 ${
                                        !stat.image_path ? 'text-neutral-900' : 'text-white'
                                    }`}>
                                        <h3 className={`text-2xl sm:text-3xl lg:text-4xl font-bold ${
                                            !stat.image_path ? 'text-neutral-900' : 'text-white'
                                        }`}>
                                            {stat.text}
                                        </h3>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                )}

                {/* Search Results Section - Only show in complete mode */}
                {!isSimplifiedMode && searchActive && (
                    <section ref={resultsSectionRef} className="py-8 sm:py-12 lg:py-16 px-4 sm:px-6 lg:px-8 xl:px-12 bg-white">
                        <div className="max-w-7xl mx-auto">
                            <div className="mb-6 sm:mb-8">
                                <div className="flex items-start justify-between gap-4">
                                    <div className="flex-1">
                                        <div className="flex items-center gap-3 mb-2">
                                            <h2 className="text-2xl sm:text-3xl lg:text-4xl font-bold text-neutral-900">
                                                Resultados da Pesquisa
                                            </h2>
                                            <span className={`px-3 py-1 rounded-full text-xs sm:text-sm font-medium ${
                                                searchTab === "buy"
                                                    ? "bg-accent/10 text-accent-ink border border-accent/20"
                                                    : "bg-secondary text-neutral-700 border border-neutral-200"
                                            }`}>
                                                {searchTab === "buy" ? "Para comprar" : "Para arrendar"}
                                            </span>
                                        </div>
                                        <p className="text-neutral-600 text-sm sm:text-base">
                                            {searchResults.length} {searchResults.length === 1 ? 'propriedade encontrada' : 'propriedades encontradas'}
                                        </p>
                                    </div>
                                    <button
                                        onClick={closeSearchResults}
                                        className="flex-shrink-0 p-2 hover:bg-secondary rounded-full transition-colors group"
                                        aria-label="Fechar resultados da pesquisa"
                                        title="Fechar resultados e voltar às novidades"
                                    >
                                        <FaTimes className="w-5 h-5 text-neutral-600 group-hover:text-neutral-900 transition-colors" />
                                    </button>
                                </div>
                            </div>

                            <div className="flex flex-col lg:flex-row gap-6 lg:gap-8">
                                {/* Left Sidebar - Filters */}
                                <aside className="w-full lg:w-64 xl:w-80 flex-shrink-0">
                                    <div className="bg-white rounded-2xl border border-neutral-200 p-4 sm:p-6 sticky top-4">
                                        <div className="flex items-center justify-between mb-4">
                                            <h3 className="text-lg font-bold text-neutral-900">Filtros</h3>
                                            <button
                                                onClick={clearFilters}
                                                className="text-sm text-primary hover:text-primary-hover transition-colors"
                                            >
                                                Limpar
                                            </button>
                                        </div>

                                        <div className="space-y-4">
                                            {/* Listing Type */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Tipo de Anúncio
                                                </label>
                                                <select
                                                    value={sidebarFilters.listingType || searchTab}
                                                    onChange={(e) => handleSidebarFilterChange('listingType', e.target.value)}
                                                    className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm appearance-none bg-white"
                                                    style={{
                                                        backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                        backgroundPosition: "right 0.5rem center",
                                                        backgroundRepeat: "no-repeat",
                                                        backgroundSize: "1.5em 1.5em",
                                                        paddingRight: "2.5rem"
                                                    }}
                                                >
                                                    <option value="buy">Para comprar</option>
                                                    <option value="rent">Para arrendar</option>
                                                </select>
                                            </div>

                                            {/* Location */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Localidade
                                                </label>
                                                <select
                                                    value={sidebarFilters.location}
                                                    onChange={(e) => handleSidebarFilterChange('location', e.target.value)}
                                                    className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm appearance-none bg-white"
                                                    style={{
                                                        backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                        backgroundPosition: "right 0.5rem center",
                                                        backgroundRepeat: "no-repeat",
                                                        backgroundSize: "1.5em 1.5em",
                                                        paddingRight: "2.5rem"
                                                    }}
                                                >
                                                    <option value="">Todas</option>
                                                    <option>Vila Real</option>
                                                    <option>Porto</option>
                                                    <option>Lisboa</option>
                                                    <option>Braga</option>
                                                </select>
                                            </div>

                                            {/* Property Type */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Tipologia do Imóvel
                                                </label>
                                                <select
                                                    value={sidebarFilters.propertyType}
                                                    onChange={(e) => handleSidebarFilterChange('propertyType', e.target.value)}
                                                    className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm appearance-none bg-white"
                                                    style={{
                                                        backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\")",
                                                        backgroundPosition: "right 0.5rem center",
                                                        backgroundRepeat: "no-repeat",
                                                        backgroundSize: "1.5em 1.5em",
                                                        paddingRight: "2.5rem"
                                                    }}
                                                >
                                                    <option value="">Todas</option>
                                                    <option>Duplex T5</option>
                                                    <option>Moradia T3</option>
                                                    <option>Moradia T4</option>
                                                    <option>Apartamento T2</option>
                                                    <option>Apartamento T3</option>
                                                </select>
                                            </div>

                                            {/* Price Range */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Preço
                                                </label>
                                                <div className="flex gap-2">
                                                    <div className="flex-1">
                                                        <div className="relative">
                                                            <input
                                                                type="text"
                                                                inputMode="numeric"
                                                                placeholder="Ex: 150.000"
                                                                value={getFormattedPrice(sidebarFilters.minPrice)}
                                                                onChange={(e) => handlePriceInputChange('minPrice', e.target.value)}
                                                                className="w-full px-3 py-2 pr-8 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                            />
                                                            <span className="absolute right-3 top-1/2 -translate-y-1/2 text-neutral-600 text-sm">€</span>
                                                        </div>
                                                    </div>
                                                    <div className="flex-1">
                                                        <div className="relative">
                                                            <input
                                                                type="text"
                                                                inputMode="numeric"
                                                                placeholder="Ex: 500.000"
                                                                value={getFormattedPrice(sidebarFilters.maxPrice)}
                                                                onChange={(e) => handlePriceInputChange('maxPrice', e.target.value)}
                                                                className="w-full px-3 py-2 pr-8 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                            />
                                                            <span className="absolute right-3 top-1/2 -translate-y-1/2 text-neutral-600 text-sm">€</span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <p className="text-xs text-primary-light0 mt-1">
                                                    Introduza apenas números (ex: 150000 ou 150.000)
                                                </p>
                                            </div>

                                            {/* Bedrooms */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Quartos
                                                </label>
                                                <div className="flex gap-2">
                                                    <input
                                                        type="number"
                                                        placeholder="Min"
                                                        value={sidebarFilters.minBedrooms}
                                                        onChange={(e) => handleSidebarFilterChange('minBedrooms', e.target.value)}
                                                        className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                    />
                                                    <input
                                                        type="number"
                                                        placeholder="Max"
                                                        value={sidebarFilters.maxBedrooms}
                                                        onChange={(e) => handleSidebarFilterChange('maxBedrooms', e.target.value)}
                                                        className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                    />
                                                </div>
                                            </div>

                                            {/* Bathrooms */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Casas de Banho
                                                </label>
                                                <div className="flex gap-2">
                                                    <input
                                                        type="number"
                                                        placeholder="Min"
                                                        value={sidebarFilters.minBathrooms}
                                                        onChange={(e) => handleSidebarFilterChange('minBathrooms', e.target.value)}
                                                        className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                    />
                                                    <input
                                                        type="number"
                                                        placeholder="Max"
                                                        value={sidebarFilters.maxBathrooms}
                                                        onChange={(e) => handleSidebarFilterChange('maxBathrooms', e.target.value)}
                                                        className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                    />
                                                </div>
                                            </div>

                                            {/* Area */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Área (m²)
                                                </label>
                                                <div className="flex gap-2">
                                                    <input
                                                        type="number"
                                                        placeholder="Min"
                                                        value={sidebarFilters.minArea}
                                                        onChange={(e) => handleSidebarFilterChange('minArea', e.target.value)}
                                                        className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                    />
                                                    <input
                                                        type="number"
                                                        placeholder="Max"
                                                        value={sidebarFilters.maxArea}
                                                        onChange={(e) => handleSidebarFilterChange('maxArea', e.target.value)}
                                                        className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                    />
                                                </div>
                                            </div>

                                            {/* Price Drop Filter */}
                                            <div>
                                                <label className="text-sm font-medium text-neutral-700 mb-2 block">
                                                    Descida de Preço
                                                </label>
                                                <select
                                                    value={sidebarFilters.priceDrop === null ? "all" : sidebarFilters.priceDrop ? "yes" : "no"}
                                                    onChange={(e) => {
                                                        const value = e.target.value === "all" ? null : e.target.value === "yes";
                                                        handleSidebarFilterChange('priceDrop', value);
                                                    }}
                                                    className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary text-sm"
                                                >
                                                    <option value="all">Todos</option>
                                                    <option value="yes">Apenas com descida</option>
                                                    <option value="no">Sem descida</option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                </aside>

                                {/* Search Results Grid */}
                                <div className={`flex-1 ${displayedSearchResults.length === 0 ? 'flex items-center justify-center min-h-[400px]' : ''}`}>
                                    {displayedSearchResults.length > 0 ? (
                                        <>
                                            <div className="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-2 gap-6 sm:gap-8">
                                                {displayedSearchResults.map((property) => (
                                                    <div
                                                        key={property.id}
                                                        onClick={() => router.visit(route('property-details', property.id))}
                                                        className="bg-white rounded-2xl overflow-hidden shadow-below flex flex-col cursor-pointer"
                                                    >
                                                        {/* Wrapper for Image and Details with relative positioning */}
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
                                                                    <FaHeart className={`w-4 h-4 sm:w-5 sm:h-5 transition-colors ${
                                                                        favorites.has(property.id) ? "text-accent-ink fill-accent" : "text-neutral-600"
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
                                                                            className="absolute left-3 top-1/2 -translate-y-1/2 bg-white hover:bg-primary-light rounded-full p-2 shadow-lg transition-all border border-neutral-200 flex items-center justify-center z-10"
                                                                        >
                                                                            <FaChevronLeft className="w-4 h-4 sm:w-5 sm:h-5 text-neutral-900" />
                                                                        </button>
                                                                        {/* Right Arrow */}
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
                                                                <div className="lg:hidden flex-shrink-0">
                                                                    <img
                                                                        src={property.agent_photo || property.agent}
                                                                        alt="Agent"
                                                                        className="w-16 h-16 rounded-full border-2 border-white shadow-lg object-contain"
                                                                    />
                                                                </div>
                                                            </div>

                                                            {/* Agent Photo - Desktop only (>=lg) */}
                                                            <div className="hidden lg:block absolute bottom-0 right-4 z-20">
                                                                <img
                                                                    src={property.agent_photo || property.agent}
                                                                    alt="Agent"
                                                                    className="w-32 h-auto object-cover drop-shadow-2xl"
                                                                />
                                                            </div>
                                                        </div>

                                                        {/* Colored Section - Type, Badge and Icons */}
                                                        <div className={`p-4 sm:p-6 flex-1 flex flex-col ${
                                                            property.is_highlighted ? "justify-between" : "justify-start gap-4"
                                                        } ${property.is_highlighted ? "bg-accent text-accent-foreground" : "bg-primary text-white"}`}>
                                                            {/* Top section: Type and Icons (when badge exists) */}
                                                            <div className="flex items-center justify-between">
                                                                <p className="text-inherit font-bold text-base sm:text-lg">
                                                                    {property.property_type || property.type}
                                                                </p>

                                                                {/* Property Features Icons - Top right when badge exists */}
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
                                                                                <ShowerIcon className="w-4 h-4 sm:w-5 sm:h-5 text-white" />
                                                                                <span>{roomCountLabel(property.bathrooms)}</span>
                                                                            </div>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </div>

                                                            {/* Bottom section: Icons (when no badge) or Badge (when badge exists) */}
                                                            {property.is_highlighted ? (
                                                                /* Badge at the bottom when present */
                                                                <div className="mt-3">
                                                                    <span className="text-xs sm:text-sm font-bold px-2 sm:px-3 py-1 rounded bg-white text-neutral-900">
                                                                        {property.highlight_message || "Destaque"}
                                                                    </span>
                                                                </div>
                                                            ) : (
                                                                /* Icons at the bottom when no badge */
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

                                            {/* Load More Button for Search Results */}
                                            {hasMoreSearchResults && (
                                                <div className="flex justify-center mt-8 sm:mt-10 lg:mt-12">
                                                    <PrimaryButton onClick={loadMoreSearchResults}>
                                                        Carregar mais
                                                    </PrimaryButton>
                                                </div>
                                            )}
                                        </>
                                    ) : (
                                        <div className="text-center">
                                            <p className="text-neutral-600 text-lg">Nenhuma propriedade encontrada com os critérios selecionados.</p>
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    </section>
                )}

                {/* Novidades Section */}
                <section className={`py-8 sm:py-12 lg:py-16 px-4 sm:px-6 lg:px-8 xl:px-12 ${searchActive ? 'bg-primary-light' : 'bg-primary-light'}`}>
                    <div className="max-w-7xl mx-auto">
                        <h2 className="text-3xl sm:text-4xl lg:text-5xl font-bold text-neutral-900 mb-8 sm:mb-10 lg:mb-12">
                            Novidades
                        </h2>

                        {/* Empty State */}
                        {displayedProperties.length === 0 ? (
                            <div className="bg-white rounded-2xl shadow-sm p-8 sm:p-12 text-center">
                                <div className="max-w-md mx-auto">
                                    <div className="mb-6">
                                        <svg className="w-16 h-16 sm:w-20 sm:h-20 mx-auto text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                    </div>
                                    <h3 className="text-xl sm:text-2xl font-bold text-neutral-900 mb-3">
                                        Em breve teremos novidades
                                    </h3>
                                    <p className="text-neutral-600 text-sm sm:text-base">
                                        Estamos a trabalhar para trazer as melhores propriedades. Volte em breve para descobrir as nossas novidades!
                                    </p>
                                </div>
                            </div>
                        ) : (
                            <>
                                {/* Properties Grid */}
                                <div className="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-3 gap-6 sm:gap-8">
                                    {displayedProperties.map((property) => (
                                <div
                                    key={property.id}
                                    onClick={() => router.visit(route('property-details', property.id))}
                                    className="bg-white rounded-2xl overflow-hidden shadow-below flex flex-col cursor-pointer"
                                >
                                    {/* Wrapper for Image and Details with relative positioning */}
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
                                                <FaHeart className={`w-4 h-4 sm:w-5 sm:h-5 transition-colors ${
                                                    favorites.has(property.id) ? "text-accent-ink fill-accent" : "text-neutral-600"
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
                                                        className="absolute left-3 top-1/2 -translate-y-1/2 bg-white hover:bg-primary-light rounded-full p-2 shadow-lg transition-all border border-neutral-200 flex items-center justify-center z-10"
                                                    >
                                                        <FaChevronLeft className="w-4 h-4 sm:w-5 sm:h-5 text-neutral-900" />
                                                    </button>
                                                    {/* Right Arrow */}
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
                                            <div className="lg:hidden flex-shrink-0">
                                                <img
                                                    src={property.agent_photo || property.agent}
                                                    alt="Agent"
                                                    className="w-16 h-16 rounded-full border-2 border-white shadow-lg object-contain"
                                                />
                                            </div>
                                        </div>

                                        {/* Agent Photo - Desktop only (>=lg) */}
                                        <div className="hidden lg:block absolute bottom-0 right-4 z-20">
                                            <img
                                                src={property.agent_photo || property.agent}
                                                alt="Agent"
                                                className="w-32 h-auto object-cover drop-shadow-2xl"
                                            />
                                        </div>
                                    </div>

                                    {/* Colored Section - Type, Badge and Icons */}
                                    <div className={`p-4 sm:p-6 flex-1 flex flex-col ${
                                        property.is_highlighted ? "justify-between" : "justify-start gap-4"
                                    } ${property.is_highlighted ? "bg-accent text-accent-foreground" : "bg-primary text-white"}`}>
                                        {/* Top section: Type and Icons (when badge exists) */}
                                        <div className="flex items-center justify-between">
                                            <p className="text-inherit font-bold text-base sm:text-lg">
                                                {property.property_type || property.type}
                                            </p>

                                            {/* Property Features Icons - Top right when badge exists */}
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
                                                        <ShowerIcon className="w-4 h-4 sm:w-5 sm:h-5 text-white" />
                                                        <span>{roomCountLabel(property.bathrooms)}</span>
                                                    </div>
                                                )}
                                            </div>
                                            )}
                                        </div>

                                        {/* Bottom section: Icons (when no badge) or Badge (when badge exists) */}
                                        {property.is_highlighted ? (
                                            /* Badge at the bottom when present */
                                            <div className="mt-3">
                                                <span className="text-xs sm:text-sm font-bold px-2 sm:px-3 py-1 rounded bg-white text-neutral-900">
                                                    {property.highlight_message || "Destaque"}
                                                </span>
                                            </div>
                                        ) : (
                                            /* Icons at the bottom when no badge */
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

                                {/* Load More Button */}
                                {hasMoreProperties && (
                                    <div className="flex justify-center mt-8 sm:mt-10 lg:mt-12">
                                        <PrimaryButton onClick={loadMore}>
                                            Carregar mais
                                        </PrimaryButton>
                                    </div>
                                )}
                            </>
                        )}
                    </div>
                </section>

                <GuestFooter variant="real-estate" />
            </div>
        </>
    );
}


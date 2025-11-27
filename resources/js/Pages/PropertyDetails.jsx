import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { FaUser, FaChevronLeft, FaChevronRight } from "react-icons/fa";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import PropertyMap from "@/Components/PropertyMap";
import ImageLightbox from "@/Components/ImageLightbox";
import { HouseIcon, BedIcon, ShowerIcon } from "@/Components/PropertyIcons";
import { realEstateProperties } from "@/data/realEstateProperties";

export default function PropertyDetails({ propertyId }) {
    // Find property by ID - in real scenario this would come from API
    const property = realEstateProperties.find(p => p.id === parseInt(propertyId)) || realEstateProperties[0];

    const [currentImageIndex, setCurrentImageIndex] = useState(0);
    const [selectedThumbnailIndex, setSelectedThumbnailIndex] = useState(0);
    const [isLightboxOpen, setIsLightboxOpen] = useState(false);
    const [lightboxIndex, setLightboxIndex] = useState(0);

    const navigateImage = (direction) => {
        if (!property.images || property.images.length === 0) return;

        if (direction === 'prev') {
            const newIndex = currentImageIndex === 0 ? property.images.length - 1 : currentImageIndex - 1;
            setCurrentImageIndex(newIndex);
            setSelectedThumbnailIndex(newIndex);
        } else {
            const newIndex = currentImageIndex === property.images.length - 1 ? 0 : currentImageIndex + 1;
            setCurrentImageIndex(newIndex);
            setSelectedThumbnailIndex(newIndex);
        }
    };

    const selectThumbnail = (index) => {
        setCurrentImageIndex(index);
        setSelectedThumbnailIndex(index);
    };

    const openLightbox = (index) => {
        setLightboxIndex(index);
        setIsLightboxOpen(true);
    };

    const closeLightbox = () => {
        setIsLightboxOpen(false);
    };

    const navigateLightbox = (directionOrIndex) => {
        if (!property.images || property.images.length === 0) return;

        if (typeof directionOrIndex === 'number') {
            setLightboxIndex(directionOrIndex);
        } else if (directionOrIndex === 'prev') {
            const newIndex = lightboxIndex === 0 ? property.images.length - 1 : lightboxIndex - 1;
            setLightboxIndex(newIndex);
        } else if (directionOrIndex === 'next') {
            const newIndex = lightboxIndex === property.images.length - 1 ? 0 : lightboxIndex + 1;
            setLightboxIndex(newIndex);
        }
    };

    const currentImage = property.images && property.images.length > 0
        ? property.images[currentImageIndex]
        : "img/house/house-2.png";

    // Agent data from property object
    const agent = {
        name: property.agentName || "Manuel Tão",
        photo: property.agent || "img/house/PAULO REIS.png",
        rating: property.agentRating || 5.6,
        maxRating: property.agentMaxRating || 6,
    };

    // Property details from property object
    const propertyDetails = {
        grossArea: property.area || "108 m²",
        lotSize: property.lotSize || "220 m²",
        bedrooms: property.bedrooms || 3,
        bathrooms: property.bathrooms || 2,
        yearBuilt: property.yearBuilt || 2012,
        energyRating: property.energyRating || "B",
        description: property.description || `Esta moradia T3 com ${property.area || "108 m²"} de área privada oferece uma distribuição prática e harmoniosa, ideal para quem procura conforto, funcionalidade e bom gosto.`,
        locationDescription: property.locationDescription || `Situada em ${property.location}, esta propriedade oferece um estilo de vida tranquilo e familiar, rodeado pela natureza e com vistas desimpedidas.`,
    };

    return (
        <>
            <Head title={`${property.type} - ${property.location}`} />
            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <header className="z-20 flex justify-between items-center px-4 sm:px-6 lg:px-8 xl:px-[50px] pt-6 sm:pt-8 lg:pt-10 pb-4">
                    <Link href={route("real-estate")}>
                        <ApplicationLogo
                            src="img/logo-black.svg"
                            className="w-auto h-12 sm:h-16 lg:h-20"
                        />
                    </Link>
                    <Link href={route("login")}>
                        <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-neutral-900 hover:text-primary transition-colors" />
                    </Link>
                </header>

                {/* Main Content */}
                <main className="flex-1 px-4 sm:px-6 lg:px-8 xl:px-12 pb-8 lg:pb-12">
                    <div className="max-w-7xl mx-auto">
                        {/* Top Section: Image and Details */}
                        <div className="grid grid-cols-1 lg:grid-cols-[1.2fr_0.8fr] gap-4 sm:gap-6 lg:gap-8 mb-8 sm:mb-12 lg:mb-16 lg:min-h-[calc(100dvh-136px)]">
                            {/* Left: Property Images */}
                            <div className="space-y-3 sm:space-y-4 order-1 lg:order-1">
                                {/* Main Image */}
                                <div
                                    className="relative rounded-2xl overflow-hidden w-full h-[300px] sm:h-[400px] md:h-[500px] lg:h-[700px] bg-neutral-100 cursor-pointer group"
                                    onClick={() => openLightbox(currentImageIndex)}
                                >
                                    <img
                                        src={currentImage}
                                        alt={property.type}
                                        className="w-full h-full object-cover transition-transform group-hover:scale-105 pointer-events-none"
                                    />
                                    {/* Price Drop Banner */}
                                    {property.priceDrop && (
                                        <div className="absolute bottom-0 left-0 bg-primary px-6 py-3 shadow-lg z-10 pointer-events-none">
                                            <span className="text-white font-bold text-sm sm:text-base">
                                                Descida de Preço
                                            </span>
                                        </div>
                                    )}
                                    {/* Click indicator overlay */}
                                    <div className="absolute inset-0 bg-black/0 group-hover:bg-black/10 transition-colors flex items-center justify-center pointer-events-none">
                                        <span className="opacity-0 group-hover:opacity-100 text-white text-sm font-medium bg-black/50 px-4 py-2 rounded-lg transition-opacity">
                                            Clique para ampliar
                                        </span>
                                    </div>
                                </div>

                                {/* Thumbnail Gallery */}
                                {property.images && property.images.length > 1 && (
                                    <div className="flex items-center gap-2">
                                        <button
                                            onClick={() => navigateImage('prev')}
                                            className="flex-shrink-0 p-2 hover:bg-neutral-100 rounded-lg transition-colors"
                                            aria-label="Anterior"
                                        >
                                            <FaChevronLeft className="w-4 h-4 text-neutral-600" />
                                        </button>
                                        <div className="flex-1 flex gap-2 overflow-x-auto">
                                            {property.images.map((image, index) => (
                                                <button
                                                    key={index}
                                                    onClick={() => selectThumbnail(index)}
                                                    className={`flex-shrink-0 w-20 h-20 sm:w-24 sm:h-24 rounded-lg overflow-hidden border-2 transition-all cursor-pointer ${
                                                        selectedThumbnailIndex === index
                                                            ? "border-primary shadow-md"
                                                            : "border-neutral-200 hover:border-neutral-300"
                                                    }`}
                                                >
                                                    <img
                                                        src={image}
                                                        alt={`${property.type} - Imagem ${index + 1}`}
                                                        className="w-full h-full object-cover"
                                                    />
                                                </button>
                                            ))}
                                        </div>
                                        <button
                                            onClick={() => navigateImage('next')}
                                            className="flex-shrink-0 p-2 hover:bg-neutral-100 rounded-lg transition-colors"
                                            aria-label="Seguinte"
                                        >
                                            <FaChevronRight className="w-4 h-4 text-neutral-600" />
                                        </button>
                                    </div>
                                )}
                            </div>

                            {/* Right: Property Details & Agent */}
                            <div className="space-y-4 order-2 lg:order-2">
                                {/* Back Button - Outside the gray box */}
                                <Link
                                    href={route("real-estate")}
                                    className="inline-block"
                                >
                                    <button className="bg-neutral-800 hover:bg-neutral-700 text-white px-6 py-2.5 rounded-lg font-medium transition-colors w-full sm:w-auto">
                                        Voltar
                                    </button>
                                </Link>

                                {/* Light Gray Content Box */}
                                <div className="bg-neutral-50 rounded-2xl p-4 sm:p-6 lg:p-8 space-y-4 sm:space-y-6 relative z-10 lg:max-h-[640px] lg:flex lg:flex-col">
                                    {/* Price and Type */}
                                    <div>
                                        <h1 className="text-3xl sm:text-4xl lg:text-5xl xl:text-6xl font-bold text-primary mb-2">
                                            {property.price}
                                        </h1>
                                        <h2 className="text-2xl sm:text-3xl lg:text-4xl xl:text-5xl font-bold text-neutral-900 mb-2">
                                            {property.type}
                                        </h2>
                                        <p className="text-neutral-700 text-base sm:text-lg lg:text-xl font-bold mb-4">
                                            {property.location}
                                        </p>

                                        {/* Stats Icons */}
                                        <div className="flex items-center gap-6 sm:gap-8">
                                            <div className="flex items-center gap-2">
                                                <HouseIcon className="w-6 h-6 text-neutral-700" />
                                                <span className="text-neutral-700 font-medium">{propertyDetails.grossArea}</span>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <BedIcon className="w-6 h-6 text-neutral-700" />
                                                <span className="text-neutral-700 font-medium">{propertyDetails.bedrooms}</span>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <ShowerIcon className="w-6 h-6 text-neutral-700" />
                                                <span className="text-neutral-700 font-medium">{propertyDetails.bathrooms}</span>
                                            </div>
                                        </div>
                                    </div>

                                    {/* Property Description */}
                                    <div className="prose max-w-none space-y-3 sm:space-y-4 lg:overflow-y-auto lg:flex-1">
                                        <p className="text-neutral-700 text-sm sm:text-base leading-relaxed whitespace-pre-line">
                                            {propertyDetails.description}
                                        </p>
                                    </div>
                                </div>

                                {/* Agent Card */}
                                <div className="bg-white border border-neutral-200 rounded-2xl p-4 sm:p-6 shadow-lg z-20 flex flex-row items-center gap-4 w-full">
                                    <img
                                        src={agent.photo}
                                        alt={agent.name}
                                        className="w-16 h-16 sm:w-20 sm:h-20 rounded-full object-contain border-2 border-neutral-200 flex-shrink-0"
                                    />
                                    <div className="flex-1 min-w-0">
                                        <h3 className="font-bold text-neutral-900 text-base sm:text-lg mb-1">
                                            {agent.name}
                                        </h3>
                                        <p className="text-neutral-600 text-xs sm:text-sm mb-3">
                                            Avaliação de {agent.rating}/{agent.maxRating}
                                        </p>
                                        <a
                                            href="mailto:geral@lfimovida.pt?subject=Contacto sobre propriedade&body=Olá, gostaria de obter mais informações sobre esta propriedade."
                                            className="inline-block"
                                        >
                                            <PrimaryButton className="mt-3 text-sm py-2 w-full">
                                                Contacta-me
                                            </PrimaryButton>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </main>

                {/* Bottom Section: Details and Location */}
                <section className="bg-neutral-50 py-8 sm:py-12 lg:py-16 px-4 sm:px-6 lg:px-8 xl:px-12">
                    <div className="max-w-7xl mx-auto">
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12">
                            {/* Left: Property Details and Location Text */}
                            <div className="space-y-12">
                                {/* Property Details Section */}
                                <div>
                                    <h3 className="text-2xl sm:text-3xl font-bold text-neutral-900 mb-6">
                                        Detalhes da Moradia
                                    </h3>

                                    {/* Stats Icons */}
                                    <div className="flex items-center gap-6 sm:gap-8 mb-6">
                                        <div className="flex items-center gap-2">
                                            <HouseIcon className="w-6 h-6 text-neutral-700" />
                                            <span className="text-neutral-700 font-medium">{propertyDetails.grossArea}</span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <BedIcon className="w-6 h-6 text-neutral-700" />
                                            <span className="text-neutral-700 font-medium">{propertyDetails.bedrooms}</span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <ShowerIcon className="w-6 h-6 text-neutral-700" />
                                            <span className="text-neutral-700 font-medium">{propertyDetails.bathrooms}</span>
                                        </div>
                                    </div>

                                    {/* Description Text */}
                                    <div className="prose max-w-none space-y-4">
                                        <p className="text-neutral-700 text-sm sm:text-base leading-relaxed">
                                            Esta moradia T3 com {propertyDetails.grossArea} de área privada e {propertyDetails.lotSize} de terreno, oferece uma distribuição prática e harmoniosa, ideal para quem procura conforto, funcionalidade e bom gosto. As três amplas suites beneficiam de excelente iluminação natural e acabamentos modernos, criando um ambiente acolhedor e tranquilo. As três casas de banho estão totalmente equipadas e apresentam um design funcional e elegante.
                                        </p>
                                        <p className="text-neutral-700 text-sm sm:text-base leading-relaxed">
                                            A moradia foi construída em {propertyDetails.yearBuilt} e encontra-se em excelente estado de conservação, refletindo o cuidado e a qualidade dos materiais utilizados. Possui certificado energético classe {propertyDetails.energyRating}, garantindo conforto térmico e maior poupança energética.
                                        </p>
                                        <p className="text-neutral-700 text-sm sm:text-base leading-relaxed">
                                            Esta é uma casa pensada para quem valoriza o equilíbrio entre qualidade de vida, modernidade e eficiência.
                                        </p>
                                    </div>
                                </div>

                                {/* Location Section */}
                                <div>
                                    <h3 className="text-2xl sm:text-3xl font-bold text-neutral-900 mb-6">
                                        Localização
                                    </h3>
                                    <div className="prose max-w-none space-y-4">
                                        <p className="text-neutral-700 text-sm sm:text-base leading-relaxed whitespace-pre-line">
                                            {propertyDetails.locationDescription}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            {/* Right: Map */}
                            <div className="lg:sticky lg:top-4 h-[500px] lg:h-[600px]">
                                <div className="w-full h-full bg-neutral-100 rounded-2xl overflow-hidden border border-neutral-200">
                                    <PropertyMap
                                        location={property.location}
                                        coordinates={property.coordinates} // Optional: { lat: 41.2953, lng: -7.7453 }
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <GuestFooter />
            </div>

            {/* Image Lightbox */}
            {property.images && property.images.length > 0 && (
                <ImageLightbox
                    images={property.images}
                    currentIndex={lightboxIndex}
                    isOpen={isLightboxOpen}
                    onClose={closeLightbox}
                    onNavigate={navigateLightbox}
                />
            )}
        </>
    );
}


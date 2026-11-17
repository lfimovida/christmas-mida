import { Link, router } from "@inertiajs/react";
import { useState } from "react";
import { FaChevronLeft, FaChevronRight, FaHeart } from "react-icons/fa";
import { FaWhatsapp } from "react-icons/fa";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import SeoHead from "@/Components/SeoHead";
import PropertyMap from "@/Components/PropertyMap";
import ImageLightbox from "@/Components/ImageLightbox";
import PropertyVirtualTours from "@/Components/VirtualTours/PropertyVirtualTours";
import { HouseIcon, BedIcon, ShowerIcon } from "@/Components/PropertyIcons";
import { areaLabel, lotSizeLabel, priceLabel, roomCountLabel } from "@/lib/propertyDisplay";
import LoginIconLink from "@/Components/Guest/LoginIconLink";
import { Button } from "@/Components/ui/button";

// wa.me needs the number in international form with no «+», spaces or «00».
// Agents' phones are stored as typed (usually 9 digits), which sent the
// visitor to a non-existent chat. Same normalisation as BirthdayPopup.
const whatsappNumber = (phone) => {
    const digits = String(phone ?? "").replace(/\D/g, "").replace(/^00/, "");
    return digits.length === 9 ? `351${digits}` : digits;
};

export default function PropertyDetails({ property }) {
    // Load favorites from localStorage
    const [favorites, setFavorites] = useState(() => {
        const saved = localStorage.getItem('realEstateFavorites');
        return saved ? new Set(JSON.parse(saved)) : new Set();
    });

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

    const toggleFavorite = () => {
        setFavorites((prev) => {
            const newFavorites = new Set(prev);
            if (newFavorites.has(property.id)) {
                newFavorites.delete(property.id);
            } else {
                newFavorites.add(property.id);
            }
            // Save to localStorage
            localStorage.setItem('realEstateFavorites', JSON.stringify(Array.from(newFavorites)));
            return newFavorites;
        });
    };

    const currentImage = property.images && property.images.length > 0
        ? property.images[currentImageIndex]
        : property.images?.[0] || "/img/house/house-2.png";

    // Agent data from property object
    const agent = {
        name: property.agent_name || "Agente",
        photo: property.agent_photo || "/img/house/PAULO REIS.png",
        rating: property.agent_rating ?? null, // Only show if exists
        maxRating: property.agent_max_rating ?? null, // Only show if exists
        phone: property.agent_phone || "351912653866", // Default fallback phone
    };

    const propertyType = property.property_type || property.type || "Propriedade";
    const propertyLocation = property.location || "";

    // Property details from property object
    //
    // LF-100295 — TODOS os campos deste bloco tinham um valor inventado do
    // outro lado do `||`, e como `0` e `null` são ambos falsy em JavaScript um
    // imóvel por preencher não aparecia vazio: aparecia **com as medidas de
    // outra casa**, como afirmações de facto numa página dirigida a
    // compradores. Um terreno com 0 quartos era anunciado com «3 quartos» e
    // 108 m². Nenhum valor deste bloco pode voltar a ser um literal — cada
    // campo diz em baixo o que faz na ausência do dado.
    const propertyDetails = {
        grossArea: areaLabel(property),
        lotSize: lotSizeLabel(property),
        // LF-100301 — estes dois seguem agora a regra da área, e pela mesma
        // razão. O `?? 0` que aqui estava era ramo morto (a coluna é NOT NULL,
        // nunca chega `null`) e o que sobrava era um «0» desenhado pelo mesmo
        // `<span>`, com o mesmo estilo, na mesma posição que um «3»: um
        // apartamento por preencher anunciava «0 quartos» como facto. A
        // decisão e o seu custo estão em `lib/propertyDisplay.js`.
        bedrooms: roomCountLabel(property.bedrooms),
        bathrooms: roomCountLabel(property.bathrooms),
        // Estes dois não são desenhados hoje por nenhum sítio da página. Ficam
        // honestos na mesma: o «B» por omissão era um certificado energético
        // — que é regulado — afirmado sobre um imóvel que não o tem.
        yearBuilt: property.year_built || null,
        energyRating: property.energy_rating || null,
        // A frase automática afirmava «moradia T3» sobre qualquer imóvel. Passa
        // a dizer só o que se sabe, no mesmo tom da descrição SEO em baixo.
        description: property.description
            || `${propertyType}${propertyLocation ? ` em ${propertyLocation}` : ""}${areaLabel(property) ? ` com ${areaLabel(property)} de área` : ""}. Contacte-nos para mais informações.`,
        locationDescription: property.location_description || `Situada em ${property.location}, esta propriedade oferece um estilo de vida tranquilo e familiar, rodeado pela natureza e com vistas desimpedidas.`,
    };

    // Dynamic SEO data
    // Sem preço, o `${propertyPrice ? ...}` a seguir deixa cair o segmento
    // inteiro: «Terreno em Tavira», e não «Terreno em Tavira - 0€»
    // (LF-100295). O `|| property.price` que aqui estava reintroduzia o 0.
    const propertyPrice = property.formatted_price || "";
    const propertyTitle = `${propertyType}${propertyLocation ? ` em ${propertyLocation}` : ""}${propertyPrice ? ` - ${propertyPrice}` : ""}`;
    const propertyDescription = property.description 
        ? `${property.description.substring(0, 150)}...`
        : `${propertyType}${propertyLocation ? ` localizada em ${propertyLocation}` : ""}${property.formatted_area ? ` com ${property.formatted_area}` : ""}. ${property.bedrooms ? `${property.bedrooms} quartos` : ""}${property.bathrooms ? `, ${property.bathrooms} casas de banho` : ""}. Contacte-nos para mais informações.`;
    const propertyOgImage = currentImage && currentImage.startsWith('http') 
        ? currentImage 
        : (currentImage && currentImage.startsWith('/') 
            ? currentImage 
            : `/img/house/house-2.png`);
    const propertyCanonical = typeof window !== 'undefined' 
        ? window.location.pathname 
        : `/imobiliario/${property.id}`;

    return (
        <>
            <SeoHead
                title={propertyTitle}
                description={propertyDescription}
                canonical={propertyCanonical}
                ogImage={propertyOgImage}
                ogType="article"
            />
            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <header className="z-20 flex justify-between items-center px-4 sm:px-6 lg:px-8 xl:px-[50px] pt-6 sm:pt-8 lg:pt-10 pb-4">
                    <Link href={route("real-estate")}>
                        <ApplicationLogo
                            src="img/logo-black.svg"
                            className="w-auto h-12 sm:h-16 lg:h-20"
                        />
                    </Link>
                    <LoginIconLink iconClassName="w-6 h-6 sm:w-[30px] sm:h-[30px] text-neutral-900 hover:text-primary transition-colors" />
                </header>

                {/* Main Content */}
                <main className="flex-1 px-4 sm:px-6 lg:px-8 xl:px-12 pb-8 lg:pb-12">
                    <div className="max-w-7xl mx-auto">
                        {/* Top Section: Image and Details */}
                        <div className="grid grid-cols-1 lg:grid-cols-[1.2fr_0.8fr] gap-4 sm:gap-6 lg:gap-8">
                            {/* Left: Property Images */}
                            <div className="space-y-3 sm:space-y-4 order-1 lg:order-1">
                                {/* Main Image */}
                                <div
                                    className="relative rounded-2xl overflow-hidden w-full h-[300px] sm:h-[400px] md:h-[500px] lg:h-[700px] bg-secondary cursor-pointer group"
                                    onClick={() => openLightbox(currentImageIndex)}
                                >
                                    <img
                                        src={currentImage}
                                        alt={property.property_type || property.type}
                                        className="w-full h-full object-cover transition-transform group-hover:scale-105 pointer-events-none"
                                    />
                                    {/* Highlight Banner */}
                                    {property.is_highlighted && (
                                        <div className="absolute bottom-0 left-0 bg-accent px-6 py-3 shadow-lg z-10 pointer-events-none">
                                            <span className="text-accent-foreground font-bold text-sm sm:text-base">
                                                {property.highlight_message || "Destaque"}
                                            </span>
                                        </div>
                                    )}
                                    {/* Favorite Button */}
                                    <button
                                        onClick={(e) => {
                                            e.stopPropagation();
                                            toggleFavorite();
                                        }}
                                        className="absolute top-4 right-4 bg-white rounded-full p-3 hover:bg-primary-light transition-colors z-10"
                                    >
                                        <FaHeart className={`w-5 h-5 sm:w-6 sm:h-6 transition-colors ${
                                            favorites.has(property.id) ? "text-accent-ink fill-accent" : "text-neutral-600"
                                        }`} />
                                    </button>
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
                                            className="flex-shrink-0 p-2 hover:bg-secondary rounded-lg transition-colors"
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
                                                            ? "border-primary shadow-sm"
                                                            : "border-neutral-200 hover:border-neutral-300"
                                                    }`}
                                                >
                                                    <img
                                                        src={image}
                                                        alt={`${property.property_type || property.type} - Imagem ${index + 1}`}
                                                        className="w-full h-full object-cover"
                                                    />
                                                </button>
                                            ))}
                                        </div>
                                        <button
                                            onClick={() => navigateImage('next')}
                                            className="flex-shrink-0 p-2 hover:bg-secondary rounded-lg transition-colors"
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
                                    <Button variant="dark" className="w-full sm:w-auto">
                                        Voltar
                                    </Button>
                                </Link>

                                {/* Light Gray Content Box */}
                                <div className="bg-primary-light rounded-2xl p-4 sm:p-6 lg:p-8 space-y-4 sm:space-y-6 relative z-10 lg:max-h-[640px] lg:flex lg:flex-col">
                                    {/* Price and Type */}
                                    <div>
                                        <h1 className="text-3xl sm:text-4xl lg:text-5xl xl:text-6xl font-bold text-accent-ink mb-2">
                                            {priceLabel(property)}
                                        </h1>
                                        <h2 className="text-2xl sm:text-3xl lg:text-4xl xl:text-5xl font-bold text-neutral-900 mb-2">
                                            {property.property_type || property.type}
                                        </h2>
                                        <p className="text-neutral-700 text-base sm:text-lg lg:text-xl font-bold mb-4">
                                            {property.location}
                                        </p>

                                        {/* Stats Icons */}
                                        <div className="flex items-center gap-6 sm:gap-8">
                                            {propertyDetails.grossArea && (
                                                <div className="flex items-center gap-2">
                                                    <HouseIcon className="w-6 h-6 text-neutral-700" />
                                                    <span className="text-neutral-700 font-medium">{propertyDetails.grossArea}</span>
                                                </div>
                                            )}
                                            {/* Sem quartos preenchidos a estatística desaparece — LF-100301. */}
                                            {propertyDetails.bedrooms && (
                                                <div className="flex items-center gap-2">
                                                    <BedIcon className="w-6 h-6 text-neutral-700" />
                                                    <span className="text-neutral-700 font-medium">{propertyDetails.bedrooms}</span>
                                                </div>
                                            )}
                                            {propertyDetails.bathrooms && (
                                                <div className="flex items-center gap-2">
                                                    <ShowerIcon className="w-6 h-6 text-neutral-700" />
                                                    <span className="text-neutral-700 font-medium">{propertyDetails.bathrooms}</span>
                                                </div>
                                            )}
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
                                        {agent.rating !== null && agent.maxRating !== null && (
                                            <p className="text-neutral-600 text-xs sm:text-sm mb-3">
                                                Avaliação de {agent.rating}/{agent.maxRating}
                                            </p>
                                        )}
                                        <a
                                            href={`https://wa.me/${whatsappNumber(agent.phone)}?text=Olá, gostaria de obter mais informações sobre esta propriedade: ${property.property_type || property.type} em ${property.location}`}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-block"
                                            onClick={() => {
                                                // Track lead generation
                                                if (property.id && property.agent_id) {
                                                    window.axios.post('/api/real-estate/leads', {
                                                        house_id: property.id,
                                                        agent_id: property.agent_id,
                                                        source: 'whatsapp_contact',
                                                    })
                                                    .catch(error => {
                                                        console.error('Error tracking lead:', error?.message, error?.response?.status);
                                                    });
                                                } else {
                                                    console.warn('Missing property.id or property.agent_id:', Boolean(property.id), Boolean(property.agent_id));
                                                }
                                            }}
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

                {/* LF-1554 — visitas virtuais publicadas (vazio com a flag desligada). */}
                <PropertyVirtualTours tours={property.virtual_tours || []} />

                {/* Bottom Section: Details and Location */}
                {(property.description || property.location_description) && (
                    <section className="bg-primary-light py-8 sm:py-12 lg:py-16 px-4 sm:px-6 lg:px-8 xl:px-12">
                        <div className="max-w-7xl mx-auto">
                            <div className="grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12">
                                {/* Left: Property Details and Location Text */}
                                <div className="space-y-12">
                                    {/* Property Details Section */}
                                    {property.description && (
                                        <div>
                                            <h3 className="text-2xl sm:text-3xl font-bold text-neutral-900 mb-6">
                                                Detalhes da Moradia
                                            </h3>

                                            {/* Stats Icons */}
                                            <div className="flex items-center gap-6 sm:gap-8 mb-6">
                                                {propertyDetails.grossArea && (
                                                    <div className="flex items-center gap-2">
                                                        <HouseIcon className="w-6 h-6 text-neutral-700" />
                                                        <span className="text-neutral-700 font-medium">{propertyDetails.grossArea}</span>
                                                    </div>
                                                )}
                                                {/* Sem quartos preenchidos a estatística desaparece — LF-100301. */}
                                                {propertyDetails.bedrooms && (
                                                    <div className="flex items-center gap-2">
                                                        <BedIcon className="w-6 h-6 text-neutral-700" />
                                                        <span className="text-neutral-700 font-medium">{propertyDetails.bedrooms}</span>
                                                    </div>
                                                )}
                                                {propertyDetails.bathrooms && (
                                                    <div className="flex items-center gap-2">
                                                        <ShowerIcon className="w-6 h-6 text-neutral-700" />
                                                        <span className="text-neutral-700 font-medium">{propertyDetails.bathrooms}</span>
                                                    </div>
                                                )}
                                            </div>

                                            {/* Description Text */}
                                            <div className="prose max-w-none space-y-4">
                                                <p className="text-neutral-700 text-sm sm:text-base leading-relaxed whitespace-pre-line">
                                                    {property.description}
                                                </p>
                                            </div>
                                        </div>
                                    )}

                                    {/* Location Section */}
                                    {property.location_description && (
                                        <div>
                                            <h3 className="text-2xl sm:text-3xl font-bold text-neutral-900 mb-6">
                                                Localização
                                            </h3>
                                            <div className="prose max-w-none space-y-4">
                                                <p className="text-neutral-700 text-sm sm:text-base leading-relaxed whitespace-pre-line">
                                                    {property.location_description}
                                                </p>
                                            </div>
                                        </div>
                                    )}

                                    {/* Documents Section */}
                                    {property.public_documents && property.public_documents.length > 0 && (
                                        <div>
                                            <h3 className="text-2xl sm:text-3xl font-bold text-neutral-900 mb-6">
                                                Documentos
                                            </h3>
                                            <div className="space-y-3">
                                                {property.public_documents.map((document) => (
                                                    <a
                                                        key={document.id}
                                                        href={route('documents.public.download', document.id)}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="flex items-center justify-between p-4 bg-white border border-neutral-200 rounded-lg hover:border-primary hover:shadow-lg transition-all group"
                                                    >
                                                        <div className="flex items-center gap-3">
                                                            <svg className="w-6 h-6 text-primary group-hover:text-accent-ink transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                                            </svg>
                                                            <span className="text-neutral-700 font-medium group-hover:text-primary transition-colors">
                                                                {document.name}
                                                            </span>
                                                        </div>
                                                        <svg className="w-5 h-5 text-neutral-600 group-hover:text-primary transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                                        </svg>
                                                    </a>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>

                                {/* Right: Map */}
                                <div className="lg:sticky lg:top-4 h-[500px] lg:h-[600px]">
                                    <div className="w-full h-full bg-secondary rounded-2xl overflow-hidden border border-neutral-200">
                                        <PropertyMap
                                            location={property.location}
                                            coordinates={property.coordinates || (property.latitude && property.longitude ? { lat: property.latitude, lng: property.longitude } : null)}
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>
                )}

                <GuestFooter variant="real-estate" />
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


import { useEffect } from 'react';
import { FaTimes, FaChevronLeft, FaChevronRight } from 'react-icons/fa';

export default function ImageLightbox({
    images,
    currentIndex,
    isOpen,
    onClose,
    onNavigate
}) {
    // Close on ESC key
    useEffect(() => {
        const handleEscape = (e) => {
            if (e.key === 'Escape' && isOpen) {
                onClose();
            }
        };

        if (isOpen) {
            document.addEventListener('keydown', handleEscape);
            // Prevent body scroll when lightbox is open
            document.body.style.overflow = 'hidden';
        }

        return () => {
            document.removeEventListener('keydown', handleEscape);
            document.body.style.overflow = 'unset';
        };
    }, [isOpen, onClose]);

    // Navigate with arrow keys
    useEffect(() => {
        const handleArrowKeys = (e) => {
            if (!isOpen) return;

            if (e.key === 'ArrowLeft') {
                onNavigate('prev');
            } else if (e.key === 'ArrowRight') {
                onNavigate('next');
            }
        };

        document.addEventListener('keydown', handleArrowKeys);
        return () => document.removeEventListener('keydown', handleArrowKeys);
    }, [isOpen, onNavigate]);

    if (!isOpen || !images || images.length === 0) return null;

    const currentImage = images[currentIndex];

    return (
        <div
            className="fixed inset-0 z-50 bg-black/40 backdrop-blur-md flex items-center justify-center p-4"
            onClick={onClose}
        >
            {/* Close Button */}
            <button
                onClick={onClose}
                className="absolute top-4 right-4 sm:top-6 sm:right-6 z-10 bg-white/90 hover:bg-white text-neutral-900 rounded-full p-3 sm:p-4 transition-all shadow-lg"
                aria-label="Fechar"
            >
                <FaTimes className="w-5 h-5 sm:w-6 sm:h-6" />
            </button>

            {/* Navigation Arrows */}
            {images.length > 1 && (
                <>
                    <button
                        onClick={(e) => {
                            e.stopPropagation();
                            onNavigate('prev');
                        }}
                        className="absolute left-4 sm:left-6 top-1/2 -translate-y-1/2 z-10 bg-white/90 hover:bg-white text-neutral-900 rounded-full p-3 sm:p-4 transition-all shadow-lg"
                        aria-label="Imagem anterior"
                    >
                        <FaChevronLeft className="w-5 h-5 sm:w-6 sm:h-6" />
                    </button>
                    <button
                        onClick={(e) => {
                            e.stopPropagation();
                            onNavigate('next');
                        }}
                        className="absolute right-4 sm:right-6 top-1/2 -translate-y-1/2 z-10 bg-white/90 hover:bg-white text-neutral-900 rounded-full p-3 sm:p-4 transition-all shadow-lg"
                        aria-label="Imagem seguinte"
                    >
                        <FaChevronRight className="w-5 h-5 sm:w-6 sm:h-6" />
                    </button>
                </>
            )}

            {/* Image Container */}
            <div
                className="relative w-full h-full flex items-center justify-center"
                onClick={(e) => e.stopPropagation()}
            >
                <img
                    src={currentImage}
                    alt={`Imagem ${currentIndex + 1} de ${images.length}`}
                    className="max-w-full max-h-full object-contain"
                />
            </div>

            {/* Image Counter */}
            {images.length > 1 && (
                <div className="absolute bottom-4 sm:bottom-6 left-1/2 -translate-x-1/2 z-10 bg-white/90 text-neutral-900 px-4 py-2 rounded-full shadow-lg text-sm sm:text-base font-medium">
                    {currentIndex + 1} / {images.length}
                </div>
            )}

            {/* Thumbnail Strip (optional, at bottom) */}
            {images.length > 1 && images.length <= 10 && (
                <div className="absolute bottom-16 sm:bottom-20 left-1/2 -translate-x-1/2 z-10 flex gap-2 max-w-[90%] overflow-x-auto px-4">
                    {images.map((image, index) => (
                        <button
                            key={index}
                            onClick={(e) => {
                                e.stopPropagation();
                                onNavigate(index);
                            }}
                            className={`flex-shrink-0 w-16 h-16 sm:w-20 sm:h-20 rounded-lg overflow-hidden border-2 transition-all ${
                                index === currentIndex
                                    ? "border-white shadow-lg scale-110 ring-2 ring-white"
                                    : "border-white/50 hover:border-white opacity-80 hover:opacity-100"
                            }`}
                        >
                            <img
                                src={image}
                                alt={`Thumbnail ${index + 1}`}
                                className="w-full h-full object-cover"
                            />
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}


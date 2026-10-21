import { useEffect, useRef } from 'react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { FaTimes, FaChevronLeft, FaChevronRight } from 'react-icons/fa';
import { Dialog, DialogPortal, DialogOverlay, DialogTitle } from '@/Components/ui/dialog';

// Galeria em ecrã inteiro (LF-100369 B4): diálogo Radix — nome acessível, Tab
// preso, Esc fecha, foco devolvido à miniatura que a abriu e o scroll da
// página bloqueado enquanto está aberta. Clicar fora da imagem e dos botões
// fecha, como antes; as setas do teclado navegam.
export default function ImageLightbox({
    images,
    currentIndex,
    isOpen,
    onClose,
    onNavigate
}) {
    const openerRef = useRef(null);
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

    const hasImages = !!images && images.length > 0;
    const currentImage = hasImages ? images[currentIndex] : null;
    const floating = 'bg-white/90 hover:bg-white text-neutral-900 rounded-full shadow-lg transition-colors motion-reduce:transition-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent';

    return (
        <Dialog open={!!isOpen && hasImages} onOpenChange={(open) => { if (!open) onClose(); }}>
            <DialogPortal>
                <DialogOverlay className="bg-neutral-900/60 backdrop-blur-md" />
                <DialogPrimitive.Content
                    aria-describedby={undefined}
                    onOpenAutoFocus={() => { openerRef.current = document.activeElement; }}
                    onCloseAutoFocus={(e) => {
                        // Sem <DialogTrigger> o Radix mandava o foco para o <body>:
                        // devolve-o a quem abriu (o botão do menu / a miniatura).
                        const el = openerRef.current;
                        if (el && el.isConnected && typeof el.focus === "function") { e.preventDefault(); el.focus(); }
                    }}
                    className="fixed inset-0 z-50 flex items-center justify-center p-4 focus:outline-none motion-reduce:animate-none data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0"
                    onClick={onClose}
                >
                    {hasImages && (
                        <>
                            <DialogTitle className="sr-only">
                                Imagem {currentIndex + 1} de {images.length}
                            </DialogTitle>

                            {/* Close Button */}
                            <button
                                type="button"
                                onClick={onClose}
                                className={`absolute top-4 right-4 sm:top-6 sm:right-6 z-10 p-3 sm:p-4 ${floating}`}
                                aria-label="Fechar"
                            >
                                <FaTimes className="w-5 h-5 sm:w-6 sm:h-6" />
                            </button>

                            {/* Navigation Arrows */}
                            {images.length > 1 && (
                                <>
                                    <button
                                        type="button"
                                        onClick={(e) => {
                                            e.stopPropagation();
                                            onNavigate('prev');
                                        }}
                                        className={`absolute left-4 sm:left-6 top-1/2 -translate-y-1/2 z-10 p-3 sm:p-4 ${floating}`}
                                        aria-label="Imagem anterior"
                                    >
                                        <FaChevronLeft className="w-5 h-5 sm:w-6 sm:h-6" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={(e) => {
                                            e.stopPropagation();
                                            onNavigate('next');
                                        }}
                                        className={`absolute right-4 sm:right-6 top-1/2 -translate-y-1/2 z-10 p-3 sm:p-4 ${floating}`}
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
                                <div className="absolute bottom-4 sm:bottom-6 left-1/2 -translate-x-1/2 z-10 bg-white/90 text-neutral-900 px-4 py-2 rounded-full shadow-lg text-sm sm:text-base font-medium" aria-hidden="true">
                                    {currentIndex + 1} / {images.length}
                                </div>
                            )}

                            {/* Thumbnail Strip (optional, at bottom) */}
                            {images.length > 1 && images.length <= 10 && (
                                <div className="absolute bottom-16 sm:bottom-20 left-1/2 -translate-x-1/2 z-10 flex gap-2 max-w-[90%] overflow-x-auto px-4">
                                    {images.map((image, index) => (
                                        <button
                                            type="button"
                                            key={index}
                                            onClick={(e) => {
                                                e.stopPropagation();
                                                onNavigate(index);
                                            }}
                                            aria-label={`Ver imagem ${index + 1}`}
                                            aria-current={index === currentIndex ? 'true' : undefined}
                                            className={`flex-shrink-0 w-16 h-16 sm:w-20 sm:h-20 rounded-lg overflow-hidden border-2 transition-all motion-reduce:transition-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent ${
                                                index === currentIndex
                                                    ? "border-white shadow-lg scale-110 ring-2 ring-white"
                                                    : "border-white/50 hover:border-white opacity-80 hover:opacity-100"
                                            }`}
                                        >
                                            <img
                                                src={image}
                                                alt=""
                                                className="w-full h-full object-cover"
                                            />
                                        </button>
                                    ))}
                                </div>
                            )}
                        </>
                    )}
                </DialogPrimitive.Content>
            </DialogPortal>
        </Dialog>
    );
}

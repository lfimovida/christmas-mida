import React, { useState, useEffect } from "react";
import NewsCard from "@/Components/NewsCard";
import { FaChevronLeft, FaChevronRight } from "react-icons/fa";

function NewsContainer() {

    const [newsArr, setNewsArr] = useState(null);
    const [loading, setLoading] = useState(true);
    const [centerIndex, setCenterIndex] = useState(0);
    const [leavingIndex, setLeavingIndex] = useState(null);
    const [windowWidth, setWindowWidth] = useState(typeof window !== 'undefined' ? window.innerWidth : 1024);

    useEffect(() => {
        const handleResize = () => {
            setWindowWidth(window.innerWidth);
        };

        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, []);

    const shiftLeft = () => {
        const nextIndex = (centerIndex + 1) % newsArr.length;
        setLeavingIndex(
            (centerIndex - 2 + newsArr.length) % newsArr.length
        );
        setCenterIndex(nextIndex);
    };

    const shiftRight = () => {
        const nextIndex =
            (centerIndex - 1 + newsArr.length) % newsArr.length;
        setLeavingIndex((centerIndex + 2) % newsArr.length);
        setCenterIndex(nextIndex);
    };

    useEffect(() => {
        // Fetch data from the API using axios (which has proper credentials/headers configured)
        // Using web.news route which is in web.php and has proper session auth
        window.axios.get(route("web.news"))
            .then((response) => {
                const data = response.data;
                setNewsArr(data);
                // Set center index to middle item if we have multiple items, otherwise 0
                if (data && data.length > 0) {
                    // For single item, always center at index 0
                    // For multiple items, center at index 2 if available, otherwise middle
                    const initialCenterIndex = data.length === 1
                        ? 0
                        : Math.min(2, Math.floor((data.length - 1) / 2));
                    setCenterIndex(initialCenterIndex);
                }
            })
            .catch((error) => console.error("Error fetching news:", error?.message, error?.response?.status))
            .finally(() => setLoading(false));
    }, []);

    // Responsive spacing based on screen size
    const getBaseSpacing = () => {
        if (windowWidth < 640) return 180; // Mobile
        if (windowWidth < 768) return 200; // Small tablets
        if (windowWidth < 1024) return 210; // Tablets
        return 220; // Desktop
    };

    const getChevronPosition = () => {
        if (windowWidth < 640) return "4px"; // Mobile - closer to edge
        if (windowWidth < 768) return "8px"; // Small tablets
        return "10%"; // Desktop
    };

    const getCarouselPadding = () => {
        if (windowWidth < 640) return "40px"; // Mobile - account for chevron + spacing
        if (windowWidth < 768) return "44px"; // Small tablets
        return "10%"; // Desktop - match chevron position
    };

    const baseSpacing = getBaseSpacing();
    const chevronPosition = getChevronPosition();
    const carouselPadding = getCarouselPadding();
    const chevronSize = windowWidth < 640 ? 20 : 24;

    return (
        <>
        {/* LF-100369 D8 — esqueleto enquanto as novidades chegam, em vez de
            300 px vazios. */}
        {loading && (
            <div className="flex justify-center items-center gap-4 h-48 sm:h-56 md:h-64" aria-hidden="true">
                {[0, 1, 2].map((i) => (
                    <div key={i} className={`rounded-2xl bg-white/10 motion-safe:animate-pulse ${i === 1 ? "w-44 h-40 sm:w-56 sm:h-48" : "hidden sm:block w-44 h-40"}`} />
                ))}
            </div>
        )}
        { newsArr && newsArr.length > 0 &&
        <div className="flex items-center w-full relative px-2 sm:px-0">
            {/* Left Chevron */}
            <button
                type="button"
                onClick={shiftRight}
                aria-label="Novidade anterior"
                className="absolute z-20 p-2.5 rounded-full text-white hover:opacity-80 transition-opacity focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                style={{
                    left: chevronPosition,
                    top: "50%",
                    transform: "translateY(-50%)",
                }}
            >
                <FaChevronLeft size={chevronSize} aria-hidden="true" />
            </button>

            {/* Carousel */}
            <div
                className="relative flex justify-center items-center w-full h-48 sm:h-56 md:h-64 overflow-hidden bg-transparent"
                style={{
                    paddingLeft: carouselPadding,
                    paddingRight: carouselPadding,
                }}
            >
                <div className="relative w-full h-full flex items-center justify-center">
                    {newsArr.map((news, index) => {
                        const offset = index - centerIndex;
                        const adjustedOffset =
                            offset < -2
                                ? offset + newsArr.length
                                : offset > 2
                                ? offset - newsArr.length
                                : offset;

                        // Is this card the one leaving?
                        const isLeaving = index === leavingIndex;

                        // Scale factor responsive
                        const scaleFactor = windowWidth < 640 ? 1.1 : 1.2;
                        const scaledWidthAdjustment =
                            (scaleFactor - 1) * baseSpacing;

                        // Adjust spacing dynamically
                        const translateX =
                            adjustedOffset === 0
                                ? 0 // Center card stays at 0
                                : adjustedOffset * baseSpacing +
                                  (adjustedOffset > 0
                                      ? scaledWidthAdjustment / 2
                                      : -scaledWidthAdjustment / 2);

                        const scale = adjustedOffset === 0 ? scaleFactor : 1;

                        // Assign z-index
                        const zIndex = isLeaving ? 0 : 10;

                        return (
                            <div
                                key={index}
                                className="absolute transition-transform duration-[1500ms] ease-in-out pointer-events-auto"
                                style={{
                                    transform: `translateX(${translateX}px) scale(${scale})`,
                                    zIndex: zIndex,
                                }}
                                onTransitionEnd={() => {
                                    if (isLeaving) setLeavingIndex(null);
                                }}
                            >
                                <NewsCard
                                    news={news}
                                    index={index}
                                    selected={adjustedOffset === 0}
                                />
                            </div>
                        );
                    })}
                </div>
            </div>

            {/* Right Chevron */}
            <button
                type="button"
                onClick={shiftLeft}
                aria-label="Novidade seguinte"
                className="absolute z-20 p-2.5 rounded-full text-white hover:opacity-80 transition-opacity focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                style={{
                    right: chevronPosition,
                    top: "50%",
                    transform: "translateY(-50%)",
                }}
            >
                <FaChevronRight size={chevronSize} aria-hidden="true" />
            </button>
        </div>
    }
    </>
    );
}

export default NewsContainer;

import React, { useState, useEffect } from "react";
import NewsCard from "@/Components/NewsCard";
import { FaChevronLeft, FaChevronRight } from "react-icons/fa";

function NewsContainer() {

    const [newsArr, setNewsArr] = useState(null);
    const [centerIndex, setCenterIndex] = useState(2);
    const [leavingIndex, setLeavingIndex] = useState(null);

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
        // Fetch data from the API
        fetch(route("news"))
            .then((response) => response.json())
            .then((data) => setNewsArr(data))
            .catch((error) => console.error("Error fetching news:", error));
    }, []);

    return (
        <>
        { newsArr && newsArr.length > 0 &&
        <div className="flex items-center w-full relative">
            {/* Left Chevron */}
            <FaChevronLeft
                className="absolute text-white cursor-pointer z-20"
                size={24}
                onClick={shiftLeft}
                style={{
                    left: "10%", // Position close to the first card
                    transform: "translateY(-50%)",
                }}
            />

            {/* Carousel */}
            <div className="relative flex justify-center items-center w-full h-64 overflow-hidden bg-transparent">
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

                        // Base card width (spacing between centers)
                        const baseSpacing = 220; // Adjust as needed
                        const scaleFactor = 1.2; // Scale for the center card
                        const scaledWidthAdjustment =
                            (scaleFactor - 1) * baseSpacing; // Extra space taken by zoomed card

                        // Adjust spacing dynamically
                        const translateX =
                            adjustedOffset === 0
                                ? 0 // Center card stays at 0
                                : adjustedOffset * baseSpacing +
                                  (adjustedOffset > 0
                                      ? scaledWidthAdjustment / 2
                                      : -scaledWidthAdjustment / 2);

                        const scale = adjustedOffset === 0 ? scaleFactor : 1; // Scale up the center card

                        // Assign z-index
                        const zIndex = isLeaving ? 0 : 10; // Leaving card always at the bottom

                        return (
                            <div
                                key={index}
                                className="absolute transition-transform duration-[1500ms] ease-in-out"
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
                                    selected={adjustedOffset === 0}
                                />
                            </div>
                        );
                    })}
                </div>
            </div>

            {/* Right Chevron */}
            <FaChevronRight
                className="absolute text-white cursor-pointer z-20"
                size={24}
                onClick={shiftRight}
                style={{
                    right: "10%", // Position close to the last card
                    transform: "translateY(-50%)",
                }}
            />
        </div>
    }
    </>
    );
}

export default NewsContainer;

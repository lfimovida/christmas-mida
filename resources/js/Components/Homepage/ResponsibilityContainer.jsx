import { Transition } from "@headlessui/react";
import { Children } from "react";

export default function ResponsibilityContainer({ isOpen, children }) {
    const childrenCount = Children.count(children);
    const justifyClass = childrenCount >= 4 ? "justify-center lg:justify-start" : "justify-center";

    return (
        <>
            <Transition
                show={isOpen}
                enter="transition ease-out duration-500"
                enterFrom="opacity-0 scale-95"
                enterTo="opacity-100 scale-100"
                leave="transition ease-in duration-75"
                leaveFrom="opacity-100 scale-100"
                leaveTo="opacity-0 scale-95"
            >
                <div data-tour="homepage-quick-actions" className={`flex flex-wrap ${justifyClass} gap-4 sm:gap-6 w-full max-w-[53rem] mx-auto px-2 sm:px-0`}>
                    {children}
                </div>
            </Transition>
        </>
    );
}

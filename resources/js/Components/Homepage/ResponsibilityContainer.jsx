import { Transition } from "@headlessui/react";

export default function ResponsibilityContainer({ isOpen, children }) {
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
                <div className="flex flex-col sm:flex-row sm:space-x-4 space-y-4 sm:space-y-0">{children}</div>
            </Transition>
        </>
    );
}

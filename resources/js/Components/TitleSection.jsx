import { IoMdArrowDropdown } from "react-icons/io";

export default function TitleSection({ title, subtitle, showSupport = true }) {
    return (
        <section className="flex justify-center">
            <div className="w-full flex justify-between items-center">
                <div className="flex flex-col gap-y-2">
                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary break-words">
                        {title}
                    </span>
                    {subtitle ? (
                        <span className="text-sm">{subtitle}</span>
                    ) : null}
                </div>

                {/* TEMPORARY: Contactar suporte hidden - uncomment when ready to show */}
                {/* {showSupport ? (
                    <div className="inline-flex items-center bg-white rounded-lg px-4">
                        <span className="uppercase  text-black text-base">
                            Contactar suporte
                        </span>
                        <IoMdArrowDropdown color="#00A4DF"/>
                    </div>
                ) : null} */}
            </div>
        </section>
    );
}

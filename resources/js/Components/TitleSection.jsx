import { IoMdArrowDropdown } from "react-icons/io";

export default function TitleSection({ title, subtitle, showSupport = true }) {
    return (
        <section className="flex justify-center">
            <div className="w-full flex justify-between items-center">
                <div className="flex flex-col gap-y-2">
                    <span className="uppercase font-black text-5xl text-neutral-800">
                        {title}
                    </span>
                    {subtitle ? (
                        <span className="text-sm">{subtitle}</span>
                    ) : null}
                </div>

                {showSupport ? (
                    <div className="inline-flex items-center bg-white rounded-lg px-4">
                        <span className="uppercase  text-black text-base">
                            Contactar suporte
                        </span>
                        <IoMdArrowDropdown color="#00A4DF"/>
                    </div>
                ) : null}
            </div>
        </section>
    );
}

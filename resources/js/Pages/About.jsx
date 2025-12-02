import { Link, Head } from "@inertiajs/react";
import { useState, useRef, useEffect } from "react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import { FaUser } from "react-icons/fa";

const StatsContainer = ({ img, lefText, firstText, secondText, thirdText }) => {
    return (
        <div className="flex gap-2 items-center">
            <div className="w-32 h-32 flex items-center justify-center">
                {img && (
                    <img
                        src={img}
                        className="max-h-full max-w-full object-contain"
                        alt=""
                    />
                )}
                {lefText && (
                    <span className="uppercase font-black text-white text-5xl">
                        {lefText}
                    </span>
                )}
            </div>

            <div className="flex flex-col justify-center">
                <span
                    className="text-4xl text-accent font-black"
                    dangerouslySetInnerHTML={{ __html: firstText }}
                />
                <span
                    className="text-2xl text-white font-black"
                    dangerouslySetInnerHTML={{ __html: secondText }}
                />
                <span
                    className="text-xl text-white uppercase"
                    dangerouslySetInnerHTML={{ __html: thirdText }}
                />
            </div>
        </div>
    );
};

const FaqEntry = ({ title, description }) => {
    const [showDescription, setShowDescription] = useState(false);
    return (
        <div className="flex flex-col">
            <div
                className="flex gap-4 cursor-pointer"
                onClick={() => setShowDescription(!showDescription)}
            >
                <span
                    className="font-medium text-black text-xl"
                    dangerouslySetInnerHTML={{
                        __html: title,
                    }}
                />
                <span className="cursor-pointer font-black text-black text-2xl transition ease-out duration-500">
                    {`${showDescription ? "-" : "+"}`}
                </span>
            </div>

            <div
                className={`mt-2 overflow-hidden transition-all duration-500 ease-in-out ${showDescription ? "max-h-40 opacity-100 mt-2" : "max-h-0 opacity-0"}
        `}
            >
                <span
                    className="block text-black"
                    dangerouslySetInnerHTML={{
                        __html: description,
                    }}
                />
            </div>
        </div>
    );
};

export default function AboutUsPage() {
    return (
        <>
            <Head title="Welcome" />

            <div className="relative min-h-screen flex flex-col">
                <section
                    style={{
                        backgroundImage: "url(img/about/about.png)",
                        backgroundSize: "cover",
                        backgroundPosition: "center",
                        height: "600px",
                        width: "100%",
                    }}
                    className="pt-[50px]"
                >
                    <div className="flex justify-between px-[50px]  items-center">
                        <Link href={route("welcome")}>
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center space-x-6">
                            {/* <Dropdown>
                                <Dropdown.Trigger>
                                    <VscSearch className="w-[30px] h-[30px] text-white" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href="">
                                        WTV IS NEEDED
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown> */}

                            <Link href={route("login")}>
                                <FaUser className="w-[30px] h-[30px] text-white" />
                            </Link>

                            {/* <Dropdown>
                                <Dropdown.Trigger>
                                    <AiOutlineMenu className="w-[40px] h-[40px] text-white" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href="">
                                        WTV IS NEEDED
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown> */}
                        </div>
                    </div>
                </section>

                <section className="p-20">
                    <div className="flex justify-center">
                        <span className="font-black uppercase text-7xl text-primary">
                            Sobre Nós
                        </span>
                    </div>

                    <div className="flex justify-center mt-5">
                        <div className="flex justify-center text-center w-1/2">
                            <span className="text-lg text-black">
                                Estamos aqui para cuidar do que é mais
                                importante: A sua vida e a segurança dos seus
                                entes queridos. A nossa equipa experiente está
                                pronta para guiá-lo com soluções personalizadas,
                                garantindo tranquilidade financeira em qualquer
                                situação. Oferecemos planos de seguro de vida
                                variados e também fornecemos orientações sobre o
                                assunto.
                            </span>
                        </div>
                    </div>
                    <div className="flex justify-center mt-5">
                        <Link href={`${route("coming-soon")}?feature=${encodeURIComponent("Candidatura")}`} className="inline-flex items-center rounded-full text-white font-bold bg-lf-blue px-[30px] py-[10px] uppercase hover:px-[40px] transition-all duration-500 ease-in-out">
                            Candidata-te
                        </Link>
                    </div>
                </section>

                <section className="bg-primary p-20">
                    <div className="grid grid-cols-2">
                        <div className="flex justify-center">
                            <div className="flex flex-col items-center w-auto justify-center">
                                <span className="uppercase text-6xl text-white font-black">
                                    Os nossos
                                </span>
                                <span className="mt-2 uppercase text-6xl text-accent font-black">
                                    Números
                                </span>
                            </div>
                        </div>
                        <div className="flex justify-start">
                            <div className="flex gap-8">
                                <div className="flex flex-col gap-2">
                                    <StatsContainer
                                        img="img/about/person.svg"
                                        firstText="80"
                                        secondText="Consultores"
                                        thirdText="Em todo o país"
                                    />

                                    <StatsContainer
                                        img="img/about/graph.svg"
                                        firstText="833M"
                                        secondText="Clientes"
                                        thirdText="Em Portugal"
                                    />
                                </div>
                                <div className="flex flex-col gap-2">
                                    <StatsContainer
                                        img="img/about/document.svg"
                                        firstText="+60"
                                        secondText="Novos seguros"
                                        thirdText="Por mês"
                                    />

                                    <StatsContainer
                                        lefText="Até"
                                        firstText="60%"
                                        secondText="Redução<br>de Preço"
                                        thirdText="Comparado a<br>outros bancos"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <section className="p-20">
                    <div className="grid grid-cols-2">
                        <div className="flex justify-center">
                            <img width="400" src="img/about/faq.svg"></img>
                        </div>
                        <div className="ml-10 flex justify-start">
                            <div className="flex flex-col gap-10">
                                <FaqEntry
                                    title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?"
                                    description="A Real Vida Seguros atualmente garante a ITP a 60% e é a única<br>companhia que dá capital aos herdeiros legais em caso de morte por<br> acidente ou se forem menores."
                                />
                                <FaqEntry title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?" />
                                <FaqEntry title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?" />{" "}
                                <FaqEntry title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?" />
                            </div>
                        </div>
                    </div>
                </section>
            </div>
            <GuestFooter />
        </>
    );
}

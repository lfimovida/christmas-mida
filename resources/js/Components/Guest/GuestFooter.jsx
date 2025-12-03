import { Link } from "@inertiajs/react";
import { FaPhone } from "react-icons/fa6";
import { IoIosMail } from "react-icons/io";
import { FaLocationDot } from "react-icons/fa6";
import { FaFacebook } from "react-icons/fa";
import { FaWhatsapp } from "react-icons/fa";
import { FaInstagram } from "react-icons/fa";
import { FaLinkedinIn } from "react-icons/fa";

export default function GuestFooter() {
    return (
        <footer className="bg-neutral-900 py-6 sm:py-8 md:py-10 text-white px-4 sm:px-6 md:px-8 lg:px-12">
            <div className="flex flex-col space-y-6 sm:space-y-8">
                {/* Contact Information */}
                <div className="flex flex-col md:flex-row md:justify-between md:items-start gap-4 sm:gap-6 md:gap-8">
                    {/* Email */}
                    <a
                        href="mailto:geral@lfimovida.pt"
                        className="flex space-x-2 items-center hover:opacity-80 transition-opacity"
                    >
                        <IoIosMail className="w-5 h-5 sm:w-6 sm:h-6 flex-shrink-0 text-accent" />
                        <span className="font-medium text-sm sm:text-base">geral@lfimovida.pt</span>
                    </a>

                    {/* Address */}
                    <a
                        href="https://www.google.com/maps/search/?api=1&query=Regia-Douro+Park,+Vila+Real,+Portugal,+5000-033"
                        target="_blank"
                        rel="noopener noreferrer"
                        className="flex space-x-2 items-start hover:opacity-80 transition-opacity"
                    >
                        <FaLocationDot className="w-5 h-5 sm:w-6 sm:h-6 flex-shrink-0 mt-0.5 text-accent" />
                        <span className="font-medium text-sm sm:text-base leading-relaxed text-left">
                            Regia Douro Park - Parque de Ciência e Tecnologia,<br />
                            Edifício Incubadora, Sala Cowork,<br />
                            5000 - 033 Andrães
                        </span>
                    </a>
                </div>

                {/* Social Media and Navigation */}
                <div className="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4 sm:gap-6 border-t border-white/20 pt-4 sm:pt-6">
                    {/* Social Media Icons */}
                    <div className="flex space-x-3 sm:space-x-4 items-center justify-center sm:justify-start">
                        <a
                            href="https://web.facebook.com/seguroslf"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="bg-white rounded-full p-[3px] cursor-pointer hover:opacity-80 transition-opacity"
                            aria-label="Facebook"
                        >
                            <FaFacebook size={12} className="text-accent" />
                        </a>
                        <a
                            href="https://wa.me/351912653866"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="bg-white rounded-full p-[3px] cursor-pointer hover:opacity-80 transition-opacity"
                            aria-label="WhatsApp"
                        >
                            <FaWhatsapp size={12} className="text-accent" />
                        </a>
                        <a
                            href="https://www.instagram.com/lf_seguros_financiamentos/"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="bg-white rounded-full p-[3px] cursor-pointer hover:opacity-80 transition-opacity"
                            aria-label="Instagram"
                        >
                            <FaInstagram size={12} className="text-accent" />
                        </a>
                        <a
                            href="https://linkedin.com/company/lfsegurosefinanciamentos"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="bg-white rounded-full p-[3px] cursor-pointer hover:opacity-80 transition-opacity"
                            aria-label="LinkedIn"
                        >
                            <FaLinkedinIn size={12} className="text-accent" />
                        </a>
                    </div>

                    {/* Navigation Links */}
                    <div className="flex flex-wrap items-center justify-center sm:justify-end gap-2 sm:gap-3 text-xs sm:text-sm">
                        <Link
                            href={route("terms-of-use")}
                            className="font-medium text-white hover:underline cursor-pointer"
                        >
                            Condições gerais de utilização
                        </Link>
                        <span className="font-medium text-white hidden sm:inline">|</span>
                        <Link
                            href={route("privacy-policy")}
                            className="font-medium text-white hover:underline cursor-pointer"
                        >
                            Política de Privacidade
                        </Link>
                        <span className="font-medium text-white hidden sm:inline">|</span>
                        <Link
                            href={route("cookies")}
                            className="font-medium text-white hover:underline cursor-pointer"
                        >
                            Cookies
                        </Link>
                        <span className="font-medium text-white hidden sm:inline">|</span>
                        <a
                            href="https://www.livroreclamacoes.pt"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="font-medium text-white hover:underline cursor-pointer"
                        >
                            Livro de reclamações
                        </a>
                    </div>
                </div>
            </div>
        </footer>
    );
}

import { FaPhone } from "react-icons/fa6";
import { IoIosMail } from "react-icons/io";
import { FaLocationDot } from "react-icons/fa6";
import { FaFacebook } from "react-icons/fa";
import { FaWhatsapp } from "react-icons/fa";
import { FaInstagram } from "react-icons/fa";
import { FaLinkedinIn } from "react-icons/fa";
import { Link } from "@inertiajs/react";

export default function GuestFooter() {
    return (
        <footer className="bg-neutral-900 py-6 sm:py-8 md:py-10 text-white px-4 sm:px-6 md:px-8 lg:px-12">
            <div className="flex flex-col space-y-6 sm:space-y-8">
                {/* Contact Information */}
                <div className="flex flex-col md:flex-row md:justify-between md:items-start gap-4 sm:gap-6 md:gap-8">
                    {/* Email */}
                    <div className="flex space-x-2 items-center">
                        <IoIosMail className="w-5 h-5 sm:w-6 sm:h-6 flex-shrink-0" />
                        <span className="font-medium text-sm sm:text-base">geral@lfimovida.pt</span>
                    </div>

                    {/* Address */}
                    <div className="flex space-x-2 items-start">
                        <FaLocationDot className="w-5 h-5 sm:w-6 sm:h-6 flex-shrink-0 mt-0.5" />
                        <span className="font-medium text-sm sm:text-base leading-relaxed text-left">
                            Regia Douro Park - Parque de Ciência e Tecnologia,<br />
                            Edifício Incubadora, Sala Cowork,<br />
                            5000 - 033 Andrães
                        </span>
                    </div>
                </div>

                {/* Social Media and Navigation */}
                <div className="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4 sm:gap-6 border-t border-white/20 pt-4 sm:pt-6">
                    {/* Social Media Icons */}
                    <div className="flex space-x-3 sm:space-x-4 items-center justify-center sm:justify-start">
                        <FaFacebook size={18} className="cursor-pointer hover:opacity-80 transition-opacity" />
                        <div className="bg-white rounded-full p-[3px] cursor-pointer hover:opacity-80 transition-opacity">
                            <FaWhatsapp size={12} color="#00A4DF" />
                        </div>
                        <div className="bg-white rounded-full p-[3px] cursor-pointer hover:opacity-80 transition-opacity">
                            <FaInstagram size={12} color="#00A4DF" />
                        </div>
                        <div className="bg-white rounded-full p-[3px] cursor-pointer hover:opacity-80 transition-opacity">
                            <FaLinkedinIn size={12} color="#00A4DF" />
                        </div>
                    </div>

                    {/* Navigation Links */}
                    <div className="flex flex-wrap items-center justify-center sm:justify-end gap-2 sm:gap-3 text-xs sm:text-sm">
                        <span className="font-medium text-white hover:underline cursor-pointer">
                            Condições gerais de utilização
                        </span>
                        <span className="font-medium text-white hidden sm:inline">|</span>
                        <span className="font-medium text-white hover:underline cursor-pointer">
                            Política de Privacidade
                        </span>
                        <span className="font-medium text-white hidden sm:inline">|</span>
                        <span className="font-medium text-white hover:underline cursor-pointer">
                            Cookies
                        </span>
                    </div>
                </div>
            </div>
        </footer>
    );
}

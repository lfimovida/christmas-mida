import { FaPhone } from "react-icons/fa6";
import { IoIosMail } from "react-icons/io";
import { FaLocationDot } from "react-icons/fa6";
import { FaFacebook } from "react-icons/fa";
import { FaWhatsapp } from "react-icons/fa";
import { FaInstagram } from "react-icons/fa";
import { FaLinkedinIn } from "react-icons/fa";

export default function GuestFooter() {
    return (
        <footer className="bg-lf-blue py-4 text-white">
            <div className="flex flex-col items-center space-y-1">
                <div className="flex items-center space-x-10">
                    <div className="flex space-x-1 items-center ">
                        <FaPhone />
                        <span className="font-medium">
                            912&nbsp;653&nbsp;866
                        </span>
                    </div>
                    <div className="flex space-x-1 items-center">
                        <IoIosMail />
                        <span className="font-medium">geral@lfimovida.pt</span>
                    </div>
                    <div className="flex space-x-1 items-center text-white">
                        <FaLocationDot />
                        <span className="font-medium">
                            Região Douro Part - Parque de Ciência e Tecnologia, Edifício Incubadora, Sala Cowork, 5000 - 033 Andrães
                        </span>
                    </div>

                    <div className="flex space-x-2 items-center text-white">
                        <FaFacebook size={18} />
                        <div className="bg-white rounded-full p-[3px]">
                            <FaWhatsapp size={12} color="#00A4DF" />
                        </div>
                        <div className="bg-white rounded-full p-[3px]">
                            <FaInstagram size={12} color="#00A4DF" />
                        </div>
                        <div className="bg-white rounded-full p-[3px]">
                            <FaLinkedinIn size={12} color="#00A4DF" />
                        </div>
                    </div>
                </div>

                <div className="flex items-center space-x-1">
                    <span className="font-medium text-white hover:underline cursor-grab">
                        Condições gerais de utilização
                    </span>
                    <span className="font-medium text-white">|</span>
                    <span className="font-medium hover:underline cursor-grab">
                        Política de Privacidade
                    </span>
                    <span className="font-medium text-white">|</span>
                    <span className="font-medium hover:underline cursor-grab">
                        Cookies
                    </span>
                </div>
            </div>
        </footer>
    );
}

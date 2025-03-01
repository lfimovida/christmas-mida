import SearchInput from "./SearchInput";
import { FaCaretDown } from "react-icons/fa";

export default function PaymentsConsultant() {
    return (
        <> 
            <div className="w-4/12 relative">
                <SearchInput placeholder={'Procure uma pessoa ou número interno'}></SearchInput>
            </div>
            <br/>
            <p className="text-lf-orange mb-4">SELECIONAR</p>
            <p className="text-lf-blue font-bold text-6xl flex">
                <b>GRUPO</b>
            </p>
            <br/>
            <p>
                <b className="p-4 cursor-pointer text-white font-bold text-lg bg-lf-orange rounded-lg mr-4">INTERNOS</b>
                <b className="p-4 cursor-pointer text-lf-blue font-bold text-lg bg-white rounded-lg mr-4">C</b>
                <b className="p-4 cursor-pointer text-lf-blue font-bold text-lg bg-white rounded-lg mr-4">DE</b>
                <b className="p-4 cursor-pointer text-lf-blue font-bold text-lg bg-white rounded-lg mr-4">DDJ</b>
                <b className="p-4 cursor-pointer text-lf-blue font-bold text-lg bg-white rounded-lg mr-4">CN</b>
                <b className="p-4 cursor-pointer text-lf-blue font-bold text-lg bg-white rounded-lg mr-4">DO</b>
                <b className="p-4 cursor-pointer text-lf-blue font-bold text-lg bg-white rounded-lg mr-4">DA</b>
                <b className="p-4 cursor-pointer text-lf-blue font-bold text-lg bg-white rounded-lg mr-4">DF</b>
            </p>
            <br/>
            <br/>
            <p className="text-lf-orange mb-4">SELECIONAR PESSOAS DE</p>
            <p className="text-lf-blue font-bold text-6xl flex">
                <b>INTERNOS</b>
            </p>
            <br/>
            <div className="grid grid-cols-3">
                <div className="pr-4 pb-4">
                    <div className="bg-white p-4 rounded-lg pl-20 relative">
                        <div className="bg-lf-orange rounded-full p-6 absolute left-4"></div>
                        <b>Francisco Barbosa</b><br/>
                        CEO
                    </div>
                </div>
                <div className="pr-4 pb-4">
                    <div className="bg-white p-4 rounded-lg pl-20 relative">
                        <div className="bg-lf-orange rounded-full p-6 absolute left-4"></div>
                        <b>Francisco Barbosa</b><br/>
                        CEO
                    </div>
                </div>
                <div className="pr-4 pb-4">
                    <div className="bg-white p-4 rounded-lg pl-20 relative">
                        <div className="bg-lf-orange rounded-full p-6 absolute left-4"></div>
                        <b>Francisco Barbosa</b><br/>
                        CEO
                    </div>
                </div>
                <div className="pr-4 pb-4">
                    <div className="bg-white p-4 rounded-lg pl-20 relative">
                        <div className="bg-lf-orange rounded-full p-6 absolute left-4"></div>
                        <b>Francisco Barbosa</b><br/>
                        CEO
                    </div>
                </div>
                <div className="pr-4 pb-4">
                    <div className="bg-white p-4 rounded-lg pl-20 relative">
                        <div className="bg-lf-orange rounded-full p-6 absolute left-4"></div>
                        <b>Francisco Barbosa</b><br/>
                        CEO
                    </div>
                </div>
                <div className="pr-4 pb-4">
                    <div className="bg-white p-4 rounded-lg pl-20 relative">
                        <div className="bg-lf-orange rounded-full p-6 absolute left-4"></div>
                        <b>Francisco Barbosa</b><br/>
                        CEO
                    </div>
                </div>
            </div>
        </>
    );
}

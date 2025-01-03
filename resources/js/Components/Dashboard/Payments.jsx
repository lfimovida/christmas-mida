import React from "react";
import CardObjective from "@/Components/Dashboard/CardObjective";
import { IoCaretDownOutline, IoCaretUpOutline } from "react-icons/io5";
import RankingTeam from "./RankingTeam";
import CampanhaSelect from "./CampanhaSelect";
import PolicyStatusCounter from "./PolicyStatusCounter";
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import WeeklyDoughnutChart from "../WeeklyDoughnutChart";
import { Doughnut } from "react-chartjs-2";

export default function PaymentsDashboard({ resultados }) {
    const lucros = {
        labels: ["MAR", "ABR", "MAI"],
        values: [12987, -1987, 12987],
        valueMax: 14000,
        colors: {
            titleColor: "#222",
            primary: "#00a4df",
            secondary: "#F9F9F9",
            red: "#FF0000",
        },
    };

    return (
        <section className="flex">
            <div
                className={
                    "w-1/4 justify-between flex flex-col text-center pr-4"
                }
            >
                <div className={"bg-white p-4"}>
                    <p className="text-lf-blue text-lg font-bold">
                        <b>Total de Gastos</b>
                    </p>
                    <p className="text-black text-lg m-2">146 321.79€</p>
                    <p className="text-green-600 text-xs">
                        <IoCaretUpOutline className="absolute" /> 30% vs mês
                        passado
                    </p>
                </div>
                <div className={"bg-white p-4 mt-4"}>
                    <p className="text-lf-blue text-lg font-bold">
                        <b>Último mês</b>
                    </p>
                    <p className="text-black text-lg m-2">196 321.79€</p>
                    <p className="text-red-600 text-xs">
                        <IoCaretDownOutline className="absolute" /> 30% vs mês
                        passado
                    </p>
                </div>
                <div className={"bg-white p-4 mt-4"}>
                    <p className="text-lf-blue text-lg font-bold">
                        <b>Objetivo Mensal</b>
                    </p>
                    <p className="text-black text-lg m-2">196 321.79€</p>
                    <p className="text-green-600 text-xs">
                        <IoCaretUpOutline className="absolute" /> 30% vs mês
                        passado
                    </p>
                </div>
            </div>
            <div className={"w-full bg-white p-6"}>
                <div className="flex">
                    <div className={"w-1/2 pr-4"}>
                        <div className="text-lf-blue font-black text-xl">
                            Pagamentos Grupo Interno
                        </div>
                        <div className="mt-5 mb-8 grid grid-cols-3 gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={8}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={0}
                                plusHyperLinkRoute={route("policies")}
                                Icon={<MdCancel size="20" color="#FF0000" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={12}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                        <div className="text-lf-blue font-black text-xl">
                            Pagamentos de Comissões
                        </div>
                        <div className="mt-5 mb-8 grid grid-cols-3 gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={32}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={0}
                                plusHyperLinkRoute={route("policies")}
                                Icon={<MdCancel size="20" color="#FF0000" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={12}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                        <div className="text-lf-blue font-black text-xl">
                            Pagamentos de Carteiras
                        </div>
                        <div className="mt-5 mb-8 grid grid-cols-3 gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={32}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={0}
                                plusHyperLinkRoute={route("policies")}
                                Icon={<MdCancel size="20" color="#FF0000" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={12}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                    </div>
                    <div className={"w-1/2 pl-4"}>
                        <div className="flex justify-between">
                            <span className="text-lf-blue font-black text-xl">
                                Vouchers Entregues
                            </span>
                            <CampanhaSelect />
                        </div>
                        <div
                            className="h-56 mt-4 pr-2 overflow-y-scroll"
                            style={{
                                scrollbarColor: "rgb(0 164 223) #FFF",
                                scrollbarWidth: "thin",
                            }}
                        >
                            <RankingTeam
                                itens={[
                                    {
                                        name: "Person 1",
                                        email: "mail1@mail.com",
                                        percent: "46%",
                                    },
                                    {
                                        name: "Person 2",
                                        email: "mail2@mail.com",
                                        percent: "26%",
                                    },
                                    {
                                        name: "Person 3",
                                        email: "mail3@mail.com",
                                        percent: "36%",
                                    },
                                    {
                                        name: "Person 4",
                                        email: "mail4@mail.com",
                                        percent: "16%",
                                    },
                                    {
                                        name: "Person 5",
                                        email: "mail5@mail.com",
                                        percent: "6%",
                                    },
                                    {
                                        name: "Person 6",
                                        email: "mail5@mail.com",
                                        percent: "26%",
                                    },
                                ]}
                            />
                        </div>

                        <div className="text-lf-blue mb-4 mt-4 font-black text-xl">
                            Lucros e Prejuízos
                        </div>
                        <div
                            style={{
                                display: "flex",
                                justifyContent: "space-around",
                            }}
                        >
                            {lucros.values.map((value, index) => (
                                <div
                                    key={index}
                                    style={{ textAlign: "center", width: 80 }}
                                >
                                    <p className="mb-2 text-xs">
                                        {lucros.labels[index]}{" "}
                                    </p>
                                    <Doughnut
                                        data={{
                                            datasets: [
                                                {
                                                    data: [
                                                        value,
                                                        value - lucros.valueMax,
                                                    ], // Totaliza 10 para facilitar o visual
                                                    backgroundColor: [
                                                        value > 0
                                                            ? lucros.colors
                                                                  .primary
                                                            : lucros.colors.red,
                                                        lucros.colors.secondary,
                                                    ],
                                                    borderWidth: 0,
                                                },
                                            ],
                                        }}
                                        options={{
                                            cutout: "80%",
                                            plugins: {
                                                tooltip: { enabled: false },
                                                legend: { display: false },
                                            },
                                        }}
                                    />
                                    <div
                                        style={{
                                            position: "relative",
                                            top: "-55px",
                                            fontSize: ".8rem",
                                            fontWeight: "bold",
                                            color:
                                                value > 0
                                                    ? lucros.colors.primary
                                                    : lucros.colors.red,
                                        }}
                                    >
                                        {(value > 9 ? "+" : "-") + value}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
                {/* Navegar por Objetivo */}
                <div className="w-full pt-4">
                    <div className="text-lf-blue mb-6 font-black text-xl">
                        Navegar por objetivo
                    </div>
                    <div className="relative flex items-center bg-lf-light-blue rounded-3xl h-36 pl-5 space-x-4">
                        <span className="text-sm text-lf-blue">{`<< Mais`}</span>
                        <div className="flex space-x-2">
                            <CardObjective
                                title="Canlendário"
                                route={route("homepage")}
                            />
                            <CardObjective
                                title="Documentos"
                                route={route("homepage")}
                            />
                            <CardObjective
                                title="Pagamentos"
                                route={route("homepage")}
                            />
                            <CardObjective
                                title="Vouchers"
                                route={route("homepage")}
                            />
                            <CardObjective
                                title="Carteiras"
                                route={route("homepage")}
                            />
                            <CardObjective
                                title="Avaliar"
                                route={route("homepage")}
                            />
                            <CardObjective
                                title="Efetuar Pagamentos"
                                route={route("homepage")}
                            />
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}

import { useEffect, useRef, useState } from "react";

import TextInput from "@/Components/TextInput";
import NumberInput from "@/Components/NumberInput";
import Checkbox from "@/Components/Checkbox";
import NifInput from "@/Components/NifInput";
import { validateNIF } from "@/Utils/nifValidation";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import HouseholdInput from "./HouseholdInput";
import InputError from "../InputError";
import SimulatorHealthResultRVS from "./SimulatorHealthResultRVS";
import Loader from "../Loader";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";
import SimulatorResultError from "./SimulatorResultError";
import { resultsSlotState } from "@/lib/simulatorResultsSlot";
import MonetaryInput from "../MonetaryInput";
import { handleToast } from "@/Components/toast";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";

export default function SimulatorHealthRVS({ familyRelationships, isPublic = false }) {
    const [loading, setLoading] = useState(false);
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [simulationFailed, setSimulationFailed] = useState(false);

    // LF-100172 — results slot. While the API runs the slot holds a skeleton of
    // the result's size and the page scrolls ONCE to its top (on the click);
    // the cards then swap into the same place, so nothing moves afterwards.
    const resultsRef = useRef(null);
    const resultsSlot = resultsSlotState({ loading, failed: simulationFailed, isResult, resultData });
    useEffect(() => {
        if (resultsSlot === "loading" && resultsRef.current) {
            resultsRef.current.scrollIntoView({ behavior: "smooth", block: "start" });
        }
    }, [resultsSlot]);
    const [householdSelected, setHouseholdSelected] = useState(false);
    const [hasPolicyholder, setHasPolicyholder] = useState(false);
    const [householdInputs, setHouseholdInputs] = useState([{ id: 0 }]);
    const [nextId, setNextId] = useState(1);
    const [errors, setErrors] = useState({
        generic: "",
        genericHouseHolderError: "",
        policyHolderAge: "",
        houseHolders: [],
    });

    const handleAdd = () => {
        setHouseholdInputs((prev) => [...prev, { id: nextId }]);
        setNextId((prev) => prev + 1);
    };

    const handleRemove = (idToRemove) => {
        setHouseholdInputs((prev) =>
            prev.filter((item) => item.id !== idToRemove)
        );
    };

    const [formData, setFormData] = useState({
        policyHolderNIF: "",
        policyHolderNIFIsForeign: false,
        policyHolderAge: "",
        amount: "",
        houseHolders: [],
        email: "",
        phone: "",
        // Never pre-checked — see MarketingConsentCheckbox.
        marketing_consent: false,
    });

    const handleInputChange = (e) => {
        const { name, value } = e.target;

        setFormData((prevData) => ({
            ...prevData,
            [name]: value,
        }));
    };

    const handleHouseholdChange = (index, data) => {
        setFormData((prev) => {
            const updated = [...prev.houseHolders];
            if (data) {
                updated[index] = { ...data };
            } else {
                updated.splice(index, 1);
            }

            return { ...prev, houseHolders: updated };
        });
    };

    const validateForm = () => {
        const newErrors = {
            policyHolderAge: "",
            houseHolders: [],
        };
        let isValid = true;
        if (!hasPolicyholder && !householdSelected) {
            newErrors.generic = "Seleccione uma das opções";
            isValid = false;
        }

        // Policyholder validation
        if (hasPolicyholder) {
            const age = parseInt(formData.policyHolderAge);
            if (!formData.policyHolderAge) {
                newErrors.policyHolderAge = "Indique a idade do tomador";
                isValid = false;
            } else if (isNaN(age) || age < 18 || age > 66) {
                newErrors.policyHolderAge =
                    "Limite de idade entre os 18 e os 66 anos";
                isValid = false;
            }
        }

        if (householdSelected) {
            formData.houseHolders.forEach((item, index) => {
                const entryErrors = {};
                if (!item.age) {
                    entryErrors.age = "Introduza a idade";
                    isValid = false;
                } else if (parseInt(item.age) < 16 && item.relationship === 2) {
                    entryErrors.age =
                        "Idade do cônjuge deve ser igual ou superior a 16 anos";
                    isValid = false;
                }
                if (!item.relationship) {
                    entryErrors.relationship = "Selecione o grau de parentesco";
                    isValid = false;
                }

                newErrors.houseHolders[index] = entryErrors;
            });
        }

        setErrors(newErrors);
        return isValid;
    };
    return (
        <>
            {loading && <Loader></Loader>}
            <GuestLayout title="Simulador Saúde">
                <div className="pt-16 sm:pt-20 md:pt-12 px-4 md:px-8 lg:px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                SIMULADOR SAÚDE
                            </span>
                        </div>
                    </section>

                    {isPublic ? (
                        <div className="mb-8 space-y-4">
                            <div className="flex flex-col md:flex-row gap-4">
                                <div className="flex-1">
                                    <NifInput
                                        name="policyHolderNIF"
                                        title="NIF do Tomador"
                                        className={`bg-white text-primary p-4`}
                                        value={formData.policyHolderNIF}
                                        onChange={handleInputChange}
                                        isForeign={formData.policyHolderNIFIsForeign}
                                        onForeignChange={(v) => setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v }))}
                                        optional
                                        noUppercase={true}
                                    />
                                </div>
                                <div className="flex-1">
                                    <TextInput
                                        name="email"
                                        title="Email"
                                        className={`bg-white text-primary p-4`}
                                        value={formData.email}
                                        onChange={handleInputChange}
                                        type="email"
                                        required
                                        noUppercase={true}
                                    />
                                </div>
                                <div className="flex-1">
                                    <TextInput
                                        name="phone"
                                        title="Telefone"
                                        className={`bg-white text-primary p-4`}
                                        value={formData.phone}
                                        onChange={handleInputChange}
                                        type="tel"
                                        required
                                        noUppercase={true}
                                    />
                                </div>
                            </div>
                            <MarketingConsentCheckbox
                                checked={formData.marketing_consent}
                                onChange={(value) => setFormData(prev => ({ ...prev, marketing_consent: value }))}
                            />
                        </div>
                    ) : (
                        <div className="w-full md:w-1/5">
                            <NifInput
                                name="policyHolderNIF"
                                title="NIF do Tomador"
                                className={`bg-white text-primary p-4 mb-10`}
                                value={formData.policyHolderNIF}
                                onChange={handleInputChange}
                                isForeign={formData.policyHolderNIFIsForeign}
                                onForeignChange={(v) => setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v }))}
                                optional
                                noUppercase={true}
                            />
                        </div>
                    )}

                    <div className="w-full p-4 md:p-8 mb-6 md:mb-8 bg-white rounded-3xl">
                        <div className="p-2 md:p-4 pb-2 text-primary">
                            {errors.generic && (
                                <InputError
                                    className="mb-5"
                                    message={errors.generic}
                                />
                            )}
                            <div>
                                <Checkbox
                                    className="bg-gray-100 p-3 checked:bg-primary"
                                    onClick={() => {
                                        if (hasPolicyholder) {
                                            setFormData((prev) => ({
                                                ...prev,
                                                policyHolderAge: "",
                                            }));
                                        }
                                        setHasPolicyholder(!hasPolicyholder);
                                    }}
                                ></Checkbox>
                                <span className="p-4">
                                    Este seguro é para si?
                                </span>
                            </div>

                            {hasPolicyholder && (
                                <div className="p-2 md:p-4 w-full md:w-1/4 rounded-3xl">
                                    <NumberInput
                                        name="policyHolderAge"
                                        className={`text-center font-semibold bg-gray-100 text-primary p-4 placeholder:text-primary placeholder:font-light`}
                                        placeholder={"Idade"}
                                        value={formData.policyHolderAge}
                                        onChange={handleInputChange}
                                        errorMessage={errors.policyHolderAge}
                                        errorPositionBottom
                                    ></NumberInput>
                                </div>
                            )}
                        </div>
                        <div className="p-2 md:p-4 mt-2 pb-2 text-primary">
                            <div className="flex items-center cursor-pointer" onClick={() => {
                                if (!householdSelected) {
                                    setHouseholdInputs([{ id: 0 }]);
                                    setNextId(1);
                                }

                                setHouseholdSelected(
                                    !householdSelected
                                );
                            }}>
                                <Checkbox
                                    className="bg-gray-100 p-3 checked:bg-lf-blue flex-shrink-0"
                                    checked={householdSelected}
                                    onChange={() => {
                                        if (!householdSelected) {
                                            setHouseholdInputs([{ id: 0 }]);
                                            setNextId(1);
                                        }

                                        setHouseholdSelected(
                                            !householdSelected
                                        );
                                    }}
                                ></Checkbox>
                                <span className="p-2 md:p-4 flex-1">
                                    Adicione o seu agregado familiar e beneficie
                                    de descontos
                                </span>
                            </div>
                        </div>

                        {householdSelected &&
                            householdInputs.map((_, index) => (
                                <HouseholdInput
                                    key={index}
                                    index={index}
                                    familyRelationships={familyRelationships}
                                    onChange={handleHouseholdChange}
                                    showAddButton={
                                        index === householdInputs.length - 1
                                    }
                                    showSubButton={
                                        index === householdInputs.length - 1 &&
                                        index !== 0
                                    }
                                    onAddClicked={handleAdd}
                                    onSubClicked={() => handleRemove(index)}
                                    errors={errors.houseHolders[index]}
                                />
                            ))}

                        {(householdSelected || hasPolicyholder) && !isPublic && (
                            <div className="mt-6 pb-2 text-primary">
                                <div>
                                    <span className="p-4">
                                        Quanto quer pagar por mês?
                                    </span>
                                </div>

                                <div className="p-2 md:p-4 w-full md:w-1/3 rounded-3xl">
                                    <MonetaryInput
                                        name="amount"
                                        value={formData.amount}
                                        onChange={handleInputChange}
                                        className={` font-semibold bg-gray-100 text-primary p-2 placeholder:text-primary placeholder:font-light w-full md:w-1/2`}
                                    />
                                </div>
                            </div>
                        )}
                    </div>

                    <div className="w-full pb-6 md:pb-8 text-center px-4">
                        <Button
                            onClick={async () => {
                                // Validate email and phone for public simulators
                                if (isPublic) {
                                    if (!formData.email || !formData.phone) {
                                        handleToast({
                                            type: 'warning',
                                            message: 'Campos obrigatórios',
                                            description: 'Por favor, preencha o email e telefone.'
                                        });
                                        setIsResult(false);
                                        return;
                                    }
                                }
                                
                                // Validate NIF format if provided - optional field
                                const nifError = validateNIF(formData.policyHolderNIF, formData.policyHolderNIFIsForeign, true);
                                if (nifError) {
                                    handleToast({
                                        type: 'warning',
                                        message: 'NIF inválido',
                                        description: nifError
                                    });
                                    setIsResult(false);
                                    return;
                                }
                                
                                const isValid = validateForm();
                                if (!isValid) {
                                    setIsResult(false);
                                } else {
                                    setSimulationFailed(false);
                                    setLoading(true);
                                    console.log(formData);

                                    try {
                                        const routeName = isPublic ? "simulate-health-rvs-public" : "simulate-health-rvs";
                                        // For public version, set amount to 0 if not provided
                                        const submitData = isPublic 
                                            ? { ...formData, amount: formData.amount || "0" }
                                            : formData;
                                        
                                        const response = await fetchWithCsrfRetry(
                                            route(routeName),
                                            {
                                                method: "POST",
                                                headers: {
                                                    "Content-Type": "application/json",
                                                },
                                                body: JSON.stringify(submitData),
                                            },
                                            {
                                                onRetry: () => {
                                                    handleToast({
                                                        type: 'info',
                                                        message: 'A renovar sessão...',
                                                        description: 'A tentar novamente com um novo token de segurança.'
                                                    });
                                                },
                                                onRetryFailed: () => {
                                                    handleToast({
                                                        type: 'warning',
                                                        message: 'Sessão expirada',
                                                        description: 'A recarregar a página para renovar a sessão...'
                                                    });
                                                    setTimeout(() => window.location.reload(), 1500);
                                                }
                                            }
                                        );

                                        const result = await response.json();

                                        if (!response.ok || (result.success === false)) {
                                            setLoading(false);
                                            const errorMessage = result.error || `Error: ${response.statusText}`;
                                            handleToast({
                                                type: 'error',
                                                message: 'Erro na simulação',
                                                description: errorMessage
                                            });
                                            setIsResult(false);
                                            setSimulationFailed(true);
                                            return;
                                        }

                                        // Handle response structure - check if data is nested
                                        const resultData = result.data || result;
                                        
                                        // Calculate number of people
                                        let numberOfPeople = 0;
                                        if (hasPolicyholder && formData.policyHolderAge) {
                                            numberOfPeople = 1;
                                        }
                                        numberOfPeople += formData.houseHolders.filter(h => h.age && h.relationship).length;
                                        
                                        // Store number of people, simulation_id and public token in result data
                                        // (LF-100143: the contact-preference call authenticates with the token).
                                        resultData.numberOfPeople = numberOfPeople;
                                        resultData.simulation_id = result.simulation_id || null;
                                        resultData.simulation_token = result.simulation_token || null;
                                        
                                        setResultData(resultData);
                                        setIsResult(true);
                                        console.log(
                                            "Form submitted successfully",
                                            result
                                        );

                                        // Update URL for Google Analytics tracking (public simulator only)
                                        if (isPublic) {
                                            window.history.pushState({}, '', '/simulacao-concluida-saude-rvs');
                                        }

                                        // Track conversion for public simulator
                                        if (isPublic && typeof window.gtag_report_conversion === 'function') {
                                            window.gtag_report_conversion();
                                        }
                                        
                                    } catch (error) {
                                        setLoading(false);
                                        console.error("Simulation error:", error);
                                        handleToast({
                                            type: 'error',
                                            message: 'Erro ao enviar simulação',
                                            description: error.message
                                        });
                                        setIsResult(false);
                                        setSimulationFailed(true);
                                    }

                                    setLoading(false);
                                }
                            }}
                            className="bg-accent hover:bg-lf-blue text-white p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                        >
                            Simular
                        </Button>
                    </div>
                </div>
                <div ref={resultsRef}>
                {resultsSlot === "loading" && <SimulatorResultSkeleton />}
                {resultsSlot === "error" && <SimulatorResultError />}
                {resultsSlot === "results" && <SimulatorHealthResultRVS data={resultData} simulationToken={resultData.simulation_token} isPublic={isPublic} onNewSimulation={() => {
                    // Restore original URL for Google Analytics tracking (public simulator only)
                    if (isPublic) {
                        window.history.pushState({}, '', '/simular/saude-rvs');
                    }
                }} />}
                </div>
            </GuestLayout>
        </>
    );
}


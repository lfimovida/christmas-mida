import { useEffect, useRef, useState } from "react";

import NumberInput from "@/Components/NumberInput";
import Checkbox from "@/Components/Checkbox";
import NifInput from "@/Components/NifInput";
import PublicNifInput from "@/Components/Simulator/PublicNifInput";
import { validateNIF } from "@/Utils/nifValidation";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import HouseholdInput from "./HouseholdInput";
import InputError from "../InputError";
import SimulatorHealthResult from "./SimulatorHealthResult";
import Loader from "../Loader";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";
import SimulatorResultError from "./SimulatorResultError";
import { resultsSlotState } from "@/lib/simulatorResultsSlot";
import MonetaryInput from "../MonetaryInput";
import { handleToast } from "@/Components/toast";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";
import { validateHealthForm, householdWithoutRow, clearedHousehold } from "@/lib/healthFormRules";
import { simulatorFailureContact } from "@/lib/simulatorFailureContact";
import { withHoneypot } from "@/lib/publicHoneypot";
import { pushUrlKeepingPage } from "@/lib/historyGuard";

export default function SimulatorHealth({ familyRelationships, isPublic = false, consultor = null }) {
    const [loading, setLoading] = useState(false);
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [simulationFailed, setSimulationFailed] = useState(false);
    const [simulationErrorMessage, setSimulationErrorMessage] = useState(null);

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

    // LF-1152 — «−» tira a linha do ESTADO e não só do ecrã: antes o
    // `formData.houseHolders[index]` ficava e seguia no pedido (422 sobre um
    // cônjuge que o visitante já não via). As linhas são indexadas por
    // posição (HouseholdInput chama onChange(index, …)), por isso remove-se
    // por índice nas duas listas — o filtro antigo por `id` nem sequer batia
    // com o índice que o botão passava depois de um remover+adicionar.
    const handleRemove = (index) => {
        setHouseholdInputs((prev) => prev.filter((_, i) => i !== index));
        setFormData((prev) => ({
            ...prev,
            houseHolders: householdWithoutRow(prev.houseHolders, index),
        }));
    };

    // LF-1152 — marcar/desmarcar «Adicione o seu agregado familiar». Desmarcar
    // esvazia `houseHolders`; marcar recomeça com uma linha em branco. (O
    // Checkbox e a linha que o envolve chamam isto os dois no mesmo clique, por
    // isso tudo aqui é idempotente para o mesmo `householdSelected`.)
    const toggleHousehold = () => {
        if (!householdSelected) {
            setHouseholdInputs([{ id: 0 }]);
            setNextId(1);
        }
        setFormData((prev) => ({ ...prev, houseHolders: clearedHousehold() }));
        setHouseholdSelected(!householdSelected);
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

    // LF-1152 — as regras vivem em @/lib/healthFormRules (com teste JS).
    const validateForm = () => {
        const { isValid, errors: newErrors } = validateHealthForm({
            hasPolicyholder,
            householdSelected,
            policyHolderAge: formData.policyHolderAge,
            houseHolders: formData.houseHolders,
        });
        setErrors(newErrors);
        return isValid;
    };
    return (
        <>
            {loading && <Loader></Loader>}
            <GuestLayout title="Simulador Saúde">
                <div className="pt-16 sm:pt-20 md:pt-12 px-4 md:px-8 lg:px-40">
                    {/* LF-100369 F2 — o título já é o <h1> do GuestLayout; o repetido saiu. */}

                    {isPublic ? (
                        // LF-100257 — o contacto (email/telefone + consentimento)
                        // saiu do formulário: aparece só na caixa «contacte-me»
                        // pós-resultados. Aqui fica só o NIF (opcional).
                        <div className="mb-8 space-y-4">
                            <div className="flex flex-col md:flex-row gap-4">
                                <div className="flex-1">
                                    <PublicNifInput
                                        value={formData.policyHolderNIF}
                                        onChange={handleInputChange}
                                        isForeign={formData.policyHolderNIFIsForeign}
                                        onForeignChange={(v) => setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v }))}
                                    />
                                </div>
                            </div>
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

                    <div className="w-full p-4 md:p-8 mb-6 md:mb-8 bg-white rounded-2xl">
                        <div className="p-2 md:p-4 pb-2 text-primary">
                            {errors.generic && (
                                <InputError
                                    className="mb-5"
                                    message={errors.generic}
                                />
                            )}
                            <label className="inline-flex items-center min-h-11 cursor-pointer">
                                <Checkbox
                                    className="bg-neutral-50 p-3 checked:bg-primary"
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
                            </label>

                            {hasPolicyholder && (
                                <div className="p-2 md:p-4 w-full md:w-1/4 rounded-2xl">
                                    <NumberInput
                                        name="policyHolderAge"
                                        className={`text-center font-semibold bg-neutral-50 text-primary p-4 placeholder:text-primary placeholder:font-light`}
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
                            {/* LF-100369 C2 — <label>: dá nome à caixa e o clique no
                                texto chega à caixa sem um segundo handler. */}
                            <label className="flex items-center cursor-pointer">
                                <Checkbox
                                    className="bg-neutral-50 p-3 checked:bg-primary flex-shrink-0"
                                    checked={householdSelected}
                                    onChange={toggleHousehold}
                                ></Checkbox>
                                <span className="p-2 md:p-4 flex-1">
                                    Adicione o seu agregado familiar e beneficie
                                    de descontos
                                </span>
                            </label>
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

                                <div className="p-2 md:p-4 w-full md:w-1/3 rounded-2xl">
                                    <MonetaryInput
                                        name="amount"
                                        value={formData.amount}
                                        onChange={(e) => setFormData((prev) => ({ ...prev, amount: e.target.value }))}
                                        className={` font-semibold bg-neutral-50 text-primary p-2 placeholder:text-primary placeholder:font-light w-full md:w-1/2`}
                                    />
                                </div>
                            </div>
                        )}
                    </div>

                    <div className="w-full pb-6 md:pb-8 text-center px-4">
                        <Button
                            onClick={async () => {
                                // LF-100257 — o quote público corre sem contacto;
                                // email/telefone/consentimento chegam depois, na
                                // caixa «contacte-me» (update-contact).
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
                                    setSimulationErrorMessage(null);
                                    setSimulationFailed(false);
                                    setLoading(true);

                                    try {
                                        const routeName = isPublic ? "simulate-health-public" : "simulate-health";
                                        // For public version, set amount to 0 if not provided
                                        const submitData = isPublic 
                                            ? { ...formData, amount: formData.amount || "0" }
                                            : formData;
                                        
                                        const response = await fetchWithCsrfRetry(
                                            route(routeName, consultor ? { consultor: consultor.slug } : {}), // LF-100313
                                            {
                                                method: "POST",
                                                headers: {
                                                    "Content-Type": "application/json",
                                                },
                                                body: JSON.stringify(withHoneypot(submitData, isPublic)),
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

                                        if (isPublic && response.ok && result.success === true && result.data === null) {
                                            setLoading(false);
                                            return;
                                        }

                                        if (!response.ok || (result.success === false)) {
                                            setLoading(false);
                                            const errorMessage = result.error || `Error: ${response.statusText}`;
                                            setSimulationErrorMessage(errorMessage);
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

                                        // Update URL for Google Analytics tracking (public simulator only)
                                        if (isPublic) {
                                            pushUrlKeepingPage('/simulacao-concluida-saude');
                                        }

                                        // Track conversion for public simulator
                                        if (isPublic && typeof window.gtag_report_conversion === 'function') {
                                            window.gtag_report_conversion();
                                        }
                                        
                                    } catch (error) {
                                        setLoading(false);
                                        console.error("Simulation error:", error?.message);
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
                            className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                        >
                            Simular
                        </Button>
                    </div>
                </div>
                <div ref={resultsRef}>
                {resultsSlot === "loading" && <SimulatorResultSkeleton />}
                {resultsSlot === "error" && <SimulatorResultError message={simulationErrorMessage || undefined} contact={simulatorFailureContact({ isPublic, consultor, aboutUrl: route("about") })} />}
                {resultsSlot === "results" && <SimulatorHealthResult data={resultData} simulationToken={resultData.simulation_token} isPublic={isPublic} onNewSimulation={() => {
                    // Restore original URL for Google Analytics tracking (public simulator only)
                    if (isPublic) {
                        pushUrlKeepingPage('/publico/simular/saude');
                    }
                }} />}
                </div>
            </GuestLayout>
        </>
    );
}

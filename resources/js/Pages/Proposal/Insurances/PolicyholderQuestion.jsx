import { useEffect } from "react";
import { useForm, router } from "@inertiajs/react";
import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import BackButton from "@/Components/BackButton";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";

const boolToDisplayValue = (val) => {
    if (val === true) return "Sim";
    if (val === false) return "Não";
    return "";
};

export default function PolicyholderQuestion({ auth, stepData, previousRoute }) {
    useEffect(() => {
        history.pushState(null, "", window.location.href);
        const handlePopState = () => {
            history.pushState(null, "", window.location.href);
        };
        window.addEventListener("popstate", handlePopState);
        return () => window.removeEventListener("popstate", handlePopState);
    }, []);

    const { data, setData, post, processing, errors } = useForm({
        is_first_insured: stepData?.is_first_insured ?? "",
    });

    const handleChange = (data) => {
        if (data == "Sim") {
            setData("is_first_insured", true);
        } else if (data == "Não") {
            setData("is_first_insured", false);
        } else {
            setData("is_first_insured", "");
        }
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.policyholder-question-post"));
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="A TUA CARTEIRA ESTÁ A AUMENTAR, PARABÉNS!"
        >
            <form onSubmit={submit}>
                <SingleSelectionInput
                    options={["Sim", "Não"]}
                    title="O tomador é a primeira pessoa segura?"
                    onChange={handleChange}
                    value={boolToDisplayValue(data.is_first_insured)}
                    errorMessage={
                        errors.is_first_insured && "Escolha uma das opções"
                    }
                />
                <p className="mt-2 text-xs text-neutral-600">
                    Responda "Sim" apenas se o tomador for uma pessoa singular que se vai segurar a si próprio. Caso contrário, responda "Não".
                </p>

                <div className="flex flex-wrap gap-2 mt-5">
                    <BackButton previousRoute={previousRoute} />
                    <SecondaryButton 
                        type="button" 
                        onClick={async (e) => {
                            e.preventDefault();
                            if (!isLocalStorageAvailable()) {
                                handleToast({
                                    message: 'O armazenamento local não está disponível. Não é possível guardar rascunhos.',
                                    type: 'error',
                                });
                                return;
                            }
                            
                            try {
                                await saveDraftFromSession(data, 'proposal.policyholder-question');
                                handleToast({
                                    message: 'Rascunho guardado localmente com sucesso!',
                                    type: 'success',
                                });
                            } catch (error) {
                                handleToast({
                                    message: 'Erro ao guardar rascunho: ' + error.message,
                                    type: 'error',
                                });
                            }
                        }}
                        disabled={processing}
                    >
                        Guardar Rascunho
                    </SecondaryButton>
                    <PrimaryButton disabled={processing} className="ml-2">
                        Seguinte
                    </PrimaryButton>
                </div>
            </form>
        </InsuranceProposalsLayout>
    );
}

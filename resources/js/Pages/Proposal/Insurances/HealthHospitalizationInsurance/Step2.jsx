import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import NotesInput from "@/Components/Proposals/NotesInput";
import MultipleSelectionInput from "@/Components/MultipleSelectionInput";
import BackButton from "@/Components/BackButton";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";
import { fillFormWithTestData } from "@/Utils/testDataFiller";

export default function HealthHospitalizationInsuranceStep2Form({
    auth,
    coverage_plan,
    coverages,
    stepData,
    previousRoute,
}) {
    const { data, setData, post, processing, errors } = useForm({
        selected_coverages: stepData?.selected_coverages || [],
        notes: stepData?.notes || "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.health-hospitalization-insurance-step-2-post"));
    };

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'healthHospitalizationStep2', {
            coverages: coverages
        }, data);
    };

    return (
        <InsuranceProposalsLayout 
            auth={auth} 
            formTitle={coverage_plan}
            onFillTestData={handleFillTestData}
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <MultipleSelectionInput
                        options={coverages}
                        title="Coberturas Contratadas"
                        value={data.selected_coverages}
                        onChange={(data) => setData("selected_coverages", data)}
                        errorMessage={
                            errors.selected_coverages &&
                            "Escolha uma das coberturas"
                        }
                        eloquent
                    />

                    <NotesInput value={data.notes} onChange={(data) => setData("notes", data)} />
                </div>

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
                                await saveDraftFromSession(data, 'proposal.health-hospitalization-insurance-step-2');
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

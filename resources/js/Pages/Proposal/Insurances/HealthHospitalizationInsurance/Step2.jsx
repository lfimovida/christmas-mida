import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import InputError from "@/Components/InputError";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";

export default function HealthHospitalizationInsuranceStep2Form({
    auth,
    coverage_plan,
    coverages,
}) {
    const { data, setData, post, processing, errors } = useForm({
        selected_coverages: [],
        notes: "",
    });

    const handleCoveragesChange = (e) => {
        const value = e.target.value;
        const isChecked = e.target.checked;


        let previousCoverages = [...data.selected_coverages];

        if (isChecked) {
            setData("selected_coverages", [...previousCoverages, value]);
        } else {
            const newCoverages = previousCoverages.filter(function(item) {
                return item !== value
            });
            setData("selected_coverages", newCoverages);
        }
    };

    const isCoverageChecked = (coverage) => {
        return data.coverages.includes(coverage);
    };

    const getCoveragePlanTitle = () => {
        return "Opções " + coverage_plan;
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.health-hospitalization-insurance-step-2-post"));
    };

    return (
        <InsuranceProposalsLayout auth={auth} formTitle={coverage_plan}>
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                {getCoveragePlanTitle()}
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.coverages && "Escolha uma das coberturas"
                            }
                        />

                        <div className="mt-2">
                            {coverages.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={isCoverageChecked(item)}
                                            value={item}
                                            onChange={handleCoveragesChange}
                                        />
                                        <span className="text-normal text-black">
                                            {item}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <TextInput
                        id="notes"
                        type="text"
                        name="notes"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="NOTAS (EX: DESCONTO APLICADO; MELHOR HORA PARA ENTRAR EM CONTACTO COM CLIENTE)"
                        onChange={(e) => setData("notes", e.target.value)}
                        errorMessage={
                            errors.notes && "Insira as notas em falta"
                        }
                    />
                </div>

                <Link
                    href={route(
                        "proposal.health-hospitalization-insurance-step-1"
                    )}
                >
                    <SecondaryButton>Anterior</SecondaryButton>
                </Link>

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}

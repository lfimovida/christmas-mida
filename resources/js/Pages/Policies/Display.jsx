import { useState, useEffect } from "react";
import PolicyDisplay from "@/Components/PolicyDisplay";
import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import SimpleDropdown from "@/Components/SimpleDropdown";

export default function PoliciesDisplay({
    auth,
    policies,
    all_statuses,
    months,
}) {
    const [filterStatus, setFilterStatus] = useState(0);
    const [selectedMonth, setSelectedMonth] = useState(null);
    const [visiblePolicies, setVisiblePolicies] = useState(policies);
    const [headerTitle, setHeaderTitle] = useState("Produção");
    const [headerSubtitle, setHeaderSubtitle] = useState(
        "Acede ao estado atual da sua produção."
    );

    const getMonthFromTimestamp = (timestamp) => {
        const date = new Date(timestamp); // Convert timestamp to Date object
        const month = date.getMonth() + 1; // getMonth() returns 0 for January, so add 1
        return month; // Return the numeric month
    };

    useEffect(() => {
        if (filterStatus) {
            const filteredPolicies = policies.filter(
                (policy) => policy.policy_status_id === filterStatus
            );
            setVisiblePolicies(filteredPolicies);

            if (filterStatus == 1) {
                setHeaderTitle("Apólices em vigor");
                setHeaderSubtitle("Acede às apólices que estão em vigor.");
            } else if (filterStatus == 2) {
                setHeaderTitle("Apólices Canceladas");
                setHeaderSubtitle(
                    "Acede ao estado atual das apólices canceladas."
                );
            } else if (
                filterStatus === 3 ||
                filterStatus === 4 ||
                filterStatus === 5
            ) {
                setHeaderTitle("Apólices Pendentes");
                setHeaderSubtitle(
                    "Acede ao estado atual das apólices pendentes"
                );
            } else if (filterStatus == 6) {
                setHeaderTitle("Apólices Rejeitadas");
                setHeaderSubtitle(
                    "Acede ao estado atual das apólices rejeitadas."
                );
            }
        } else {
            setVisiblePolicies(policies);
            setHeaderTitle("Produção");
            setHeaderSubtitle(
                "Acede ao estado atual da sua produção.");
        }
    }, [filterStatus]);

    useEffect(() => {
        if (selectedMonth) {
            const filteredPolicies = policies.filter((policy) => {
                const policy_month = getMonthFromTimestamp(
                    policy.register_date
                );
                policy.register_date === filterStatus;
                return policy_month === selectedMonth;
            });
            setVisiblePolicies(filteredPolicies);
        }
    }, [selectedMonth]);

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Apólices"
            title={headerTitle}
            subtitle={headerSubtitle}
        >
            <div className="flex justify-end gap-x-5">
                <SimpleDropdown
                    text="Estados"
                    options={all_statuses}
                    optionSelectCallback={(status) => setFilterStatus(status)}
                />

                <div className="flex justify-end gap-x-5">
                    <SimpleDropdown
                        text="Escolhe o mês"
                        options={months}
                        optionSelectCallback={(month) =>
                            setSelectedMonth(month)
                        }
                    />
                </div>
            </div>

            <div className="mt-5">
                <div className="py-8 lg:py-12 px-4 sm:px-8 lg:px-20 bg-white rounded-2xl rounded-tr-none">
                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 xl:grid-cols-8 gap-x-4 gap-y-10">
                        {visiblePolicies.map((policy, i) => (
                            <div key={i}>
                                <PolicyDisplay
                                    id={policy.policy_number}
                                    status={policy.policy_status_id}
                                />
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </GenericResponsibilityLayout>
    );
}

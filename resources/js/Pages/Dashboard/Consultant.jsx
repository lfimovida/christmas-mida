import PersonalDashboard from "@/Components/Dashboard/Personal";
import DashboardLayout from "@/Layouts/DashboardLayout";

export default function ConsultantDashboard({ auth }) {
    return (
        <DashboardLayout auth={auth}>
            <div className="flex justify-end">
                <div className="bg-white rounded-2xl py-3 px-10 flex justify-center rounded-br-none rounded-bl-none text-center text-lf-blue font-black uppercase">
                    Pessoal
                </div>
            </div>

            <PersonalDashboard />
        </DashboardLayout>
    );
}

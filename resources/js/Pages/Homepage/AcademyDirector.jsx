import PersonalDashboard from "@/Components/Dashboard/Personal";
import DashboardLayout from "@/Layouts/DashboardLayout";

export default function TeamDirectorDashboard({ auth }) {
    return (
        <DashboardLayout auth={auth}>
            <div className="flex justify-end">
                <div className="flex gap-2">
                    <div className="bg-white rounded-2xl py-3 px-10 flex justify-center rounded-br-none rounded-bl-none text-center text-neutral-800 font-black uppercase">
                        Equipa
                    </div>
                    <div className="bg-white rounded-2xl py-3 px-10 flex justify-center rounded-br-none rounded-bl-none text-center text-neutral-800 font-black uppercase">
                        Pessoal
                    </div>
                </div>
            </div>

            <PersonalDashboard />
        </DashboardLayout>
    );
}

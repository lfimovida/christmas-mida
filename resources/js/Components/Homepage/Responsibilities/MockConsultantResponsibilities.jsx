import { useState, useEffect } from "react";
import { router } from "@inertiajs/react";
import axios from "axios";
import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import SimulationsCard from "../ResponsibilityCards/Simulations";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import CalendarCard from "../ResponsibilityCards/Calendar";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import CreditCard from "../ResponsibilityCards/Credit";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

export default function MockConsultantResponsibilities() {
    const handleCardClick = (routeName) => {
        // For Formando users, mock mode is always enabled - just navigate
        router.visit(route(routeName));
    };

    return (
        <div className="w-full">
            {/* Mock Mode Info Banner */}
            <div className="bg-orange-100 border-2 border-orange-400 rounded-lg p-4 mb-6">
                <div className="flex items-center gap-2 mb-2">
                    <span className="text-2xl">⚠️</span>
                    <h3 className="text-lg font-black text-orange-800 uppercase">
                        Modo de Treino
                    </h3>
                </div>
                <p className="text-sm text-orange-700">
                    <strong>Dados não são reais.</strong> Todas as ações neste modo são simuladas e não afetarão dados reais do sistema.
                </p>
            </div>

            <ResponsibilityContainer isOpen>
                {(
                    <div onClick={() => handleCardClick('dashboard')}>
                        <DashboardCard invertColors />
                    </div>
                )}
                <SimulateCard invertColors forceInternal />
                <div onClick={() => handleCardClick('simulations.index')}>
                    <SimulationsCard invertColors />
                </div>
                <div onClick={() => handleCardClick('proposal.business-sector')}>
                    <EmitProposalsCard invertColors />
                </div>
                <div onClick={() => handleCardClick('proposal.review')}>
                    <ReviewProposalsCard invertColors />
                </div>
                <div onClick={() => handleCardClick('process.index')}>
                    <ProcessManagementCard invertColors />
                </div>
                <div onClick={() => handleCardClick('performance.analysis')}>
                    <PerformanceEvaluationCard invertColors />
                </div>
                {(
                    <div onClick={() => handleCardClick('calendar.index')}>
                        <CalendarCard invertColors />
                    </div>
                )}
                <div onClick={() => handleCardClick('credit.index')}>
                    <CreditCard invertColors />
                </div>
                <CreditSimulatorCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}

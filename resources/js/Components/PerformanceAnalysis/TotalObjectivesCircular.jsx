import React from 'react';

export default function TotalObjectivesCircular({ teamObjectives = {}, showRecruitment = true, context = "team", consultantDirector = null, reference = null }) {
    const { api = 0, rgpds = 0, recruitment = 0 } = teamObjectives;
    // Always show objectives, even with zero values
    // Calculate progress percentages (based on realistic insurance business targets)
    // These can be adjusted based on your business requirements
    const maxApi = 50; // Maximum API for 100% progress (50 seguros vendidos)
    const maxRgpds = 20; // Maximum RGPDs for 100% progress (20 RGPDs processados)
    const maxRecruitment = 10; // Maximum recruitment for 100% progress (10 novos recrutamentos)

    const apiProgress = Math.min((api / maxApi) * 100, 100);
    const rgpdsProgress = Math.min((rgpds / maxRgpds) * 100, 100);
    const recruitmentProgress = Math.min((recruitment / maxRecruitment) * 100, 100);

    const CircularProgress = ({ progress, value, label, color = "blue" }) => {
        const circleRadius = 67; // This is the 'r' attribute for the circles
        const strokeWidthBg = 8;
        const strokeWidthProgress = 10; // strokeWidth + 2 from before

        const svgSize = (circleRadius * 2) + strokeWidthProgress; // 134 + 10 = 144
        const center = svgSize / 2; // 72

        const circumference = circleRadius * 2 * Math.PI;
        const strokeDasharray = `${circumference} ${circumference}`;
        const strokeDashoffset = circumference - (progress / 100) * circumference;

        return (
            <div className="flex flex-col items-center">
                {/* Label */}
                <span className="text-sm font-medium text-lf-blue mt-3 uppercase tracking-wide">
                    {label}
                </span>
                <div className="relative">
                    <svg
                        height={svgSize}
                        width={svgSize}
                        className="transform -rotate-90"
                    >
                        {/* Background circle - light blue */}
                        <circle
                            stroke="#B8E6F5"
                            fill="transparent"
                            strokeWidth={strokeWidthBg}
                            r={circleRadius}
                            cx={center}
                            cy={center}
                        />
                        {/* Progress circle - darker blue */}
                        <circle
                            stroke="#00A4DF"
                            fill="transparent"
                            strokeWidth={strokeWidthProgress}
                            strokeDasharray={strokeDasharray}
                            style={{ strokeDashoffset }}
                            strokeLinecap="round"
                            r={circleRadius}
                            cx={center}
                            cy={center}
                        />
                    </svg>
                    {/* Value in center */}
                    <div className="absolute inset-0 flex items-center justify-center">
                        <span className="text-4xl font-bold text-[#FE690A]">
                            {value}
                        </span>
                    </div>
                </div>
            </div>
        );
    };

    return (
        <div>
            <div className="mb-2">
                <h2 className="text-xl font-bold text-gray-900 uppercase">
                    OBJETIVOS TOTAIS
                </h2>
                {context === "consultants" && consultantDirector && (
                    <p className="text-xs text-gray-600 mt-1 italic">
                        * Valores representam a soma das performances individuais dos consultores da equipa que é supervisionada pelo{' '}
                        <span className="font-bold text-lf-blue">diretor de equipa {consultantDirector.name}</span>
                    </p>
                )}
                {context === "consultants" && !consultantDirector && (
                    <p className="text-xs text-gray-600 mt-1 italic">
                        * Valores representam a soma das performances individuais dos consultores da equipa
                    </p>
                )}
                {context === "directors" && (
                    <p className="text-xs text-gray-600 mt-1 italic">
                        * Valores representam a soma das performances da equipa do diretor{' '}
                        <span className="font-bold text-lf-blue">
                            (incluindo o próprio { reference === 'district-directors' ? "diretor de distrito" : "diretor"})
                        </span>
                    </p>
                )}
                {context === "coordinators" && (
                    <p className="text-xs text-gray-600 mt-1 italic">
                        * Valores representam a soma das performances da equipa do coordenador{' '}
                        <span className="font-bold text-lf-blue">
                            (incluindo o próprio coordenador)
                        </span>
                    </p>
                )}
                {context === "operations-director" && (
                    <p className="text-xs text-gray-600 mt-1 italic">
                        * Valores representam a soma das performances da equipa do diretor de operações{' '}
                        <span className="font-bold text-lf-blue">
                            (incluindo o próprio diretor de operações)
                        </span>
                    </p>
                )}
            </div>
            
            {/* Desktop layout: horizontal */}
            <div className={`hidden xl:grid gap-6 justify-items-center ${showRecruitment ? 'grid-cols-3' : 'grid-cols-2'}`}>
                <CircularProgress
                    progress={rgpdsProgress}
                    value={rgpds}
                    label="RGPD's"
                    color="blue"
                />
                {showRecruitment && (
                    <CircularProgress
                        progress={recruitmentProgress}
                        value={recruitment}
                        label="RECRUTAMENTO"
                        color="blue"
                    />
                )}
                <CircularProgress
                    progress={apiProgress}
                    value={api}
                    label="PRODUÇÃO"
                    color="blue"
                />
            </div>

            {/* Mobile layout: vertical */}
            <div className="xl:hidden flex flex-col items-center space-y-8">
                <CircularProgress
                    progress={rgpdsProgress}
                    value={rgpds}
                    label="RGPD's"
                    color="blue"
                />
                {showRecruitment && (
                    <CircularProgress
                        progress={recruitmentProgress}
                        value={recruitment}
                        label="RECRUTAMENTO"
                        color="blue"
                    />
                )}
                <CircularProgress
                    progress={apiProgress}
                    value={api}
                    label="PRODUÇÃO"
                    color="blue"
                />
            </div>
        </div>
    );
}

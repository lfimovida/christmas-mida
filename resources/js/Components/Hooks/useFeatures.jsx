import { usePage } from '@inertiajs/react';

/**
 * LF-100260 — flags de funcionalidades partilhadas por HandleInertiaRequests
 * em `features`. Hoje só existe `experimental` (EXPERIMENTAL_FEATURES na
 * Coolify: ligada em dev, ausente em produção). Uso:
 *
 *   const { experimental } = useFeatures();
 *   {experimental && <PainelProposto />}
 *
 * Devolve sempre booleanos: uma página sem a prop (ou com lixo) conta como
 * «desligado», nunca como «ligado».
 */
export const useFeatures = () => {
  const { features } = usePage().props;

  return {
    experimental: features?.experimental === true,
    // LF-1683 — banda escura da Plataforma 2.0 (PLATFORM_V2_SHELL_ENABLED).
    platformV2Shell: features?.platformV2Shell === true,
    // LF-1710 — motor «Precisa de ti» (NEEDS_YOU_ENABLED).
    needsYou: features?.needsYou === true,
    // LF-1687 — página inicial 2.0 do CEO (HOME_V2_CEO_ENABLED).
    homeV2Ceo: features?.homeV2Ceo === true,
    // LF-1681 — letra Geist da Plataforma 2.0 (PLATFORM_V2_TYPE_ENABLED).
    platformV2Type: features?.platformV2Type === true,
    // LF-1694 — proposta de seguro 2.0 (INSURANCE_PROPOSAL_2_ENABLED).
    insuranceProposal2: features?.insuranceProposal2 === true,
  };
};

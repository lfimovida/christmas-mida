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
  };
};

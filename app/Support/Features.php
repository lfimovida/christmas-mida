<?php

namespace App\Support;

/**
 * LF-100260 — flags de funcionalidades por ambiente.
 *
 * A única fonte é config/features.php (que por sua vez lê EXPERIMENTAL_FEATURES
 * na Coolify através de EnvDefault). Quem precisa de esconder ou mostrar algo
 * experimental pergunta aqui, no backend, ou usa o hook useFeatures() no
 * frontend — os dois respondem o mesmo, porque HandleInertiaRequests partilha
 * exatamente este valor em `features.experimental`.
 */
final class Features
{
    /**
     * As propostas ainda não adotadas pela L&F (dashboards de gestão, …) estão
     * visíveis neste ambiente? Ligado em dev, desligado em produção.
     */
    public static function experimental(): bool
    {
        return (bool) config('features.experimental', false);
    }

    /** LF-1554 — visitas virtuais 360° dos imóveis (REAL_ESTATE_VIRTUAL_TOURS_ENABLED). */
    public static function virtualTours(): bool
    {
        return (bool) config('features.virtual_tours', false);
    }
}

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

    /** LF-100597 — vídeo da Academia gerado pela Mida (ACADEMY_VIDEO_GENERATION_ENABLED). */
    public static function academyVideoGeneration(): bool
    {
        return (bool) config('features.academy_video_generation', false);
    }

    /** LF-100597 — variáveis financeiras dinâmicas (DYNAMIC_FINANCIAL_SETTINGS_ENABLED). */
    public static function dynamicFinancialSettings(): bool
    {
        return (bool) config('features.dynamic_financial_settings', false);
    }

    /** LF-1683 — Plataforma 2.0, banda escura no topo (PLATFORM_V2_SHELL_ENABLED). */
    public static function platformV2Shell(): bool
    {
        return (bool) config('features.platform_v2_shell', false);
    }

    /** LF-1681 — Plataforma 2.0, letra Geist (PLATFORM_V2_TYPE_ENABLED). */
    public static function platformV2Type(): bool
    {
        return (bool) config('features.platform_v2_type', false);
    }

    /** LF-1656 — pacote mensal para a contabilidade (ACCOUNTING_PACK_ENABLED). */
    public static function accounting(): bool
    {
        return (bool) config('features.accounting', false);
    }

    /** LF-1694 — proposta de seguro 2.0, 5 passos (INSURANCE_PROPOSAL_2_ENABLED). */
    public static function insuranceProposal2(): bool
    {
        return (bool) config('features.insurance_proposal_2', false);
    }
    /** LF-1712 — Plataforma 2.0, agenda de trabalho (PLATFORM_V2_AGENDA_ENABLED). */
    public static function agenda(): bool
    {
        return (bool) config('features.platform_v2_agenda', false);
    }
    /** LF-1710 — motor «Precisa de ti» da Plataforma 2.0 (NEEDS_YOU_ENABLED). */
    public static function needsYou(): bool
    {
        return (bool) config('features.needs_you', false);
    }

    /** LF-1687 — Plataforma 2.0, C1: página inicial 2.0 do CEO (HOME_V2_CEO_ENABLED). */
    public static function homeV2Ceo(): bool
    {
        return (bool) config('features.home_v2_ceo', false);
    }

    /**
     * LF-1814 — línguas das páginas do cliente além do português
     * (CLIENT_PAGE_TRANSLATION=en). Lista vazia = sem seletor.
     *
     * @return list<string>
     */
    public static function clientPageLanguages(): array
    {
        $langs = config('features.client_page_languages', []);
        return is_array($langs) ? array_values(array_intersect(['en'], $langs)) : [];
    }

    /** LF-100389 — conversa WhatsApp das equipas de Seguros e Imobiliário (fase 1, sem envio). */
    public static function whatsappTeams(): bool
    {
        return (bool) config('features.whatsapp_teams', false);
    }

    /** LF-1701 — Plataforma 2.0, páginas da «Rede» no layout 2.0 (NETWORK_V2_ENABLED). */
    public static function networkV2(): bool
    {
        return (bool) config('features.network_v2', false);
    }
}

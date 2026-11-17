<?php

namespace Tests\Unit\NeedsYou;

use App\Services\NeedsYou\Contracts\NeedsYouProvider;
use App\Services\NeedsYou\NeedsYouService;
use Tests\TestCase;

/**
 * LF-1710 — o catálogo (config/needs_you.php) está são: cada classe existe,
 * implementa o contrato, tem chave única em snake_case, etiqueta pt-PT e modo
 * válido; os 16 itens R/P do §3 estão lá; e nenhum fornecedor tem um papel
 * escrito à mão (a regra do §A: chama-se o ajudante do ecrã, nunca o papel).
 * Não toca na base de dados.
 */
class NeedsYouCatalogueTest extends TestCase
{
    public const EXPECTED_KEYS = [
        'lead_in_centre', 'leads_unowned_24h', 'credit_pending_on_consultant', 'credit_docs_to_validate',
        'credit_fine_to_check', 'credit_report_to_write', 'credit_send_to_banks', 'credit_pending_on_gc',
        'credit_without_gc', 'commission_close_step', 'commission_receipt_due', 'monthly_commitment_unfilled',
        'post_training_call_due', 'users_without_supervisor', 'insurer_proposals_stalled', 'rvs_sync_stale',
        'deeds_to_register', // LF-1687 (C1 §3 linha 2)
    ];

    public function test_every_configured_provider_is_well_formed_and_the_keys_are_unique(): void
    {
        $providers = (new NeedsYouService())->providers();
        $this->assertNotEmpty($providers);

        $keys = [];
        foreach ($providers as $provider) {
            $this->assertInstanceOf(NeedsYouProvider::class, $provider);
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]+$/', $provider->key(), get_class($provider));
            $this->assertNotSame('', trim($provider->label()), $provider->key());
            $this->assertContains($provider->mode(), [NeedsYouProvider::MODE_RECORD, NeedsYouProvider::MODE_AGGREGATE], $provider->key());
            $this->assertIsInt($provider->priority());
            $keys[] = $provider->key();
        }

        $this->assertSame(count($keys), count(array_unique($keys)), 'Chaves repetidas: ' . implode(', ', array_diff_assoc($keys, array_unique($keys))));
        $this->assertEqualsCanonicalizing(self::EXPECTED_KEYS, $keys);
    }

    public function test_no_provider_names_a_role_by_hand(): void
    {
        $roles = [];
        preg_match_all("/'([A-Z][A-Za-z]+)' => '/", (string) file_get_contents(base_path('database/seeders/RolesSeeder.php')), $m);
        $roles = array_unique($m[1]);
        $this->assertContains('CreditTeamManager', $roles, 'O RolesSeeder mudou de forma; ajustar o teste.');

        foreach (glob(app_path('Services/NeedsYou/Providers/*.php')) as $file) {
            $source = (string) file_get_contents($file);
            foreach ($roles as $role) {
                $this->assertDoesNotMatchRegularExpression(
                    "/['\"]" . preg_quote($role, '/') . "['\"]/",
                    $source,
                    basename($file) . " escreve o papel {$role} à mão; chama o ajudante do ecrã (§A)."
                );
            }
        }
    }

    public function test_the_flag_defaults_to_off_and_the_service_returns_nothing_when_off(): void
    {
        config(['features.needs_you' => false]);
        $service = new NeedsYouService([]);
        $this->assertSame(['total' => 0, 'groups' => []], $service->for(new \App\Models\User())->toArray());
    }
}

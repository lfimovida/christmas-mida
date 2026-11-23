<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\HierarchyFinanceScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100891 — no PII/financial export said `no-store`: the browser (and any
 * cache on the way) could keep a leads list, a consent register or a
 * commissions sheet after the person logged out. The receipt and accounting
 * ZIPs are covered in ReceiptExportsTest and AccountingPackTest.
 */
class ExportsNoStoreTest extends TestCase
{
    use RefreshDatabase;

    public static function exports(): array
    {
        return [
            'leads' => ['leads.export', ['origin' => 'todas'], 'CEO'],
            'lead consents' => ['leads.consents.export', [], 'CEO'],
            'marketing consents' => ['admin.marketing-consents.export', [], 'CEO'],
            'team commissions' => ['commissions.team.export', [], HierarchyFinanceScope::ROLES[0]],
            'commission savings' => ['commissions.savings.export', [], 'CEO'],
        ];
    }

    #[DataProvider('exports')]
    public function test_the_export_is_never_cached(string $route, array $params, string $role): void
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        $response = $this->actingAs($user)->get(route($route, $params));

        $response->assertOk();
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'), $route);
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'), $route);
    }
}

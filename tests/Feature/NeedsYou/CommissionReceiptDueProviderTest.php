<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;

/** §6 — #13 commission_receipt_due. */
class CommissionReceiptDueProviderTest extends NeedsYouTestCase
{
    private int $statusId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statusId = (int) CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt'])->id;
    }

    private function commission(User $user, int $year, int $month, bool $withReceipt = false): Commission
    {
        $c = Commission::create(['user_id' => $user->id, 'year' => $year, 'month' => $month, 'commission_status_id' => $this->statusId, 'net_amount' => 300]);
        if ($withReceipt) {
            CommissionReceipt::create(['commission_id' => $c->id, 'user_id' => $user->id, 'file_name' => 'r.pdf', 'path' => 'r.pdf', 'bucket' => 'local']);
        }

        return $c;
    }

    public function test_my_published_month_without_receipt_shows_and_the_colleagues_does_not(): void
    {
        $me = $this->user('Consultant');
        $colleague = $this->user('Consultant');
        GeneralSetting::publishCommissionMonth(2026, 9);

        $this->commission($me, 2026, 9);
        $this->commission($colleague, 2026, 9, withReceipt: true);

        $group = $this->group($me, 'commission_receipt_due');
        $this->assertNotNull($group);
        $this->assertSame(1, $group->count);
        $this->assertSame('Carregar o recibo de setembro', $group->items[0]->title);
        $this->assertSame('As comissões de setembro foram publicadas.', $group->items[0]->subtitle);
        $this->assertSame(route('comissoes'), $group->items[0]->url);
        $this->assertSame(202609, $group->items[0]->subjectId);

        $this->assertNoItem($colleague, 'commission_receipt_due', 'Já carregou o recibo.');
    }

    public function test_an_unpublished_month_is_not_asked_for_and_other_roles_get_nothing(): void
    {
        $me = $this->user('Consultant');
        $this->commission($me, 2026, 10); // mês por publicar
        $this->assertNoItem($me, 'commission_receipt_due', 'Qc a): o recibo pede-se depois de publicar.');

        GeneralSetting::publishCommissionMonth(2026, 10);
        $this->assertSame(1, $this->group($me, 'commission_receipt_due')?->count);

        $fd = $this->user('FinancialDirector');
        $this->commission($fd, 2026, 10);
        $this->assertNoItem($fd, 'commission_receipt_due', 'A Direção Financeira não tem comissões próprias na página inicial.');
    }
}

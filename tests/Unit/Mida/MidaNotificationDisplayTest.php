<?php

namespace Tests\Unit\Mida;

use App\Models\Proposal;
use App\Services\Mida\MidaProvenance;
use Tests\TestCase;

/**
 * LF-100962: a listed notification showed the user its PHP class name
 * («FundingStageChangedNotification») because the row text came from the
 * class and from data.message, a field no notification stores.
 */
class MidaNotificationDisplayTest extends TestCase
{
    private function sources(array $row): array
    {
        $result = ['ok' => true, 'content' => json_encode(['notifications' => [$row]]),
            'tool_evidence' => ['receipt'], 'row_evidence' => [(string) $row['id'] => 'receipt']];

        return MidaProvenance::toolSources('list_notifications', [], $result);
    }

    public function test_row_shows_the_stored_title_and_date_never_the_class_name(): void
    {
        $sources = $this->sources(['id' => 'n1', 'type' => 'FundingStageChangedNotification', 'read' => false,
            'created_at' => '2026-11-11 10:15:00',
            'data' => ['type' => 'funding_stage_changed', 'title' => 'Estado do Financiamento: RGPD enviado',
                'data' => ['proposal_id' => 5103], 'related_model_type' => Proposal::class, 'related_model_id' => 5103]]);

        $this->assertCount(1, $sources);
        $this->assertSame('Estado do Financiamento: RGPD enviado — 11/11/2026', $sources[0]['display']);
        $this->assertStringNotContainsString('Notification', $sources[0]['display']);
    }

    public function test_untitled_row_falls_back_to_a_plain_word(): void
    {
        $sources = $this->sources(['id' => 'n2', 'type' => 'NewUserRegisteredNotification', 'read' => false,
            'created_at' => null, 'data' => ['type' => 'new_user_registered', 'data' => ['user_id' => 9]]]);

        $this->assertSame('Notificação', $sources[0]['display']);
    }
}

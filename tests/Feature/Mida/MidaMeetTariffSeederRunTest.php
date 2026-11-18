<?php

namespace Tests\Feature\Mida;

use App\Models\MidaTariff;
use App\Services\MidaMeet\Finance\MeetingFinance;
use App\Services\MidaMeet\Finance\Tariff;
use Database\Seeders\MidaMeetTariffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** LF-100505: a versão aprovada dos preços da Mida Meet entra uma vez e nunca convive com o rascunho. */
final class MidaMeetTariffSeederRunTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_provisions_the_approved_catalogue_once(): void
    {
        $this->seed(MidaMeetTariffSeeder::class);
        $this->seed(MidaMeetTariffSeeder::class);

        $this->assertSame(count(MidaMeetTariffSeeder::tariffs()), MidaTariff::count());
        $this->assertSame([MidaMeetTariffSeeder::VERSION], MidaTariff::query()->distinct()->pluck('version')->all());
        $gpu = MidaTariff::where('model', 'web_gpu')->sole()->tariff();
        $this->assertSame(0, \Brick\Math\BigDecimal::of($gpu->price)->compareTo('1.50'));
    }

    public function test_it_refuses_while_the_unapproved_draft_is_still_in_the_catalogue(): void
    {
        MeetingFinance::provision(new Tariff('recall', 'bot', 'web_gpu', 'hour', 'USD', '0.50', null, null, 'draft', MidaMeetTariffSeeder::DRAFT_VERSION, 6));

        try {
            $this->seed(MidaMeetTariffSeeder::class);
            $this->fail('the seeder must refuse while the draft version exists');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString(MidaMeetTariffSeeder::DRAFT_VERSION, $e->getMessage());
        }
        $this->assertSame(1, MidaTariff::count(), 'nothing of the approved version is written next to the draft');
    }
}

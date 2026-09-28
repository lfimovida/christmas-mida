<?php

namespace Tests\Feature;

use App\Services\Reminders\BirthdayReminderService;
use Carbon\Carbon;
use Mockery;
use Tests\TestCase;

/**
 * LF-347 — a página «Aniversários» mostra só os aniversários dos próximos 15
 * dias (eram 60). A janela vem de `reminders.birthday.upcoming_window_days`
 * (env REMINDERS_BIRTHDAY_WINDOW_DAYS), cujo valor por omissão passa a 15.
 *
 * Os clientes são injectados (o `clients()` real junta apólices, propostas e
 * tomadores): o que se testa aqui é a janela, não a resolução das datas.
 */
class BirthdayUpcomingWindowTest extends TestCase
{
    private function serviceWith(array $birthDates): BirthdayReminderService
    {
        $service = Mockery::mock(BirthdayReminderService::class)->makePartial();
        $service->shouldReceive('clients')->andReturn(collect(array_map(
            fn (string $name, string $birth) => ['name' => $name, 'birth_date' => $birth, 'owner_user_id' => 1],
            array_keys($birthDates),
            $birthDates,
        )));

        return $service;
    }

    public function test_the_default_window_is_fifteen_days(): void
    {
        // Sem a variável de ambiente, o valor por omissão do config manda.
        $this->assertSame(15, (int) config('reminders.birthday.upcoming_window_days'));
    }

    public function test_the_list_keeps_birthdays_up_to_fifteen_days_and_drops_the_ones_after(): void
    {
        $from = Carbon::parse('2026-03-02', 'Europe/Lisbon');

        $upcoming = $this->serviceWith([
            'Daqui a 10 dias' => '1980-03-12',
            'Daqui a 15 dias' => '1975-03-17',
            'Daqui a 16 dias' => '1990-03-18',
            'Daqui a 40 dias' => '1985-04-11',
        ])->upcoming(null, $from);

        // Âncora positiva: o que está dentro da janela aparece, com o limite incluído.
        $this->assertSame(['Daqui a 10 dias', 'Daqui a 15 dias'], $upcoming->pluck('name')->all());
        $this->assertSame([10, 15], $upcoming->pluck('days_until')->all());
    }
}

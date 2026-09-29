<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Tests\TestCase;

/**
 * LF-100372 — o email dos processos está DESLIGADO por omissão e liga-se
 * explicitamente no dia. Variável ausente ou vazia (a Coolify passa "" quando
 * não está definida) = desligado.
 */
class ProcessEmailDefaultOffTest extends TestCase
{
    use RefreshDatabase;

    private function enabledWith(?string $value): bool
    {
        // As três formas em que uma variável chega ao PHP (ver
        // lf-env-defaults-coolify: $_SERVER ganha ao putenv).
        foreach ([&$_ENV, &$_SERVER] as &$bag) {
            if ($value === null) {
                unset($bag['PROCESS_EMAIL_ENABLED']);
            } else {
                $bag['PROCESS_EMAIL_ENABLED'] = $value;
            }
        }
        putenv($value === null ? 'PROCESS_EMAIL_ENABLED' : 'PROCESS_EMAIL_ENABLED=' . $value);
        $reflection = new \ReflectionClass(Env::class);
        $reflection->setStaticPropertyValue('repository', null);

        try {
            return (require config_path('process_email.php'))['enabled'];
        } finally {
            foreach ([&$_ENV, &$_SERVER] as &$bag) {
                unset($bag['PROCESS_EMAIL_ENABLED']);
            }
            putenv('PROCESS_EMAIL_ENABLED');
            $reflection->setStaticPropertyValue('repository', null);
        }
    }

    public function test_it_is_off_unless_switched_on_explicitly(): void
    {
        // Âncora: ligado explicitamente, liga.
        $this->assertTrue($this->enabledWith('true'));
        $this->assertFalse($this->enabledWith(null));
        $this->assertFalse($this->enabledWith(''));
        $this->assertFalse($this->enabledWith('false'));
    }

    public function test_switched_off_the_envelope_and_the_routes_are_gone(): void
    {
        config(['process_email.enabled' => false]);
        $this->seed(\Database\Seeders\RolesSeeder::class);
        \Spatie\Permission\Models\Role::findOrCreate('CEO', 'web');
        $ceo = \App\Models\User::factory()->create(['can_access_insurance' => true, 'email' => 'ceo@lfimovida.pt']);
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->get(route('process-email.inbox'))->assertNotFound();
        $this->assertFalse(\App\Support\ProcessEmailAccess::canUseMailbox($ceo));

        config(['process_email.enabled' => true]);
        $this->assertTrue(\App\Support\ProcessEmailAccess::canUseMailbox($ceo));
    }
}

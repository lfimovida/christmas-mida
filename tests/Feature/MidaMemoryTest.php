<?php

namespace Tests\Feature;

use App\Models\MidaMemory;
use App\Models\User;
use App\Services\Mida\MidaMemoryService;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Mida's long-term memory, end to end through the tools the model actually
 * calls.
 *
 * Three properties matter and none of them is cosmetic:
 *   1. memory NEVER crosses users — it is injected into a prompt that then talks
 *      about commissions and clients, so one leaked row is a leaked preference
 *      about somebody else's business;
 *   2. it stays bounded — it rides in every prompt, so an unbounded table is an
 *      unbounded bill and a diluted prompt;
 *   3. it refuses RGPD-sensitive and client data, in CODE, whatever the model
 *      decides to try.
 *
 * NOTE: needs MySQL (the migrations are MySQL-only), so it does not run on a
 * SQLite box.
 */
class MidaMemoryTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;
    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');

        $this->ana = User::factory()->create();
        $this->ana->assignRole('Consultant');

        $this->bruno = User::factory()->create();
        $this->bruno->assignRole('Consultant');
    }

    private function registry(): MidaToolRegistry
    {
        return app(MidaToolRegistry::class);
    }

    private function runTool(string $tool, array $args, User $user): array
    {
        $result = $this->registry()->execute($tool, $args, $user);

        return [$result['ok'], json_decode($result['content'], true)];
    }

    // ------------------------------------------------------ per-user scope --

    public function test_memory_never_crosses_users(): void
    {
        [$ok] = $this->runTool('remember', ['key' => 'tratamento', 'value' => 'Prefere ser tratado por tu.'], $this->ana);
        $this->assertTrue($ok);

        // Bruno's own memory, same key, different content: the unique index is
        // (user_id, key), so this must create a SECOND row, not overwrite Ana's.
        [$ok] = $this->runTool('remember', ['key' => 'tratamento', 'value' => 'Prefere ser tratado por você.'], $this->bruno);
        $this->assertTrue($ok);

        $memory = app(MidaMemoryService::class);

        $this->assertSame(['Prefere ser tratado por tu.'], $memory->all($this->ana)->pluck('value')->all());
        $this->assertSame(['Prefere ser tratado por você.'], $memory->all($this->bruno)->pluck('value')->all());

        // And the prompt each of them gets carries only their own.
        $anaPrompt = $memory->promptBlock($this->ana);
        $this->assertStringContainsString('por tu', $anaPrompt);
        $this->assertStringNotContainsString('por você', $anaPrompt);

        // forget() is scoped too: Ana cannot delete Bruno's row by key.
        [$ok] = $this->runTool('forget', ['key' => 'tratamento'], $this->ana);
        $this->assertTrue($ok);
        $this->assertCount(0, $memory->all($this->ana));
        $this->assertCount(1, $memory->all($this->bruno));
    }

    public function test_the_recalled_block_reaches_the_system_prompt(): void
    {
        app(MidaMemoryService::class)->remember($this->ana, 'formato_valores', 'Quer sempre ver valores líquidos.');

        $prompt = MidaSystemPrompt::build(
            $this->ana,
            [],
            app(MidaMemoryService::class)->promptBlock($this->ana),
        );

        $this->assertStringContainsString('O QUE SABES SOBRE ESTE UTILIZADOR', $prompt);
        $this->assertStringContainsString('Quer sempre ver valores líquidos.', $prompt);
    }

    public function test_no_memory_means_no_empty_header_in_the_prompt(): void
    {
        // An empty "here is what you know" header is an invitation to invent
        // entries, so it must not be rendered at all.
        $this->assertSame('', app(MidaMemoryService::class)->promptBlock($this->ana));
    }

    // ------------------------------------------------------------- bounded --

    public function test_the_per_user_cap_holds_and_evicts_the_least_recently_used(): void
    {
        $memory = app(MidaMemoryService::class);

        for ($i = 1; $i <= MidaMemoryService::MAX_ENTRIES; $i++) {
            $memory->remember($this->ana, "pref_{$i}", "Preferência número {$i} do utilizador.");
        }

        $this->assertSame(MidaMemoryService::MAX_ENTRIES, MidaMemory::where('user_id', $this->ana->id)->count());

        // Make pref_1 the oldest by a clear margin, and pref_2 the newest.
        MidaMemory::where('user_id', $this->ana->id)->where('key', 'pref_1')
            ->update(['last_used_at' => now()->subYear()]);

        $memory->remember($this->ana, 'pref_nova', 'Uma preferência acabada de chegar.');

        $this->assertSame(MidaMemoryService::MAX_ENTRIES, MidaMemory::where('user_id', $this->ana->id)->count());
        $this->assertDatabaseMissing('mida_memories', ['user_id' => $this->ana->id, 'key' => 'pref_1']);
        $this->assertDatabaseHas('mida_memories', ['user_id' => $this->ana->id, 'key' => 'pref_nova']);

        // Bruno is untouched by Ana hitting her cap.
        $this->assertSame(0, MidaMemory::where('user_id', $this->bruno->id)->count());
    }

    public function test_restating_a_preference_updates_it_instead_of_growing_the_table(): void
    {
        $memory = app(MidaMemoryService::class);

        $memory->remember($this->ana, 'detalhe_resposta', 'Prefere respostas longas.');
        $memory->remember($this->ana, 'detalhe_resposta', 'Prefere respostas curtas.');

        $rows = MidaMemory::where('user_id', $this->ana->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Prefere respostas curtas.', $rows->first()->value);
    }

    // --------------------------------------------------------------- RGPD --

    public function test_the_tool_refuses_client_and_sensitive_data(): void
    {
        $refused = [
            ['cliente_nif', 'O NIF é 123456789.'],
            ['contacto', 'O telemóvel do cliente é 912345678.'],
            ['saude', 'O cliente tem uma doença crónica.'],
            ['conta', 'IBAN PT50000201231234567890154.'],
        ];

        foreach ($refused as [$key, $value]) {
            [$ok, $payload] = $this->runTool('remember', ['key' => $key, 'value' => $value], $this->ana);

            $this->assertFalse($ok, "«{$value}» tinha de ser recusado.");
            $this->assertStringContainsString('Não posso memorizar', $payload['error']);
        }

        $this->assertSame(0, MidaMemory::where('user_id', $this->ana->id)->count());
    }

    public function test_an_over_long_value_is_refused_rather_than_silently_truncated(): void
    {
        [$ok, $payload] = $this->runTool('remember', [
            'key' => 'contexto',
            'value' => str_repeat('preferência muito comprida ', 30),
        ], $this->ana);

        $this->assertFalse($ok);
        $this->assertStringContainsString('demasiado longo', $payload['error']);
        $this->assertSame(0, MidaMemory::where('user_id', $this->ana->id)->count());
    }

    public function test_forget_lists_the_existing_keys_when_the_key_is_unknown(): void
    {
        app(MidaMemoryService::class)->remember($this->ana, 'tratamento', 'Prefere ser tratado por tu.');

        [$ok, $payload] = $this->runTool('forget', ['key' => 'inexistente'], $this->ana);

        $this->assertTrue($ok, 'Não é um erro do utilizador — a Mida deve poder perguntar qual.');
        $this->assertFalse($payload['forgotten']);
        $this->assertSame(['tratamento'], $payload['current_keys']);
    }

    public function test_both_memory_tools_are_offered_to_every_role(): void
    {
        $names = array_column(
            array_column($this->registry()->definitionsForUser($this->ana), 'function'),
            'name'
        );

        $this->assertContains('remember', $names);
        $this->assertContains('forget', $names);

        // They are NOT business writes, so they must not be dragged into the
        // dry-run protocol (which would make "trata-me por tu" a two-step
        // confirmation dance). The guard is MidaMemoryService, not a preview.
        $this->assertNotContains('remember', $this->registry()->availableWriteTools($this->ana));
        $this->assertNotContains('forget', $this->registry()->availableWriteTools($this->ana));
    }
}

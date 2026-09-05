<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The create migration for marketing_consents has to survive being run when the
 * table is already there.
 *
 * PR #209 (claude/pkg-ff-site-consent) adds double opt-in and withdrawal on top
 * of this table, and its migration deliberately self-creates the table when it
 * is absent so that package stands up on plain main without waiting for this
 * one. Both PRs are independently mergeable, which means the order is not ours
 * to pick:
 *
 *   #195 -> #209   fine (#209 only adds its columns)
 *   both at once   fine (#195 runs first, it has the earlier timestamp)
 *   #209 -> #195   USED TO FAIL — SQLSTATE[42S01] Table 'marketing_consents'
 *                  already exists
 *
 * That last order is the one that bites in production, where migrations are
 * applied by hand and #209 could easily be migrated on its own first. An
 * unguarded CREATE TABLE turns every later `php artisan migrate` into a hard
 * stop on a live database.
 */
class MarketingConsentMigrationOrderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The columns this migration is responsible for.
     */
    private const OWN_COLUMNS = [
        'id',
        'email',
        'name',
        'source',
        'consented',
        'consented_at',
        'consent_text',
        'ip_address',
        'user_agent',
        'consentable_type',
        'consentable_id',
        'created_at',
        'updated_at',
    ];

    /**
     * The columns PR #209 adds on top. Named here only so this test can prove
     * they survive — the migration itself never mentions them.
     */
    private const DOUBLE_OPTIN_COLUMNS = [
        'token',
        'unsubscribe_token',
        'confirmed_at',
        'confirmed_ip',
        'confirmed_user_agent',
        'confirmation_sent_at',
        'withdrawn_at',
    ];

    protected function tearDown(): void
    {
        // Put the canonical table back before handing control over, or the rest
        // of the run inherits whatever shape the last test left behind. Both
        // migrations, not just this one: the model writes the double opt-in
        // columns, so a table without them breaks every later test.
        $this->dropRegisterTable();
        $this->runUp();
        $this->runDoubleOptInUp();

        parent::tearDown();
    }

    /**
     * On MySQL/MariaDB every DDL statement commits implicitly, which closes the
     * transaction RefreshDatabase opened. Laravel notices at the end of the test
     * and re-runs a full migrate:fresh before the next one. Reopening the
     * transaction straight after each schema change keeps the suite from paying
     * for that. Same dance as CreditSimulatorMarketingConsentTest.
     */
    private function restoreTestTransaction(): void
    {
        $pdo = DB::getPdo();

        if (! $pdo->inTransaction()) {
            // Straight PDO, not DB::beginTransaction(): Laravel's own counter
            // still reads 1, so its beginTransaction would open a SAVEPOINT
            // instead of a real transaction and RefreshDatabase's rollback
            // would have nothing to undo.
            $pdo->beginTransaction();
        }
    }

    private function dropRegisterTable(): void
    {
        Schema::dropIfExists('marketing_consents');
        $this->restoreTestTransaction();
    }

    /**
     * Run the migration under test.
     *
     * `require` (not `require_once`) re-evaluates the file, so each call returns
     * a fresh anonymous-class instance rather than `true`.
     */
    private function runUp(): void
    {
        (require database_path('migrations/2026_08_23_090000_create_marketing_consents_table.php'))->up();
        $this->restoreTestTransaction();
    }

    private function runDown(): void
    {
        (require database_path('migrations/2026_08_23_090000_create_marketing_consents_table.php'))->down();
        $this->restoreTestTransaction();
    }

    /**
     * Run the double opt-in migration that sits on top of this one.
     *
     * Every test here rebuilds marketing_consents by hand, and the DDL commits
     * outside the transaction RefreshDatabase would roll back — so whatever
     * shape the last statement left is the shape the REST OF THE SUITE
     * inherits. Running only the create migration puts back the pre-double-
     * opt-in shape, and every later test that touches the model then dies on
     * "Unknown column 'confirmed_at'". The canonical table is both migrations,
     * so restoring it means running both.
     */
    private function runDoubleOptInUp(): void
    {
        (require database_path('migrations/2026_08_23_100000_add_double_optin_to_marketing_consents.php'))->up();
        $this->restoreTestTransaction();
    }

    /**
     * Reproduce the table exactly as PR #209's migration creates it on its
     * standalone path: this migration's shape plus the double opt-in columns.
     */
    private function createTableTheWayPr209Does(): void
    {
        Schema::dropIfExists('marketing_consents');

        Schema::create('marketing_consents', function (Blueprint $table) {
            $table->id();

            $table->string('email')->index();
            $table->string('name')->nullable();
            $table->string('source', 50)->index();
            $table->boolean('consented')->default(false);
            $table->timestamp('consented_at')->nullable();
            $table->text('consent_text');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->nullableMorphs('consentable');

            $table->string('token', 64)->nullable()->unique();
            $table->string('unsubscribe_token', 64)->nullable()->unique();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('confirmed_ip', 45)->nullable();
            $table->string('confirmed_user_agent', 512)->nullable();
            $table->timestamp('confirmation_sent_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();

            $table->timestamps();
        });

        $this->restoreTestTransaction();
    }

    private function assertHasColumns(array $columns, string $why): void
    {
        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::hasColumn('marketing_consents', $column),
                "{$why} [{$column}]"
            );
        }
    }

    public function test_it_still_creates_the_table_when_it_is_absent(): void
    {
        $this->dropRegisterTable();

        $this->runUp();

        $this->assertTrue(Schema::hasTable('marketing_consents'));
        $this->assertHasColumns(self::OWN_COLUMNS, 'A tabela criada de raiz devia ter a coluna');
    }

    public function test_it_survives_running_after_the_double_optin_migration_created_the_table(): void
    {
        $this->createTableTheWayPr209Does();

        // The regression: without the hasTable guard this throws
        // SQLSTATE[42S01] Table 'marketing_consents' already exists.
        $this->runUp();

        $this->assertTrue(Schema::hasTable('marketing_consents'));
        $this->assertHasColumns(self::OWN_COLUMNS, 'Esta migração precisa da coluna');

        // Nothing this migration does may cost the other package its columns.
        $this->assertHasColumns(
            self::DOUBLE_OPTIN_COLUMNS,
            'A coluna do duplo opt-in não pode desaparecer:'
        );
    }

    public function test_it_is_idempotent_when_run_twice_over_its_own_table(): void
    {
        $this->dropRegisterTable();

        $this->runUp();
        $this->runUp();

        $this->assertTrue(Schema::hasTable('marketing_consents'));
        $this->assertHasColumns(self::OWN_COLUMNS, 'Correr duas vezes não pode perder a coluna');
    }

    public function test_it_backfills_its_own_columns_if_the_existing_table_is_missing_any(): void
    {
        // A table that exists but was created without this migration's full
        // set — the shape a future edit to #209 could leave behind. The guard
        // must not skip silently and hand the model a table it cannot write to.
        Schema::dropIfExists('marketing_consents');
        Schema::create('marketing_consents', function (Blueprint $table) {
            $table->id();
            $table->string('email')->index();
        });
        $this->restoreTestTransaction();

        $this->runUp();

        $this->assertHasColumns(
            self::OWN_COLUMNS,
            'Devia ter sido acrescentada à tabela incompleta a coluna'
        );
    }

    /**
     * nullableMorphs() and timestamps() each create TWO columns, so guarding a
     * pair on one of its halves is not a guard at all: the half that is present
     * makes the block skip, and the missing half never arrives. A table without
     * `updated_at` then fails on the first write — and MarketingConsent::record()
     * swallows that, so the consent is simply lost with one line in the log.
     */
    public function test_it_completes_a_half_present_column_pair(): void
    {
        Schema::dropIfExists('marketing_consents');
        Schema::create('marketing_consents', function (Blueprint $table) {
            $table->id();
            $table->string('email')->index();
            // Half of each pair, and only half.
            $table->string('consentable_type')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        $this->restoreTestTransaction();

        $this->runUp();

        $this->assertHasColumns(
            ['consentable_id', 'updated_at'],
            'A metade em falta do par devia ter sido criada'
        );

        // And the table must actually accept a write afterwards. The write goes
        // through the model, whose creating hook mints the double opt-in
        // tokens, so the double opt-in migration has to have run too — which is
        // exactly what a real deploy does, both migrations in timestamp order.
        $this->runDoubleOptInUp();

        \App\Models\MarketingConsent::record(
            \App\Models\MarketingConsent::SOURCE_CONTACT,
            'meia.tabela@teste.pt',
            true,
            null,
            'Meia Tabela'
        );

        $this->assertDatabaseHas('marketing_consents', ['email' => 'meia.tabela@teste.pt']);
    }

    public function test_down_drops_the_table_it_created_itself(): void
    {
        $this->dropRegisterTable();

        $this->runUp();
        $this->runDown();

        $this->assertFalse(Schema::hasTable('marketing_consents'));
    }

    public function test_down_leaves_a_table_another_migration_extended(): void
    {
        $this->createTableTheWayPr209Does();

        $this->runUp();
        $this->runDown();

        // Rolling back only this migration must not take the double opt-in
        // package's table with it: its own migration row would stay recorded,
        // so `migrate` would never put the table back.
        $this->assertTrue(
            Schema::hasTable('marketing_consents'),
            'down() não pode largar uma tabela que outra migração estendeu.'
        );

        $this->assertHasColumns(
            self::DOUBLE_OPTIN_COLUMNS,
            'down() não pode levar consigo a coluna'
        );
    }
}

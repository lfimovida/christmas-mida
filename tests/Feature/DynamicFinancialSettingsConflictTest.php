<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSettingAudit;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DynamicFinancialSettingsConflictTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['features.dynamic_financial_settings' => true]); // LF-100597
    }

    // Exercise the service's top-level rollback, without a wrapping test transaction.
    use DatabaseTruncation;

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    public static function conflicts(): array
    {
        return [
            'VH snapshot conflict' => ['vh_default_euribor', 1020],
            'VH deadlock' => ['vh_default_euribor', 1213],
            'VH unexpected error' => ['vh_default_euribor', 1054],
            '6m snapshot conflict' => ['rates.euribor_6m', 1020],
            '6m deadlock' => ['rates.euribor_6m', 1213],
            '6m unexpected error' => ['rates.euribor_6m', 1054],
        ];
    }

    public function test_nested_housing_deadlock_returns_409_after_the_engine_rolls_back(): void
    {
        $this->test_failed_decision_rolls_back_every_write_and_only_known_conflicts_return_409('vh_default_euribor', 1213, 'writer');
    }

    #[DataProvider('conflicts')]
    public function test_failed_decision_rolls_back_every_write_and_only_known_conflicts_return_409(string $key, int $error, string $stage = 'decision'): void
    {
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $actor = User::factory()->create();
        $actor->assignRole('CEO');
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average']);
        GeneralSetting::updateOrCreate(['key' => 'vh_default_euribor'], ['value' => '2.217', 'type' => 'string']);
        CreditSimulatorSettings::put(['rates.euribor_6m' => 2.75, 'rates.euribor_12m' => 2.95], null);
        $service = app(DynamicSettingService::class);
        $source = $key === 'rates.euribor_6m' ? '13168438' : '13168437';
        $proposal = $service->record([
            'provider' => 'bpstat', 'variable_key' => $key, 'unit' => 'percent',
            'value' => '2.8500', 'source_identifier' => $source,
            'source_url' => 'https://bpstat.bportugal.pt/serie/'.$source,
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ]);
        $vh = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $before = CreditSimulatorSettings::all();
        $audits = CreditSimulatorSettingAudit::count();
        $injected = false;
        $applied = null;
        DB::listen(function (QueryExecuted $query) use ($key, $error, $stage, &$injected, &$applied): void {
            $table = $stage === 'writer' ? 'general_settings' : 'dynamic_setting_change_proposals';
            if ($injected || ! str_starts_with(strtolower(ltrim($query->sql)), 'update `'.$table.'`')) {
                return;
            }
            $injected = true;
            // The financial UPDATE has run; decision-stage injection also follows its UPDATE.
            $applied = [
                'value' => app(DynamicSettingService::class)->currentValue($key),
                'revision' => GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision,
                'audits' => CreditSimulatorSettingAudit::count(),
            ];
            $exception = new PDOException('Synthetic database failure', $error === 1213 ? 40001 : 0);
            $exception->errorInfo = [$error === 1213 ? '40001' : 'HY000', $error, 'Synthetic database failure'];
            if ($stage === 'writer') {
                // A real InnoDB deadlock rolls back all savepoints before Laravel unwinds them.
                $query->connection->getPdo()->rollBack();
            }
            throw new QueryException($query->connectionName, $query->sql, $query->bindings, $exception);
        });

        $this->assertSame(0, DB::transactionLevel());
        $caught = null;
        try {
            $service->decide($proposal->id, $actor, 'approve');
        } catch (HttpException|QueryException $exception) {
            $caught = $exception;
        }

        $this->assertTrue($injected);
        $this->assertSame(2.85, (float) $applied['value']);
        $this->assertSame($vh->vh_euribor_revision + ($key === 'vh_default_euribor' ? 1 : 0), $applied['revision']);
        $this->assertSame($audits + ($key === 'vh_default_euribor' ? 0 : 1), $applied['audits']);
        if ($error === 1054) {
            $this->assertInstanceOf(QueryException::class, $caught);
            $this->assertSame($error, $caught->errorInfo[1]);
        } else {
            $this->assertInstanceOf(HttpException::class, $caught);
            $this->assertSame(409, $caught->getStatusCode());
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($vh->value, $vh->fresh()->value);
        $this->assertSame($vh->vh_euribor_revision, $vh->fresh()->vh_euribor_revision);
        $this->assertSame($before, CreditSimulatorSettings::all());
        $this->assertDatabaseCount('credit_simulator_setting_audits', $audits);
        $this->assertSame('pending', $proposal->fresh()->status);
        $this->assertNull($proposal->fresh()->applied_value);
        $this->assertNull($proposal->fresh()->decided_by);
        $this->assertNull($proposal->fresh()->decided_at);
    }
}

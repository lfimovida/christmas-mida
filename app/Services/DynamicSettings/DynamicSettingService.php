<?php

namespace App\Services\DynamicSettings;

use App\Models\CreditSimulatorSetting;
use App\Models\CreditSimulatorSettingAudit;
use App\Models\DynamicSettingChangeProposal;
use App\Models\EmailNotificationSetting;
use App\Models\ExternalSettingObservation;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Notifications\DynamicSettingChangeNotification;
use App\Services\CreditSimulatorSettings;
use App\Services\EmailNotificationService;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class DynamicSettingService
{
    public const RATE_KEYS = ['rates.euribor_6m', 'rates.euribor_12m', 'vh_default_euribor'];

    public const TAX_KEYS = ['imt_hpp_continente', 'selo'];

    public function canDecide(User $user): bool
    {
        return $user->hasAnyRole(['CEO', 'SuperAdmin']);
    }

    public function canView(User $user): bool
    {
        return $this->canDecide($user)
            || in_array($user->id, array_map('intval', config('dynamic_financial_settings.recipient_user_ids', [])), true);
    }

    public function currentValue(string $key): mixed
    {
        if ($key === 'vh_default_euribor') {
            $value = GeneralSetting::getValue($key);
            if (! is_numeric($value)) {
                throw new RuntimeException('Não foi possível ler a Euribor de Vida Habitação.');
            }

            return $value;
        }
        if (! in_array($key, [...self::RATE_KEYS, ...self::TAX_KEYS], true)) {
            throw new RuntimeException('Variável externa não suportada.');
        }
        $values = CreditSimulatorSettings::effective();
        if ($values === null) {
            throw new RuntimeException('Não foi possível ler a configuração em vigor.');
        }

        return $values[$key];
    }

    /** Observation storage never writes effective settings. */
    public function record(array $data): ?DynamicSettingChangeProposal
    {
        $this->validateObservation($data);
        if ($data['variable_key'] === 'vh_default_euribor') {
            $data['metadata']['source_value'] = $data['value'];
            $data['metadata']['precision'] = 3;
            $data['value'] = number_format(round((float) $data['value'], 3, PHP_ROUND_HALF_UP), 3, '.', '');
        }
        // SQL timestamps in this app are local; preserve the external UTC instant
        // when converting the timezone-less database representation.
        $data['fetched_at'] = \Carbon\CarbonImmutable::parse($data['fetched_at'])
            ->setTimezone(config('app.timezone'));
        $this->assertTransactionalTables($data['variable_key']);
        $identity = [$data['provider'], $data['variable_key'], $data['source_identifier'], $data['reference_date'], $data['value']];
        if ($data['provider'] === 'dre') {
            $identity[] = $data['metadata']['raw_hash'];
        }
        $fingerprint = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($data, $fingerprint) {
            $this->lockSettings($data['variable_key']);
            $observation = ExternalSettingObservation::firstOrCreate(['fingerprint' => $fingerprint], $data);
            $current = $this->currentValue($data['variable_key']);
            if ($data['value'] !== null && $this->sameRate($current, $data['value'], $data['variable_key'])) {
                return null;
            }
            if ($data['provider'] === 'bpstat') {
                $newer = ExternalSettingObservation::where('variable_key', $data['variable_key'])
                    ->where('provider', 'bpstat')->where('reference_date', '>', $data['reference_date'])->exists();
                if ($newer) {
                    return null;
                }
            }
            $proposal = DynamicSettingChangeProposal::firstOrCreate([
                'observation_id' => $observation->id, 'current_version' => $this->variableVersion($data['variable_key']),
            ], [
                'current_value' => $current,
                'current_revision' => $data['variable_key'] === 'vh_default_euribor'
                    ? GeneralSetting::vhEuriborRevision(GeneralSetting::where('key', 'vh_default_euribor')->first()) : null,
                'status' => 'pending',
            ]);
            if ($proposal->status === 'pending') {
                $this->notify($proposal);
            }

            return $proposal;
        });
    }

    public function decide(int $id, User $user, string $action, ?string $note = null): string
    {
        abort_unless($this->canDecide($user), 403);
        abort_unless(in_array($action, ['approve', 'reject', 'review'], true), 422);
        $this->assertTransactionalTables();

        try {
            return DB::transaction(function () use ($id, $user, $action, $note) {
                $this->lockSettings();
                // Lock credit then VH before any consistent read can open an old snapshot.
                $vhSetting = GeneralSetting::where('key', 'vh_default_euribor')->lockForUpdate()->first();
                $proposal = DynamicSettingChangeProposal::with('observation')->lockForUpdate()->findOrFail($id);
                abort_unless($proposal->status === 'pending', 409, 'Esta proposta já foi decidida.');
                $observation = $proposal->observation;
                if ($observation->variable_key === 'vh_default_euribor') {
                    $this->assertTransactionalTables($observation->variable_key);
                    if ($vhSetting === null) {
                        throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(GeneralSetting::class);
                    }
                } else {
                    $vhSetting = null;
                }
                $status = 'rejected';
                if ($action === 'approve') {
                    // Review-only legislative notices cannot apply numeric settings.
                    abort_unless($observation->provider === 'bpstat' && $observation->value !== null, 422);
                    $data = $observation->toArray();
                    $data['reference_date'] = $observation->reference_date->format('Y-m-d');
                    $this->validateObservation($data);
                    abort_unless(config('dynamic_financial_settings.euribor_frequency') === 'monthly_average', 422,
                        'Confirme a frequência da Euribor antes de aplicar uma observação.');
                    // A plain SELECT here can return a REPEATABLE READ snapshot
                    // created before the VH lock wait. Use the locked current row.
                    $current = $vhSetting ? $vhSetting->value : $this->currentValue($observation->variable_key);
                    if ($vhSetting && ! is_numeric($current)) {
                        throw new RuntimeException('Não foi possível ler a Euribor de Vida Habitação.');
                    }
                    $newer = ExternalSettingObservation::where('variable_key', $observation->variable_key)
                        ->where('provider', 'bpstat')
                        ->where(function ($query) use ($observation) {
                            $query->where('reference_date', '>', $observation->reference_date->format('Y-m-d'))
                                ->orWhere(function ($query) use ($observation) {
                                    $query->where('reference_date', $observation->reference_date->format('Y-m-d'))
                                        ->where('id', '>', $observation->id);
                                });
                        })->exists();
                    $revisionChanged = $observation->variable_key === 'vh_default_euribor'
                        && ($proposal->current_revision === null || $proposal->current_revision !== GeneralSetting::vhEuriborRevision(
                            $vhSetting
                        ));
                    $version = $vhSetting ? GeneralSetting::vhEuriborVersion($vhSetting) : $this->variableVersion($observation->variable_key);
                    if ($newer || $revisionChanged || ! hash_equals($proposal->current_version, $version)
                        || ! $this->sameRate($current, $proposal->current_value, $observation->variable_key)) {
                        $status = 'stale';
                    } else {
                        if ($observation->variable_key === 'vh_default_euribor') {
                            if (! GeneralSetting::setValue($observation->variable_key, $observation->value)) {
                                throw new RuntimeException('Não foi possível guardar a Euribor de Vida Habitação.');
                            }
                        } else {
                            CreditSimulatorSettings::put([
                                $observation->variable_key => (float) $observation->value,
                            ], $user->id, 'Proposta externa #'.$proposal->id.' — '.$observation->source_url
                                .' — referência '.$observation->reference_date->format('Y-m-d'), CreditSimulatorSettings::version());
                        }
                        $proposal->applied_value = (float) $observation->value;
                        $status = 'approved';
                    }
                } elseif ($action === 'review') {
                    abort_unless($observation->provider === 'dre' && $observation->value === null, 422);
                    if (trim((string) $note) === '') {
                        throw ValidationException::withMessages(['note' => 'Registe a conclusão da revisão.']);
                    }
                    $status = 'reviewed';
                }
                $proposal->fill([
                    'status' => $status, 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $note,
                ])->save();

                return $status;
            });
        } catch (QueryException|DeadlockException $exception) {
            $queryException = $exception;
            while ($queryException instanceof DeadlockException) {
                $queryException = $queryException->getPrevious();
            }
            if (! $queryException instanceof QueryException || ! in_array((int) ($queryException->errorInfo[1] ?? 0), [1020, 1213], true)) {
                throw $exception;
            }
            // The transaction has failed; ask the human to reload rather than retry a decision.
            abort(409, 'Os valores foram alterados entretanto. Recarregue e reveja a proposta.');
        }
    }

    private function sameRate(mixed $left, mixed $right, string $key): bool
    {
        $precision = $key === 'vh_default_euribor' ? 3 : 4;

        return is_numeric($left) && is_numeric($right)
            && number_format((float) $left, $precision, '.', '') === number_format((float) $right, $precision, '.', '');
    }

    private function variableVersion(string $key): string
    {
        if ($key === 'vh_default_euribor') {
            $row = GeneralSetting::where('key', $key)->first();

            return GeneralSetting::vhEuriborVersion($row);
        }
        $row = CreditSimulatorSetting::where('key', $key)->first();

        // put() writes this per-key monotonic audit ID in the same locked
        // transaction as the value. Unlike timestamps, it detects same-second ABA.
        return hash('sha256', json_encode([
            $key, $this->currentValue($key), $row?->value, $row?->updated_by, $row?->updated_at?->toISOString(),
            CreditSimulatorSettingAudit::whereJsonContains('changed_keys', $key)->max('id') ?? 0,
        ], JSON_THROW_ON_ERROR));
    }

    private function lockSettings(?string $key = null): ?GeneralSetting
    {
        CreditSimulatorSetting::whereIn('key', CreditSimulatorSettings::KEYS)->orderBy('key')->lockForUpdate()->get();
        if ($key === 'vh_default_euribor') {
            return GeneralSetting::where('key', $key)->lockForUpdate()->firstOrFail();
        }

        return null;
    }

    private function notify(DynamicSettingChangeProposal $proposal): void
    {
        // Reuse existing role-recipient resolution, without invoking its email sender.
        $setting = new EmailNotificationSetting(['recipient_type' => 'roles', 'recipient_roles' => ['CEO', 'SuperAdmin']]);
        $recipients = collect(EmailNotificationService::getRecipients($setting))
            ->merge(User::whereIn('id', config('dynamic_financial_settings.recipient_user_ids', []))->get())
            ->unique('id');
        foreach ($recipients as $user) {
            $notification = new DynamicSettingChangeNotification($proposal);
            // Stable UUID + database PK makes retries atomic and idempotent,
            // even on sync queues; notification creation participates in this transaction.
            $id = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'lf:dynamic-setting:'.$proposal->id.':'.$user->id);
            $user->notifications()->firstOrCreate(['id' => $id], [
                'type' => DynamicSettingChangeNotification::class, 'data' => $notification->toArray($user),
            ]);
        }
    }

    private function validateObservation(array $data): void
    {
        $provider = $data['provider'] ?? null;
        $key = $data['variable_key'] ?? null;
        $valid = ($provider === 'bpstat' && in_array($key, self::RATE_KEYS, true)
                && ($data['unit'] ?? null) === 'percent'
                && is_numeric($data['value'] ?? null) && is_finite((float) $data['value'])
                && (float) $data['value'] >= -2 && (float) $data['value'] <= 15
                && preg_match($key === 'vh_default_euribor' ? '/^\d+\.\d{3,4}$/D' : '/^-?\d+\.\d{4}$/D', (string) $data['value'])
                && ($data['metadata']['frequency'] ?? null) === 'monthly_average'
                && (string) ($data['source_identifier'] ?? '') === ($key === 'rates.euribor_6m' ? '13168438' : '13168437')
                && ($data['source_url'] ?? null) === 'https://bpstat.bportugal.pt/serie/'.$data['source_identifier'])
            || ($provider === 'dre' && in_array($key, self::TAX_KEYS, true)
                && array_key_exists('value', $data) && $data['value'] === null
                && ($data['unit'] ?? null) === 'review_required'
                && is_string($data['metadata']['evidence'] ?? null) && trim($data['metadata']['evidence']) !== ''
                && preg_match('/^[a-f0-9]{64}$/D', (string) ($data['metadata']['raw_hash'] ?? ''))
                && app(\App\Services\Mida\MidaDreFeedClient::class)->normalizePdfUrl((string) ($data['source_url'] ?? '')) !== null);
        $date = $data['reference_date'] ?? '';
        $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if (! $valid || ! $parsed || $parsed->format('Y-m-d') !== $date || $date > now('UTC')->format('Y-m-d')) {
            throw new RuntimeException('Observação externa inválida. Nenhuma configuração foi alterada.');
        }
        if ($key === 'vh_default_euribor') {
            Validator::make(['vh_default_euribor' => $data['value']], [
                'vh_default_euribor' => GeneralSetting::VH_EURIBOR_RULE,
            ])->validate();
        }
    }

    private function assertTransactionalTables(?string $key = null): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('As propostas requerem MySQL/InnoDB.');
        }
        $tables = ['credit_simulator_settings', 'credit_simulator_setting_audits',
            'external_setting_observations', 'dynamic_setting_change_proposals', 'notifications'];
        if ($key === 'vh_default_euribor') {
            $tables[] = 'general_settings';
        }
        $engines = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->whereIn('TABLE_NAME', $tables)->pluck('ENGINE', 'TABLE_NAME');
        foreach ($tables as $table) {
            if (strtolower((string) ($engines[$table] ?? '')) !== 'innodb') {
                throw new RuntimeException('A operação requer a tabela '.$table.' em InnoDB.');
            }
        }
    }
}
